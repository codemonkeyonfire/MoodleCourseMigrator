<?php
/** @var string $content */
/** @var string $title */
/** @var string $active */
/** @var array $flash */
$appName = (string) app()->config->get('app_name', 'Moodle Migrate');
$nav = [
    'dashboard' => ['Dashboard', 'index.php?p=dashboard'],
    'courses' => ['Courses', 'index.php?p=courses'],
    'jobs' => ['Jobs', 'index.php?p=jobs'],
    'settings' => ['Settings', 'index.php?p=settings'],
];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?></title>
    <link rel="stylesheet" href="assets/app.css?v=7">
</head>
<body>
<div class="app-shell">
    <header class="topbar">
        <a class="brand" href="index.php?p=dashboard">
            <span class="brand-mark">MM</span>
            <span><?= e($appName) ?></span>
        </a>
        <nav class="nav">
            <?php foreach ($nav as $key => [$label, $href]): ?>
                <a class="nav-link <?= $active === $key ? 'is-active' : '' ?>" href="<?= e($href) ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
        </nav>
        <div class="topbar-user">
            <span class="muted"><?= e((string) app()->auth->user()) ?></span>
            <form method="post" action="index.php" class="inline">
                <?= \App\Support\Csrf::field() ?>
                <input type="hidden" name="action" value="logout">
                <button type="submit" class="btn btn-ghost btn-sm">Sign out</button>
            </form>
        </div>
    </header>

    <main class="main">
        <?php foreach ($flash as $item): ?>
            <div class="flash flash-<?= e($item['type']) ?>"><?= e($item['message']) ?></div>
        <?php endforeach; ?>
        <?= $content ?>
    </main>

    <footer class="footer">
        <span><?= e($appName) ?></span>
        <span class="muted">Backups run over SSH using Moodle's native backup and restore APIs.</span>
    </footer>
</div>
<script src="assets/app.js?v=7" defer></script>
</body>
</html>
