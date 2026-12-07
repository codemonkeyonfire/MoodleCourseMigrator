#!/usr/bin/env php
<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

$dbPath = $argv[1] ?? (string) app()->config->get('db_path', dirname(__DIR__) . '/data/app.sqlite');
if (!is_file($dbPath)) {
    fwrite(STDERR, "DB not found: {$dbPath}\n");
    exit(1);
}

$ts = gmdate('Ymd-His');
$backup = $dbPath . '.bak-' . $ts;
if (!copy($dbPath, $backup)) {
    fwrite(STDERR, "Failed to backup DB to {$backup}\n");
    exit(1);
}
foreach ([$dbPath . '-wal', $dbPath . '-shm'] as $sidecar) {
    if (is_file($sidecar)) {
        @copy($sidecar, $sidecar . '.bak-' . $ts);
    }
}
fwrite(STDOUT, "Backup: {$backup}\n");

try {
    $pdo = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $check = $pdo->query('PRAGMA integrity_check;')->fetchColumn();
} catch (Throwable $e) {
    $check = 'error: ' . $e->getMessage();
}
fwrite(STDOUT, "integrity_check: {$check}\n");
if ($check === 'ok') {
    fwrite(STDOUT, "Database looks OK.\n");
    exit(0);
}

$sqlite3 = trim((string) @shell_exec('command -v sqlite3 2>/dev/null'));
if ($sqlite3 !== '') {
    $recovered = $dbPath . '.recovered-' . $ts;
    $cmd = escapeshellarg($sqlite3) . ' ' . escapeshellarg($dbPath) . ' ".recover" | ' . escapeshellarg($sqlite3) . ' ' . escapeshellarg($recovered);
    fwrite(STDOUT, "Attempting sqlite3 .recover...\n");
    passthru($cmd, $rc);
    if ($rc === 0 && is_file($recovered) && filesize($recovered) > 0) {
        $checkCmd = escapeshellarg($sqlite3) . ' ' . escapeshellarg($recovered) . ' "PRAGMA integrity_check;"';
        $newCheck = trim((string) @shell_exec($checkCmd));
        fwrite(STDOUT, "Recovered integrity_check: {$newCheck}\n");
        if ($newCheck === 'ok') {
            rename($dbPath, $dbPath . '.corrupt-' . $ts);
            rename($recovered, $dbPath);
            @unlink($dbPath . '-wal');
            @unlink($dbPath . '-shm');
            fwrite(STDOUT, "Replaced DB with recovered copy. Corrupt original saved as {$dbPath}.corrupt-{$ts}\n");
            exit(0);
        }
    }
    fwrite(STDERR, "sqlite3 .recover failed or produced invalid DB. Recovered file: {$recovered}\n");
    exit(2);
}

fwrite(STDERR, "sqlite3 CLI not found. Install sqlite3 and run:\n");
fwrite(STDERR, "  cp {$dbPath} {$dbPath}.corrupt\n");
fwrite(STDERR, "  sqlite3 {$dbPath}.corrupt '.recover' | sqlite3 {$dbPath}.recovered\n");
fwrite(STDERR, "  mv {$dbPath} {$dbPath}.broken && mv {$dbPath}.recovered {$dbPath}\n");
fwrite(STDERR, "Or restore from backup. After recovery, verify with: sqlite3 {$dbPath} 'PRAGMA integrity_check;'\n");
exit(2);
