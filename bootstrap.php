<?php
declare(strict_types=1);

use App\Support\App;
use App\Support\Auth;
use App\Support\Config;
use App\Support\Crypto;
use App\Support\Db;
use App\Support\Settings;

define('APP_BASE', __DIR__);

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = APP_BASE . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

$config = Config::load(APP_BASE . '/config/config.php');

date_default_timezone_set((string) $config->get('timezone', 'UTC'));

$dataDir = (string) $config->get('data_dir', APP_BASE . '/data');
foreach ([$dataDir, $dataDir . '/logs', $dataDir . '/backups'] as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
}

ini_set('log_errors', '1');
ini_set('error_log', $dataDir . '/logs/php-error.log');
ini_set('display_errors', '0');
error_reporting(E_ALL);

if (PHP_SAPI !== 'cli' && session_status() !== PHP_SESSION_ACTIVE) {
    $lifetime = (int) $config->get('session_lifetime', 28800);
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_set_cookie_params([
        'lifetime' => $lifetime,
        'path' => '/',
        'domain' => '',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_name('MIGRATESESSID');
    session_start();
}

$crypto = new Crypto((string) $config->get('app_secret'));
$db = new Db((string) $config->get('db_path'));
$settings = new Settings($db, $crypto);

if ($settings->raw('admin_password_hash') === null) {
    $settings->set('admin_password_hash', (string) $config->get('admin_password_hash'));
}

$auth = new Auth($settings, $config);
$app = new App($config, $db, $crypto, $settings, $auth, $dataDir);
$GLOBALS['app'] = $app;

function app(): App
{
    return $GLOBALS['app'];
}

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function format_datetime(?int $timestamp): string
{
    if (empty($timestamp)) {
        return '—';
    }

    return date('Y-m-d H:i', $timestamp);
}

function format_iso(?string $iso): string
{
    if (empty($iso)) {
        return '—';
    }
    $ts = strtotime($iso);

    return $ts === false ? e($iso) : date('Y-m-d H:i', $ts);
}

function human_time(?int $timestamp): string
{
    if (empty($timestamp)) {
        return 'never';
    }
    $diff = time() - $timestamp;
    if ($diff < 0) {
        return format_datetime($timestamp);
    }
    $units = [
        31536000 => 'year',
        2592000 => 'month',
        604800 => 'week',
        86400 => 'day',
        3600 => 'hour',
        60 => 'minute',
    ];
    foreach ($units as $seconds => $label) {
        if ($diff >= $seconds) {
            $value = (int) floor($diff / $seconds);

            return $value . ' ' . $label . ($value === 1 ? '' : 's') . ' ago';
        }
    }

    return 'just now';
}

function redirect(string $to): never
{
    header('Location: ' . $to);
    exit;
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function pull_flash(): array
{
    $flash = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);

    return $flash;
}

function render_page(string $view, array $vars = []): void
{
    $vars['active'] = $vars['active'] ?? '';
    $vars['title'] = $vars['title'] ?? (string) app()->config->get('app_name', 'Moodle Migrate');
    $vars['flash'] = pull_flash();
    extract($vars, EXTR_SKIP);
    ob_start();
    require APP_BASE . '/views/' . $view . '.php';
    $content = ob_get_clean();
    require APP_BASE . '/views/layout.php';
}

function status_class(string $status): string
{
    return match ($status) {
        'completed' => 'ok',
        'failed' => 'bad',
        'cancelled' => 'muted',
        'queued' => 'queued',
        'starting', 'backing_up', 'transferring', 'restoring' => 'busy',
        default => 'muted',
    };
}
