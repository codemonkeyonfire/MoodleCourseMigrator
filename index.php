<?php
declare(strict_types=1);

error_reporting(E_ALL & ~E_NOTICE);
ini_set("display_errors", 1);
ini_set('max_execution_time', 600);

require __DIR__ . '/bootstrap.php';

use App\Migration\JobRepository;
use App\Migration\MigrationService;
use App\Migration\Worker;
use App\Moodle\Catalog;
use App\Support\Csrf;

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

$app = app();
$catalog = new Catalog($app->db, $app->settings);
$jobs = new JobRepository($app->db);
$service = new MigrationService($app, $catalog, $jobs);

$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$action = (string) ($_POST['action'] ?? '');
$page = (string) ($_GET['p'] ?? 'dashboard');

$requireCsrf = static function (): void {
    if (!Csrf::verify($_POST['_token'] ?? null)) {
        http_response_code(400);
        echo 'Invalid or missing CSRF token. Reload the page and try again.';
        exit;
    }
};

if (!$app->auth->check()) {
    if ($isPost && $action === 'login') {
        $requireCsrf();
        if ($app->auth->attempt(trim((string) ($_POST['username'] ?? '')), (string) ($_POST['password'] ?? ''))) {
            redirect('index.php?p=dashboard');
        }
        $error = 'Invalid username or password.';
        require APP_BASE . '/views/login.php';
        exit;
    }
    $error = null;
    require APP_BASE . '/views/login.php';
    exit;
}

if ($isPost) {
    $requireCsrf();

    switch ($action) {
        case 'logout':
            $app->auth->logout();
            redirect('index.php');

        case 'save_settings':
            $which = (string) ($_POST['which'] ?? 'source');
            if (!in_array($which, ['source', 'target'], true)) {
                flash('bad', 'Unknown site.');
                redirect('index.php?p=settings');
            }
            $prefix = $which . '_';
            $auth = (string) ($_POST['auth'] ?? 'key');
            $hostkey = (string) ($_POST['hostkey'] ?? 'accept-new');
            $app->settings->setMany([
                $prefix . 'host' => trim((string) ($_POST['host'] ?? '')),
                $prefix . 'port' => (string) max(1, min(65535, (int) ($_POST['port'] ?? 22))),
                $prefix . 'user' => trim((string) ($_POST['user'] ?? '')),
                $prefix . 'moodle_dir' => trim((string) ($_POST['moodle_dir'] ?? '')),
                $prefix . 'config_path' => trim((string) ($_POST['config_path'] ?? '')),
                $prefix . 'php' => trim((string) ($_POST['php'] ?? '')) ?: 'php',
                $prefix . 'temp_dir' => trim((string) ($_POST['temp_dir'] ?? '')) ?: '/tmp',
                $prefix . 'auth' => in_array($auth, ['key', 'password'], true) ? $auth : 'key',
                $prefix . 'key_path' => trim((string) ($_POST['key_path'] ?? '')),
                $prefix . 'run_as' => trim((string) ($_POST['run_as'] ?? '')),
                $prefix . 'hostkey' => in_array($hostkey, ['accept-new', 'yes', 'no'], true) ? $hostkey : 'accept-new',
                $prefix . 'sudo' => !empty($_POST['sudo']) ? '1' : '0',
            ]);
            $app->settings->setSecretIfProvided($prefix . 'key_content', trim((string) ($_POST['key_content'] ?? '')));
            $app->settings->setSecretIfProvided($prefix . 'password', (string) ($_POST['password'] ?? ''));
            flash('ok', ucfirst($which) . ' connection settings saved.');
            redirect('index.php?p=settings');

        case 'save_options':
            $app->settings->setMany([
                'target_categoryid' => (string) max(0, (int) ($_POST['target_categoryid'] ?? 0)),
                'overwrite' => !empty($_POST['overwrite']) ? '1' : '0',
                'keep_course_id' => !empty($_POST['keep_course_id']) ? '1' : '0',
                'safety_backup' => !empty($_POST['safety_backup']) ? '1' : '0',
                'keep_backups' => !empty($_POST['keep_backups']) ? '1' : '0',
            ]);
            flash('ok', 'Migration options saved.');
            redirect('index.php?p=settings');

        case 'change_password':
            $current = (string) ($_POST['current_password'] ?? '');
            $new = (string) ($_POST['new_password'] ?? '');
            $confirm = (string) ($_POST['confirm_password'] ?? '');
            if (strlen($new) < 8) {
                flash('bad', 'New password must be at least 8 characters.');
            } elseif ($new !== $confirm) {
                flash('bad', 'New password and confirmation do not match.');
            } elseif (!$app->auth->changePassword($current, $new)) {
                flash('bad', 'Current password is incorrect.');
            } else {
                flash('ok', 'Password changed.');
            }
            redirect('index.php?p=settings');

        case 'test_site':
            $which = (string) ($_POST['which'] ?? 'source');
            if (!in_array($which, ['source', 'target'], true)) {
                redirect('index.php?p=settings');
            }
            try {
                $site = $catalog->remoteSite($which);
                $result = $site->test();
                if ($result['ok']) {
                    flash('ok', ucfirst($which) . ' connection OK. PHP ' . $result['php'] . ', config ' . $result['config']);
                } else {
                    flash('bad', ucfirst($which) . ' connection failed: ' . $result['message']);
                }
            } catch (Throwable $e) {
                flash('bad', ucfirst($which) . ' connection failed: ' . $e->getMessage());
            }
            redirect('index.php?p=settings');

        case 'refresh':
            $which = (string) ($_POST['which'] ?? 'source');
            $return = (string) ($_POST['return'] ?? 'courses');
            if (!in_array($which, ['source', 'target'], true)) {
                redirect('index.php?p=courses');
            }
            try {
                $result = $catalog->sync($which, $catalog->remoteSite($which));
                flash('ok', ucfirst($which) . ' refreshed: ' . $result['courses'] . ' courses, '
                    . $result['categories'] . ' categories (Moodle ' . $result['release'] . ').');
            } catch (Throwable $e) {
                flash('bad', 'Refresh failed for ' . $which . ': ' . $e->getMessage());
            }
            redirect('index.php?p=' . (in_array($return, ['courses', 'dashboard'], true) ? $return : 'courses'));

        case 'export':
            $ids = $_POST['courses'] ?? [];
            if (!is_array($ids) || $ids === []) {
                flash('bad', 'Select at least one course to export.');
                redirect('index.php?p=courses');
            }
            $categoryId = (int) ($_POST['categoryid'] ?? 0);
            $created = 0;
            $duplicates = 0;
            foreach ($ids as $id) {
                $course = $catalog->courseById('source', (int) $id);
                if ($course === null) {
                    continue;
                }
                $result = $service->enqueue($course, $categoryId);
                $result['duplicate'] ? $duplicates++ : $created++;
            }
            if ($created === 0 && $duplicates === 0) {
                flash('bad', 'No matching source courses were found. Refresh the course list and try again.');
            } else {
                flash('ok', 'Queued ' . $created . ' course(s)' . ($duplicates > 0 ? ', skipped ' . $duplicates . ' already queued.' : '.'));
            }
            redirect('index.php?p=jobs');

        case 'process_queue':
            @set_time_limit(0);
            @ignore_user_abort(true);
            $worker = new Worker($jobs, $service);
            $processed = $worker->run(1);
            flash($processed > 0 ? 'ok' : 'muted', $processed > 0 ? 'Processed one migration job.' : 'No queued jobs to process.');
            redirect('index.php?p=jobs');

        case 'retry_job':
        case 'cancel_job':
        case 'delete_job':
            $id = (int) ($_POST['job_id'] ?? 0);
            $result = match ($action) {
                'retry_job' => $jobs->retry($id),
                'cancel_job' => $jobs->cancel($id),
                'delete_job' => $jobs->delete($id),
            };
            flash($result ? 'ok' : 'bad', $result ? 'Job updated.' : 'That action is not available for this job.');
            redirect('index.php?p=jobs');
    }

    flash('bad', 'Unknown action.');
    redirect('index.php?p=dashboard');
}

