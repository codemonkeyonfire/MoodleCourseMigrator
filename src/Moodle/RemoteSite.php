<?php

namespace App\Moodle;

class RemoteSite
{
    private array $cfg;
    private SshTransport $transport;
    private string $helperDir;

    public function __construct(array $siteConfig, ?string $helperDir = null)
    {
        $this->cfg = $siteConfig;
        $this->transport = new SshTransport($siteConfig);
        $this->helperDir = $helperDir ?? (APP_BASE . '/remote');
    }

    public function label(): string
    {
        return (string) ($this->cfg['label'] ?? $this->cfg['which'] ?? 'site');
    }

    public function transport(): SshTransport
    {
        return $this->transport;
    }

    public function test(): array
    {
        return $this->transport->test();
    }

    /**
     * @return array{release:string,courses:array<int,array<string,mixed>>,categories:array<int,array<string,mixed>>}
     */
    public function listData(): array
    {
        $result = $this->runHelper('list_courses.php');
        if (!isset($result['courses']) || !is_array($result['courses'])) {
            throw new \RuntimeException($this->label() . ': unexpected response while listing courses.');
        }

        return [
            'release' => (string) ($result['release'] ?? ''),
            'courses' => $result['courses'],
            'categories' => is_array($result['categories'] ?? null) ? $result['categories'] : [],
        ];
    }

    /**
     * @return array{path:string,filename:string,size:int}
     */
    public function backupCourse(int $courseId): array
    {
        $this->prepareTempDir();
        $dest = $this->tempDir() . '/mm_backup_' . $courseId . '_' . bin2hex(random_bytes(4)) . '.mbz';
        $result = $this->runHelper('backup_course.php', [
            '--courseid=' . $courseId,
            '--dest=' . $dest,
        ], 3600);
        if (empty($result['path'])) {
            throw new \RuntimeException($this->label() . ': backup did not return a file path.');
        }
        $path = (string) $result['path'];
        $this->transport->exec($this->transport->wrap('chmod 0644 ' . escapeshellarg($path) . ' 2>/dev/null; true'), 60);

        return [
            'path' => $path,
            'filename' => (string) ($result['filename'] ?? basename($path)),
            'size' => (int) ($result['size'] ?? 0),
        ];
    }

    public function download(string $remotePath, string $localPath): void
    {
        $this->transport->get($remotePath, $localPath);
    }

    public function upload(string $localPath): string
    {
        $this->prepareTempDir();
        $remote = $this->tempDir() . '/mm_upload_' . bin2hex(random_bytes(6)) . '.mbz';
        $this->transport->put($localPath, $remote);

        return $remote;
    }

    /**
     * @return array{courseid:int,existed:bool,shortname:string,kept_course_id?:bool,keep_course_id_note?:string}
     */
    public function restoreCourse(
        string $remoteFile,
        int $categoryId,
        string $shortname,
        string $fullname,
        bool $overwrite,
        bool $keepCourseId = false,
        int $sourceCourseId = 0
    ): array
    {
        $args = [
            '--file=' . $remoteFile,
            '--categoryid=' . $categoryId,
            '--shortname=' . $shortname,
            '--fullname=' . $fullname,
            '--overwrite=' . ($overwrite ? '1' : '0'),
        ];
        if ($keepCourseId && $sourceCourseId > 0) {
            $args[] = '--keepcourseid=1';
            $args[] = '--sourcecourseid=' . $sourceCourseId;
        }
        $result = $this->runHelper('restore_course.php', $args, 3600);
        if (empty($result['courseid'])) {
            throw new \RuntimeException($this->label() . ': restore did not return a course id.');
        }

        $response = [
            'courseid' => (int) $result['courseid'],
            'existed' => !empty($result['existed']),
            'shortname' => (string) ($result['shortname'] ?? $shortname),
        ];
        if (!empty($result['kept_course_id'])) {
            $response['kept_course_id'] = true;
        }
        if (!empty($result['keep_course_id_note'])) {
            $response['keep_course_id_note'] = (string) $result['keep_course_id_note'];
        }

        return $response;
    }

