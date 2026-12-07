#!/usr/bin/env php
<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

$id = isset($argv[1]) ? (int) $argv[1] : 0;
if ($id <= 0) {
    fwrite(STDERR, "Usage: php bin/delete_job.php <job_id>\n");
    exit(1);
}

$pdo = app()->db->pdo();
$stmt = $pdo->prepare('SELECT id, status, shortname FROM jobs WHERE id = ?');
$stmt->execute([$id]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$job) {
    fwrite(STDERR, "Job #{$id} not found.\n");
    exit(1);
}

$del = $pdo->prepare('DELETE FROM jobs WHERE id = ?');
$del->execute([$id]);

fwrite(STDOUT, "Deleted job #{$id} ({$job['status']}) {$job['shortname']}\n");