switch ($page) {
    case 'login':
        redirect('index.php');

    case 'courses':
        $sourceCourses = $catalog->courses('source');
        $targetCourses = $catalog->courses('target');
        $targetShortnames = [];
        foreach ($targetCourses as $targetCourse) {
            $targetShortnames[strtolower((string) $targetCourse['shortname'])] = $targetCourse;
        }
        render_page('courses', [
            'active' => 'courses',
            'title' => 'Courses · ' . $app->config->get('app_name'),
            'sourceCourses' => $sourceCourses,
            'targetCourses' => $targetCourses,
            'targetShortnames' => $targetShortnames,
            'sourceCategories' => $catalog->categories('source'),
            'targetCategories' => $catalog->categories('target'),
            'sourceRelease' => $catalog->release('source'),
            'targetRelease' => $catalog->release('target'),
            'sourceSynced' => $catalog->syncedAt('source'),
            'targetSynced' => $catalog->syncedAt('target'),
            'jobMap' => $jobs->latestJobsByCourse(),
            'options' => $app->settings->globalOptions(),
        ]);
        break;

    case 'jobs':
        render_page('jobs', [
            'active' => 'jobs',
            'title' => 'Migration jobs · ' . $app->config->get('app_name'),
            'jobs' => $jobs->recent(200),
            'queuedCount' => $jobs->queuedCount(),
            'counts' => $jobs->countsByStatus(),
            'activeCount' => $jobs->activeCount(),
        ]);
        break;

    case 'jobs_json':
        header('Content-Type: application/json');
        echo json_encode([
            'jobs' => $jobs->progressSnapshot(),
            'queued' => $jobs->queuedCount(),
            'active' => $jobs->activeCount(),
            'counts' => $jobs->countsByStatus(),
        ]);
        exit;

    case 'settings':
        render_page('settings', [
            'active' => 'settings',
            'title' => 'Settings · ' . $app->config->get('app_name'),
            'source' => $app->settings->site('source'),
            'target' => $app->settings->site('target'),
            'options' => $app->settings->globalOptions(),
            'targetCategories' => $catalog->categories('target'),
            'sourceRelease' => $catalog->release('source'),
            'targetRelease' => $catalog->release('target'),
        ]);
        break;

    case 'dashboard':
    default:
        $counts = $jobs->countsByStatus();
        render_page('dashboard', [
            'active' => 'dashboard',
            'title' => 'Dashboard · ' . $app->config->get('app_name'),
            'sourceCount' => count($catalog->courses('source')),
            'targetCount' => count($catalog->courses('target')),
            'sourceRelease' => $catalog->release('source'),
            'targetRelease' => $catalog->release('target'),
            'sourceSynced' => $catalog->syncedAt('source'),
            'targetSynced' => $catalog->syncedAt('target'),
            'source' => $app->settings->site('source'),
            'target' => $app->settings->site('target'),
            'counts' => $counts,
            'recent' => $jobs->recent(6),
            'queuedCount' => $jobs->queuedCount(),
        ]);
        break;
}
