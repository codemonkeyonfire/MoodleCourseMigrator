<?php
/**
 * Moodle Migrate remote helper: create a course backup (.mbz) including users.
 * Compatible with Moodle 3.x/4.x/5.x.
 */

define('CLI_SCRIPT', true);
ini_set('display_errors', 'stderr');
error_reporting(E_ALL);

$options = getopt('', ['config:', 'courseid:', 'dest:']);
$config = $options['config'] ?? '';
$courseid = isset($options['courseid']) ? (int) $options['courseid'] : 0;
$dest = $options['dest'] ?? '';

if ($config === '' || !is_file($config)) {
    echo json_encode(['ok' => false, 'error' => 'Moodle config.php not found']);
    exit(0);
}
if ($courseid <= 0 || $dest === '') {
    echo json_encode(['ok' => false, 'error' => 'courseid and dest are required']);
    exit(0);
}

require($config);

global $CFG, $DB;

$CFG->debug = 0;
$CFG->debugdisplay = 0;

$coderoot = dirname((string) $CFG->libdir);
$includes = $coderoot . '/backup/util/includes/backup_includes.php';
if (!is_file($includes)) {
    $includes = $CFG->dirroot . '/backup/util/includes/backup_includes.php';
}
if (!is_file($includes)) {
    $includes = (($CFG->root ?? $CFG->dirroot) . '/public/backup/util/includes/backup_includes.php');
}
if (!is_file($includes)) {
    throw new RuntimeException('Unable to locate backup_includes.php');
}
require_once($includes);

try {
    $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
    $admin = get_admin();
    if (!$admin) {
        throw new RuntimeException('No site administrator account found');
    }

    $bc = new backup_controller(
        backup::TYPE_1COURSE,
        $course->id,
        backup::FORMAT_MOODLE,
        backup::INTERACTIVE_NO,
        backup::MODE_GENERAL,
        $admin->id
    );
    $plan = $bc->get_plan();

    $desired = [
        'users' => 1,
        'anonymize' => 0,
        'role_assignments' => 1,
        'activities' => 1,
        'blocks' => 1,
        'files' => 1,
        'filters' => 1,
        'comments' => 1,
        'badges' => 1,
        'calendarevents' => 1,
        'userscompletion' => 1,
        'logs' => 0,
        'grade_histories' => 1,
        'groups' => 1,
        'groupings' => 1,
        'questionbank' => 1,
        'legacyfiles' => 1,
        'customfields' => 1,
        'contentbankcontent' => 1,
    ];
    foreach ($desired as $name => $value) {
        if (!$plan->setting_exists($name)) {
            continue;
        }
        try {
            $setting = $plan->get_setting($name);
            if (!$setting->get_locked()) {
                $setting->set_value($value);
            }
        } catch (Throwable $e) {
            // Setting name or dependency differs between versions; skip it.
        }
    }

    if ($plan->setting_exists('filename')) {
        try {
            $filename = backup_plan_dbops::get_default_backup_filename(
                $bc->get_format(),
                $bc->get_type(),
                $bc->get_id(),
                true,
                false
            );
            $plan->get_setting('filename')->set_value($filename);
        } catch (Throwable $e) {
            // Fall back to the controller default filename.
        }
    }

    if (method_exists($bc, 'get_status') && defined('backup::STATUS_SETTING_UI') && $bc->get_status() === backup::STATUS_SETTING_UI) {
        $bc->finish_ui();
    }
    $bc->execute_plan();
    $results = $bc->get_results();
    $file = $results['backup_destination'] ?? null;
    if (!$file) {
        throw new RuntimeException('Backup completed without producing a file');
    }

    $parent = dirname($dest);
    if (!is_dir($parent) && !@mkdir($parent, 0770, true) && !is_dir($parent)) {
        throw new RuntimeException('Cannot create backup directory: ' . $parent);
    }
    if (!$file->copy_content_to($dest)) {
        throw new RuntimeException('Cannot write backup file to ' . $dest);
    }
    clearstatcache(true, $dest);
    $size = (int) @filesize($dest);
    $file->delete();
    $bc->destroy();

    echo json_encode([
        'ok' => true,
        'path' => $dest,
        'filename' => basename($dest),
        'size' => $size,
    ]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
