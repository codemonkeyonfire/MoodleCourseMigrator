#!/usr/bin/env php
<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Migration\JobRepository;
use App\Migration\MigrationService;
use App\Migration\Worker;
use App\Moodle\Catalog;

$options = getopt('', ['loop', 'once', 'max:', 'sleep:', 'timeout:', 'help']);

if (isset($options['help'])) {
    $help = <<<TXT
Moodle Migrate worker

Usage:
  php bin/worker.php               Process all currently queued jobs, then exit.
  php bin/worker.php --max=5       Process at most 5 queued jobs, then exit.
  php bin/worker.php --loop        Keep running, polling for new jobs.
  php bin/worker.php --sleep=10    Seconds to wait between polls in --loop mode.
  php bin/worker.php --timeout=3600  Stop gracefully after N seconds (0 disables).

Environment:
  Uses config/config.php and the application SQLite database.

TXT;
    echo $help;
    exit(0);
}

$app = app();
$catalog = new Catalog($app->db, $app->settings);
$jobs = new JobRepository($app->db);
$service = new MigrationService($app, $catalog, $jobs);

$logger = static function (string $message): void {
    fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL);
};

$worker = new Worker($jobs, $service, $logger);
$sleep = isset($options['sleep']) ? max(1, (int) $options['sleep']) : 5;
$timeout = isset($options['timeout']) ? max(0, (int) $options['timeout']) : 0;
$loop = isset($options['loop']);

if ($loop) {
    $logger('Worker started in loop mode (sleep ' . $sleep . 's, timeout ' . $timeout . 's).');
    $deadline = $timeout > 0 ? time() + $timeout : 0;
    while (true) {
        if ($deadline > 0 && time() >= $deadline) {
            $logger('Worker timeout reached. Exiting.');
            exit(0);
        }
        $processed = $worker->run(1, 0, $timeout);
        if ($deadline > 0 && time() >= $deadline) {
            $logger('Worker timeout reached. Exiting.');
            exit(0);
        }
        if ($processed === 0) {
            sleep($sleep);
        }
    }
}

$max = isset($options['max']) ? max(0, (int) $options['max']) : 0;
$processed = $worker->run($max, 0, $timeout);
$logger('Finished. Processed ' . $processed . ' job(s).');
exit(0);
