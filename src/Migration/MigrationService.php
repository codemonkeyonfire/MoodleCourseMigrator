<?php

namespace App\Migration;

use App\Moodle\Catalog;
use App\Support\App;

class MigrationService
{
    private App $app;
    private Catalog $catalog;
    private JobRepository $jobs;

    public function __construct(App $app, Catalog $catalog, JobRepository $jobs)
    {
        $this->app = $app;
        $this->catalog = $catalog;
        $this->jobs = $jobs;
    }

    /**
     * @return array{id:int,duplicate:bool}
     */
    public function enqueue(array $course, int $categoryId): array
    {
        $active = $this->jobs->activeJobForCourse((int) $course['id']);
        if ($active !== null) {
            return ['id' => (int) $active['id'], 'duplicate' => true];
        }

        if ($categoryId <= 0) {
            $categoryId = $this->app->settings->int('target_categoryid', 0);
        }

        return ['id' => $this->jobs->create($course, $categoryId), 'duplicate' => false];
    }

    public function process(int $jobId): void
    {
        $job = $this->jobs->find($jobId);
        if ($job === null) {
            throw new \RuntimeException('Job #' . $jobId . ' not found.');
        }

        $courseId = (int) $job['source_courseid'];
        $shortname = (string) $job['shortname'];
        $fullname = (string) $job['fullname'];
        $categoryId = (int) $job['categoryid'];
        $options = $this->app->settings->globalOptions();
        $localBackup = null;

        try {
            $this->progress($jobId, 'backing_up', 5, 'Creating backup on source');
            $this->log($jobId, 'Starting migration of "' . $fullname . '" (' . $shortname . ')');

            $source = $this->catalog->remoteSite('source');
            $backup = $source->backupCourse($courseId);
            $this->log($jobId, 'Source backup created: ' . $backup['path'] . ' (' . number_format($backup['size']) . ' bytes)');

            $this->progress($jobId, 'transferring', 25, 'Downloading backup');
            $localBackup = $this->localBackupPath($jobId, $shortname);
            $source->download($backup['path'], $localBackup);
            $source->cleanup($backup['path']);
            $this->jobs->update($jobId, ['backup_path' => $localBackup]);
            $this->log($jobId, 'Downloaded backup to ' . $localBackup);

            $this->progress($jobId, 'transferring', 40, 'Checking target course');
            $target = $this->catalog->remoteSite('target');
            $targetData = $target->listData();
            $existing = null;
            foreach ($targetData['courses'] as $targetCourse) {
                if (strcasecmp((string) $targetCourse['shortname'], $shortname) === 0) {
                    $existing = $targetCourse;
                    break;
                }
            }

            $overwrite = (bool) $options['overwrite'];
            if ($existing !== null) {
                $this->jobs->update($jobId, ['target_existed' => 1]);
                if ($overwrite) {
                    $this->log($jobId, 'Target course "' . $existing['shortname'] . '" (id ' . $existing['id'] . ') exists and will be overwritten.');
                    if ($options['safety_backup']) {
                        $this->progress($jobId, 'transferring', 45, 'Backing up existing target course');
                        $safety = $target->backupCourse((int) $existing['id']);
                        $safetyPath = $this->app->backupsDir() . '/safety-job' . $jobId . '-' . $this->safeName($shortname)
                            . '-' . gmdate('Ymd-His') . '.mbz';
                        $target->download($safety['path'], $safetyPath);
                        $target->cleanup($safety['path']);
                        $this->log($jobId, 'Safety backup of existing target course saved: ' . $safetyPath);
                    } else {
                        $this->log($jobId, 'WARNING: safety backup is disabled; existing content will be replaced.');
                    }
                } else {
                    $this->log($jobId, 'Target shortname exists but overwrite is disabled; a new course will be created.');
                }
            }

            $this->progress($jobId, 'transferring', 55, 'Uploading backup to target');
            $remoteTarget = $target->upload($localBackup);

            $this->progress($jobId, 'restoring', 65, 'Restoring course on target');
            $keepCourseId = !empty($options['keep_course_id']);
            $result = $target->restoreCourse($remoteTarget, $categoryId, $shortname, $fullname, $overwrite, $keepCourseId, $courseId);
            $target->cleanup($remoteTarget);
            $this->log($jobId, 'Restored into target course id ' . $result['courseid']
                . ($result['existed'] ? ' (existing course replaced)' : ' (new course created)'));
            if (!empty($result['kept_course_id'])) {
                $this->log($jobId, 'Kept original course id ' . $courseId . ' on target.');
            }
            if (!empty($result['keep_course_id_note'])) {
                $this->log($jobId, 'Keep course ID: ' . $result['keep_course_id_note']);
            }

            $this->progress($jobId, 'restoring', 90, 'Refreshing target course list');
            try {
                $this->catalog->sync('target', $target);
            } catch (\Throwable $e) {
                $this->log($jobId, 'Warning: could not refresh target course list: ' . $e->getMessage());
            }

            $this->jobs->update($jobId, [
                'status' => 'completed',
                'progress' => 100,
                'step' => 'Completed',
                'target_courseid' => $result['courseid'],
                'target_existed' => $result['existed'] ? 1 : 0,
                'error' => null,
                'finished_at' => gmdate('c'),
            ]);
            $this->log($jobId, 'Migration completed successfully.');

            if (!$options['keep_backups'] && $localBackup !== null && is_file($localBackup)) {
                @unlink($localBackup);
                $this->log($jobId, 'Local transfer copy removed (keep_backups disabled).');
            }
        } catch (\Throwable $e) {
            $this->jobs->update($jobId, [
                'status' => 'failed',
                'step' => 'Failed',
                'error' => $e->getMessage(),
                'finished_at' => gmdate('c'),
            ]);
            $this->log($jobId, 'ERROR: ' . $e->getMessage());
            throw $e;
        }
    }

    private function progress(int $jobId, string $status, int $progress, string $step): void
    {
        $this->jobs->update($jobId, [
            'status' => $status,
            'progress' => $progress,
            'step' => $step,
        ]);
    }

    private function log(int $jobId, string $line): void
    {
        $this->jobs->appendLog($jobId, $line);
        try {
            $file = $this->app->logsDir() . '/job-' . $jobId . '.log';
            file_put_contents($file, '[' . gmdate('Y-m-d H:i:s') . '] ' . rtrim($line) . "\n", FILE_APPEND | LOCK_EX);
        } catch (\Throwable $e) {
            // Logging must never stop a migration.
        }
    }

    private function localBackupPath(int $jobId, string $shortname): string
    {
        $safe = $this->safeName($shortname);
        if ($safe === '') {
            $safe = 'course';
        }

        return $this->app->backupsDir() . '/job-' . $jobId . '-' . $safe . '.mbz';
    }

    private function safeName(string $value): string
    {
        $value = preg_replace('/[^A-Za-z0-9._-]+/', '_', $value) ?? '';

        return trim($value, '._-');
    }
}