    public function cleanup(string $remotePath): void
    {
        if ($remotePath === '') {
            return;
        }
        try {
            $this->transport->exec(
                $this->transport->wrap('rm -f ' . escapeshellarg($remotePath) . ' 2>/dev/null; true'),
                60
            );
        } catch (\Throwable $e) {
            // Best effort only.
        }
    }

    private function tempDir(): string
    {
        $dir = trim((string) ($this->cfg['temp_dir'] ?? '/tmp'));
        $dir = rtrim($dir, '/');
        if ($dir === '') {
            $dir = '/tmp';
        }
        if (preg_match('/[\s\'"`$\\\\]/', $dir)) {
            throw new \RuntimeException($this->label() . ': temp directory must not contain spaces or shell characters.');
        }

        return $dir;
    }

    private function prepareTempDir(): void
    {
        $dir = $this->tempDir();
        $this->transport->exec(
            $this->transport->wrap('mkdir -p ' . escapeshellarg($dir) . ' 2>/dev/null; true'),
            60
        );
    }

    /**
     * @param array<int,string> $args
     */
    private function runHelper(string $script, array $args = [], int $timeout = 600): array
    {
        $local = $this->helperDir . '/' . $script;
        if (!is_file($local)) {
            throw new \RuntimeException('Missing helper script: ' . $local);
        }
        $this->prepareTempDir();
        $remote = $this->tempDir() . '/mm_' . bin2hex(random_bytes(6)) . '_' . $script;

        try {
            $this->transport->put($local, $remote);
            $command = $this->transport->phpCommand() . ' ' . escapeshellarg($remote)
                . ' --config=' . escapeshellarg($this->transport->configPath());
            foreach ($args as $arg) {
                $command .= ' ' . escapeshellarg($arg);
            }
            [$exit, $stdout, $stderr] = $this->transport->exec($this->transport->wrap($command), $timeout);
        } finally {
            $this->cleanup($remote);
        }

        $decoded = $this->decodeJson($stdout);
        if ($decoded === null) {
            $detail = trim($stderr);
            $stdoutDetail = trim($stdout);
            if ($stdoutDetail !== '') {
                $detail = $detail !== '' ? $detail . "\n" . $stdoutDetail : $stdoutDetail;
            }
            $detail .= $this->hintForError($detail, $script);
            throw new \RuntimeException($this->label() . ': helper ' . $script . ' failed'
                . ($detail !== '' ? ': ' . $detail : '') . ' (exit ' . $exit . ')');
        }
        if (($decoded['ok'] ?? true) === false) {
            $message = (string) ($decoded['error'] ?? 'unknown helper error');
            $stderrDetail = trim($stderr);
            if ($stderrDetail !== '') {
                $message .= ' (stderr: ' . $stderrDetail . ')';
            }
            $message .= $this->hintForError($message, $script);
            throw new \RuntimeException($this->label() . ': ' . $message);
        }
        if ($exit !== 0 && !isset($decoded['ok'])) {
            throw new \RuntimeException($this->label() . ': helper ' . $script . ' exited with code ' . $exit);
        }

        return $decoded;
    }

    private function decodeJson(string $stdout): ?array
    {
        $trimmed = trim($stdout);
        if ($trimmed === '') {
            return null;
        }
        $decoded = json_decode($trimmed, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        $start = strpos($trimmed, '{');
        $end = strrpos($trimmed, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $decoded = json_decode(substr($trimmed, $start, $end - $start + 1), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    private function hintForError(string $message, string $script): string
    {
        $lower = strtolower($message);
        if (str_contains($lower, 'sudo: a password is required') || str_contains($lower, 'no tty present and no askpass program specified')) {
            return ' Hint: configure passwordless sudo for the SSH user (NOPASSWD) for the run-as user, or SSH as the Moodle file owner and disable run-as/sudo.';
        }
        if (str_contains($lower, 'local file pool directories') || str_contains($lower, 'dataroot')) {
            return ' Hint: run helpers as the Moodle file owner (Settings: run-as/sudo) so PHP can write Moodle dataroot/tempdirs.';
        }
        if (str_contains($lower, 'permission denied')) {
            return ' Hint: check remote file permissions and run-as/sudo settings for ' . $script . '.';
        }

        return '';
    }
}
