<?php
/**
 * Moodle Migrate remote helper: restore a course backup into a target site.
 *
 * When --overwrite=1 and a course with the same shortname exists, its content is
 * replaced (backup::TARGET_EXISTING_DELETING). Otherwise a new course is created
 * in the requested category. Compatible with Moodle 3.x/4.x/5.x.
 */

define('CLI_SCRIPT', true);
ini_set('display_errors', 'stderr');
error_reporting(E_ALL);

$options = getopt('', ['config:', 'file:', 'categoryid:', 'shortname:', 'fullname:', 'overwrite:', 'keepcourseid:', 'sourcecourseid:']);
$config = $options['config'] ?? '';
$file = $options['file'] ?? '';
$categoryid = isset($options['categoryid']) ? (int) $options['categoryid'] : 0;
$shortname = trim((string) ($options['shortname'] ?? ''));
$fullname = trim((string) ($options['fullname'] ?? ''));
$overwrite = !empty($options['overwrite']) && $options['overwrite'] !== '0';
$keepcourseid = !empty($options['keepcourseid']) && $options['keepcourseid'] !== '0';
$sourcecourseid = isset($options['sourcecourseid']) ? (int) $options['sourcecourseid'] : 0;

if ($config === '' || !is_file($config)) {
    echo json_encode(['ok' => false, 'error' => 'Moodle config.php not found']);
    exit(0);
}
if ($file === '' || !is_file($file)) {
    echo json_encode(['ok' => false, 'error' => 'Backup file not found']);
    exit(0);
}

require($config);

global $CFG, $DB;

$CFG->debug = 0;
$CFG->debugdisplay = 0;

$coderoot = dirname((string) $CFG->libdir);
$includes = $coderoot . '/backup/util/includes/restore_includes.php';
if (!is_file($includes)) {
    $includes = $CFG->dirroot . '/backup/util/includes/restore_includes.php';
}
if (!is_file($includes)) {
    $includes = (($CFG->root ?? $CFG->dirroot) . '/public/backup/util/includes/restore_includes.php');
}
if (!is_file($includes)) {
    throw new RuntimeException('Unable to locate restore_includes.php');
}
require_once($includes);

$path = null;

