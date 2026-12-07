<?php
/** @var string|null $error */
$appName = (string) app()->config->get('app_name', 'Moodle Migrate');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in · <?= e($appName) ?></title>
    <link rel="stylesheet" href="assets/app.css?v=7">
</head>
<body class="login-body">
<div class="login-card">
    <div class="login-brand">
        <span class="brand-mark">MM</span>
        <div>
            <h1><?= e($appName) ?></h1>
            <p class="muted">Export Moodle 3.8 courses into Moodle 5.3.1</p>
        </div>
    </div>

    <?php foreach (pull_flash() as $item): ?>
        <div class="flash flash-<?= e($item['type']) ?>"><?= e($item['message']) ?></div>
    <?php endforeach; ?>
    <?php if (!empty($error)): ?>
        <div class="flash flash-bad"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" action="index.php" class="form-stack">
        <?= \App\Support\Csrf::field() ?>
        <input type="hidden" name="action" value="login">
        <label>
            <span>Username</span>
            <input type="text" name="username" autocomplete="username" autofocus required>
        </label>
        <label>
            <span>Password</span>
            <input type="password" name="password" autocomplete="current-password" required>
        </label>
        <button type="submit" class="btn btn-primary btn-block">Sign in</button>
    </form>
</div>
</body>
</html>
