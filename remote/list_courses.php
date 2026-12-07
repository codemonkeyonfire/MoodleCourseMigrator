<?php
/**
 * Moodle Migrate remote helper: list courses and categories as JSON.
 * Runs inside a Moodle site via the CLI PHP binary. Compatible with 3.x/4.x/5.x.
 */

define('CLI_SCRIPT', true);
ini_set('display_errors', 'stderr');
error_reporting(E_ALL);

$options = getopt('', ['config:']);
$config = $options['config'] ?? '';
if ($config === '' || !is_file($config)) {
    echo json_encode(['ok' => false, 'error' => 'Moodle config.php not found']);
    exit(0);
}

require($config);

global $CFG, $DB;

$CFG->debug = 0;
$CFG->debugdisplay = 0;

try {
    $enrolled = [];
    $sql = 'SELECT e.courseid, COUNT(ue.id) AS total
              FROM {enrol} e
              JOIN {user_enrolments} ue ON ue.enrolid = e.id
          GROUP BY e.courseid';
    foreach ($DB->get_records_sql($sql) as $row) {
        $enrolled[(int) $row->courseid] = (int) $row->total;
    }

    $cmModified = [];
    $sql = 'SELECT courseid, MAX(timemodified) AS modified FROM {course_modules} GROUP BY courseid';
    try {
        foreach ($DB->get_records_sql($sql) as $row) {
            $cmModified[(int) $row->courseid] = (int) $row->modified;
        }
    } catch (Throwable $e) {
        $cmModified = [];
    }

    $courses = [];
    $fields = 'id,shortname,fullname,visible,category,timemodified';
    $rs = $DB->get_recordset_select('course', 'id <> ?', [SITEID], 'fullname ASC', $fields);
    foreach ($rs as $course) {
        $id = (int) $course->id;
        $modified = max((int) $course->timemodified, $cmModified[$id] ?? 0);
        $courses[] = [
            'id' => $id,
            'shortname' => (string) $course->shortname,
            'fullname' => (string) $course->fullname,
            'visible' => (int) $course->visible,
            'categoryid' => (int) $course->category,
            'timemodified' => $modified,
            'enrolled' => $enrolled[$id] ?? 0,
        ];
    }
    $rs->close();

    $categories = [];
    $rs = $DB->get_recordset('course_categories', null, 'sortorder ASC', 'id,name,parent,depth,visible');
    foreach ($rs as $category) {
        $categories[] = [
            'id' => (int) $category->id,
            'name' => (string) $category->name,
            'parent' => (int) $category->parent,
            'depth' => (int) $category->depth,
            'visible' => (int) ($category->visible ?? 1),
        ];
    }
    $rs->close();

    echo json_encode([
        'ok' => true,
        'release' => (string) ($CFG->release ?? ''),
        'version' => (string) ($CFG->version ?? ''),
        'courses' => $courses,
        'categories' => $categories,
    ]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