try {
    $admin = get_admin();
    if (!$admin) {
        throw new RuntimeException('No site administrator account found');
    }

    $find = static function (string $shortname) use ($DB): ?stdClass {
        if ($shortname === '') {
            return null;
        }
        $course = $DB->get_record('course', ['shortname' => $shortname]);
        if ($course) {
            return $course;
        }
        $select = 'LOWER(shortname) = LOWER(?)';

        return $DB->get_record_select('course', $select, [$shortname]) ?: null;
    };

    $exists = static function (string $shortname) use ($DB): bool {
        $select = 'LOWER(shortname) = LOWER(?)';

        return (bool) $DB->record_exists_select('course', $select, [$shortname]);
    };

    $existing = $find($shortname);
    $existed = false;
    $newshort = $shortname;
    $newfull = $fullname;
    $keptcourseid = false;
    $keepcourseidnote = null;

    if ($existing && $overwrite) {
        $courseid = (int) $existing->id;
        $target = backup::TARGET_EXISTING_DELETING;
        $existed = true;
        $newshort = (string) $existing->shortname;
        $newfull = (string) $existing->fullname;
        if ($keepcourseid && $sourcecourseid > 0 && $courseid !== $sourcecourseid) {
            $keepcourseidnote = 'keep_course_id not possible: shortname match was overwritten at existing target id ' . $courseid . '; refusing to delete a different course to reuse id ' . $sourcecourseid . '.';
        }
    } else {
        if ($newshort === '') {
            $newshort = 'restored-' . date('Ymd-His');
        }
        if ($exists($newshort)) {
            $base = $newshort;
            $i = 2;
            while ($exists($newshort)) {
                $newshort = $base . '-' . $i;
                $i++;
                if ($i > 10000) {
                    throw new RuntimeException('Could not generate a unique shortname');
                }
            }
        }
        if ($newfull === '') {
            $newfull = $newshort;
        }
        if ($categoryid <= 0 || !$DB->record_exists('course_categories', ['id' => $categoryid])) {
            $categoryid = (int) $DB->get_field('course_categories', 'MIN(id)', []);
            if ($categoryid <= 0) {
                $categoryid = 1;
            }
        }

        [$calcFullname, $calcShortname] = restore_dbops::calculate_course_names(0, $newfull, $newshort);
        $newshort = $calcShortname;
        $newfull = $calcFullname;
        $courseid = 0;
        if ($keepcourseid && $sourcecourseid > 0) {
            if ($DB->record_exists('course', ['id' => $sourcecourseid])) {
                $keepcourseidnote = 'keep_course_id not possible: target course id ' . $sourcecourseid . ' already exists.';
            } else {
                $record = (object) [
                    'id' => $sourcecourseid,
                    'category' => $categoryid,
                    'sortorder' => 0,
                    'shortname' => $calcShortname,
                    'fullname' => $calcFullname,
                    'summary' => '',
                    'summaryformat' => FORMAT_HTML,
                    'format' => 'topics',
                    'newsitems' => 0,
                    'timecreated' => time(),
                    'timemodified' => time(),
                ];
                try {
                    $DB->import_record('course', $record);
                    $courseid = $sourcecourseid;
                    $keptcourseid = true;
                } catch (Throwable $e) {
                    $keepcourseidnote = 'keep_course_id failed for id ' . $sourcecourseid . ': ' . $e->getMessage();
                }
            }
        }
        if ($courseid <= 0) {
            $courseid = (int) restore_dbops::create_new_course($calcFullname, $calcShortname, $categoryid);
        }
        $target = backup::TARGET_NEW_COURSE;
    }

    $backupdir = restore_controller::get_tempdir_name(SITEID, $admin->id);
    $path = make_backup_temp_directory($backupdir);
    $fp = get_file_packer('application/vnd.moodle.backup');
    if (!$fp->extract_to_pathname($file, $path)) {
        throw new RuntimeException('Unable to extract the backup file');
    }

    $rc = new restore_controller(
        $backupdir,
        $courseid,
        backup::INTERACTIVE_NO,
        backup::MODE_GENERAL,
        $admin->id,
        $target
    );
    $plan = $rc->get_plan();
    foreach (['users', 'role_assignments', 'groups', 'groupings'] as $settingName) {
        if (!$plan->setting_exists($settingName)) {
            continue;
        }
        try {
            $setting = $plan->get_setting($settingName);
            if (!$setting->get_locked()) {
                $setting->set_value(true);
            }
        } catch (Throwable $ignored) {
            // Leave the setting at its default when it cannot be changed.
        }
    }

    $precheck = $rc->execute_precheck();
    $results = $rc->get_precheck_results();
    $errors = [];
    $warnings = [];
    if (is_array($results)) {
        foreach (($results['errors'] ?? []) as $item) {
            $errors[] = is_string($item) ? $item : (is_array($item) ? (string) ($item['message'] ?? $item['error'] ?? json_encode($item)) : json_encode($item));
        }
        foreach (($results['warnings'] ?? []) as $item) {
            $warnings[] = is_string($item) ? $item : (is_array($item) ? (string) ($item['message'] ?? $item['error'] ?? json_encode($item)) : json_encode($item));
        }
    }
    if (!empty($errors)) {
        $detail = 'errors: ' . implode('; ', $errors);
        if (!empty($warnings)) {
            $detail .= '; warnings: ' . implode('; ', $warnings);
        }
        throw new RuntimeException('Restore precheck failed: ' . $detail);
    }
    if (!$precheck && empty($warnings)) {
        throw new RuntimeException('Restore precheck failed: unknown precheck failure');
    }
    if ($rc->get_status() !== backup::STATUS_AWAITING) {
        throw new RuntimeException('Restore not ready to execute (status ' . $rc->get_status() . ')');
    }
    $rc->execute_plan();
    $rc->destroy();

    // Restore may reset names from the backup; enforce the intended target names.
    $course = $DB->get_record('course', ['id' => $courseid]);
    if ($course) {
        if ($target === backup::TARGET_NEW_COURSE && $shortname !== '') {
            $course->shortname = $newshort;
            $course->fullname = $newfull;
            $DB->update_record('course', $course);
            rebuild_course_cache($courseid, true);
        }
    }

    $response = [
        'ok' => true,
        'courseid' => $courseid,
        'existed' => $existed,
        'shortname' => $course ? (string) $course->shortname : $shortname,
    ];
    if ($keptcourseid) {
        $response['kept_course_id'] = true;
    }
    if ($keepcourseidnote !== null) {
        $response['keep_course_id_note'] = $keepcourseidnote;
    }
    echo json_encode($response);
} catch (Throwable $e) {
    if ($path !== null && is_dir($path)) {
        try {
            fulldelete($path);
        } catch (Throwable $ignored) {
            // Best effort cleanup.
        }
    }
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
