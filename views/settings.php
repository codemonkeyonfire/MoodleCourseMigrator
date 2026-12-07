<?php
/** @var array $source */
/** @var array $target */
/** @var array $options */
/** @var array $targetCategories */
/** @var string $sourceRelease */
/** @var string $targetRelease */

$siteForm = static function (array $site, string $which, string $release): void {
    $prefix = $which . '_';
    $hasKeyContent = (string) $site['key_content'] !== '';
    $hasPassword = (string) $site['password'] !== '';
    ?>
    <section class="card">
        <div class="card-head">
            <div>
                <h2><?= e($site['label']) ?></h2>
                <p class="muted small">
                    <?= $release !== '' ? 'Detected Moodle ' . e($release) . ' · ' : '' ?>
                    SSH user must be able to run PHP and write to the Moodle temp directory.
                </p>
            </div>
            <span class="pill <?= $site['host'] !== '' ? 'pill-ok' : 'pill-muted' ?>"><?= $site['host'] !== '' ? 'Configured' : 'Not configured' ?></span>
        </div>

        <form method="post" action="index.php" class="form-grid">
            <?= \App\Support\Csrf::field() ?>
            <input type="hidden" name="action" value="save_settings">
            <input type="hidden" name="which" value="<?= e($which) ?>">

            <label class="field">
                <span>SSH host</span>
                <input type="text" name="host" value="<?= e($site['host']) ?>" placeholder="moodle.example.com" required>
            </label>
            <label class="field">
                <span>SSH port</span>
                <input type="number" name="port" min="1" max="65535" value="<?= e((string) $site['port']) ?>">
            </label>
            <label class="field">
                <span>SSH username</span>
                <input type="text" name="user" value="<?= e($site['user']) ?>" placeholder="deploy" required>
            </label>
            <label class="field">
                <span>Moodle directory (dirroot)</span>
                <input type="text" name="moodle_dir" value="<?= e($site['moodle_dir']) ?>" placeholder="/var/www/moodle" required>
            </label>
            <label class="field">
                <span>config.php path (optional)</span>
                <input type="text" name="config_path" value="<?= e($site['config_path']) ?>" placeholder="Auto-detected under dirroot or dirroot/public">
            </label>
            <label class="field">
                <span>PHP binary</span>
                <input type="text" name="php" value="<?= e($site['php']) ?>" placeholder="php">
            </label>
            <label class="field">
                <span>Remote temp directory</span>
                <input type="text" name="temp_dir" value="<?= e($site['temp_dir']) ?>" placeholder="/tmp">
            </label>
            <label class="field">
                <span>Sudo / run-as user (optional)</span>
                <input type="text" name="run_as" value="<?= e($site['run_as']) ?>" placeholder="www-data">
            </label>

            <label class="field">
                <span>SSH authentication</span>
                <select name="auth">
                    <option value="key" <?= $site['auth'] === 'key' ? 'selected' : '' ?>>Private key</option>
                    <option value="password" <?= $site['auth'] === 'password' ? 'selected' : '' ?>>Password (requires sshpass)</option>
                </select>
            </label>
            <label class="field">
                <span>Host key policy</span>
                <select name="hostkey">
                    <option value="accept-new" <?= $site['hostkey'] === 'accept-new' ? 'selected' : '' ?>>Accept new keys</option>
                    <option value="yes" <?= $site['hostkey'] === 'yes' ? 'selected' : '' ?>>Strict (known host required)</option>
                    <option value="no" <?= $site['hostkey'] === 'no' ? 'selected' : '' ?>>Disable checking (insecure)</option>
                </select>
            </label>
            <label class="field">
                <span>Private key path on this server</span>
                <input type="text" name="key_path" value="<?= e($site['key_path']) ?>" placeholder="/home/app/.ssh/id_ed25519">
            </label>
            <label class="field">
                <span>SSH password <?= $hasPassword ? '<em class="muted">(stored — leave blank to keep)</em>' : '' ?></span>
                <input type="password" name="password" value="" autocomplete="new-password">
            </label>

            <label class="field field-wide">
                <span>Private key contents <?= $hasKeyContent ? '<em class="muted">(stored — leave blank to keep)</em>' : '' ?></span>
                <textarea name="key_content" rows="4" spellcheck="false" placeholder="-----BEGIN OPENSSH PRIVATE KEY-----"></textarea>
            </label>

            <label class="check">
                <input type="checkbox" name="sudo" value="1" <?= $site['sudo'] ? 'checked' : '' ?>>
                <span>Use <code>sudo -n</code> when running Moodle PHP (needed if the SSH user is not the web user)</span>
            </label>

            <div class="form-actions">
                <button type="submit" class="btn btn-primary">Save <?= e($which) ?></button>
            </div>
        </form>

        <form method="post" action="index.php" class="inline form-actions-secondary">
            <?= \App\Support\Csrf::field() ?>
            <input type="hidden" name="action" value="test_site">
            <input type="hidden" name="which" value="<?= e($which) ?>">
            <button type="submit" class="btn btn-ghost btn-sm">Test saved connection</button>
        </form>
    </section>
    <?php
};

$renderCategoryOptions = static function (array $categories, int $selected): void {
    foreach ($categories as $category) {
        $depth = max(1, (int) ($category['depth'] ?? 1));
        $label = str_repeat('· ', $depth - 1) . (string) $category['name'];
        echo '<option value="' . e((string) $category['id']) . '"' . ((int) $category['id'] === $selected ? ' selected' : '') . '>'
            . e($label) . '</option>';
    }
};
?>
<div class="page-head">
    <div>
        <h1>Settings</h1>
        <p class="muted">Connections, migration behaviour and administrator password.</p>
    </div>
</div>

<div class="callout">
    SSH secrets are encrypted with the application secret from <code class="mono">config/config.php</code>.
    For key authentication, paste the private key or use a key path readable by the web server user.
    Commands run as the SSH user; set <strong>run-as user</strong> plus a passwordless sudo rule if Moodle files belong to another account.
</div>

<?php $siteForm($source, 'source', $sourceRelease); ?>
<?php $siteForm($target, 'target', $targetRelease); ?>

<section class="card">
    <div class="card-head">
        <div>
            <h2>Migration options</h2>
            <p class="muted small">Defaults applied when queuing new jobs. Individual jobs keep the options they were queued with.</p>
        </div>
    </div>
    <form method="post" action="index.php" class="form-stack">
        <?= \App\Support\Csrf::field() ?>
        <input type="hidden" name="action" value="save_options">
        <label class="field">
            <span>Default target category for new courses</span>
            <select name="target_categoryid">
                <option value="0" <?= (int) $options['target_categoryid'] === 0 ? 'selected' : '' ?>>Lowest available category</option>
                <?php $renderCategoryOptions($targetCategories, (int) $options['target_categoryid']); ?>
            </select>
        </label>
        <label class="check">
            <input type="checkbox" name="overwrite" value="1" <?= $options['overwrite'] ? 'checked' : '' ?>>
            <span>Match by shortname and overwrite the existing target course content</span>
        </label>
        <label class="check">
            <input type="checkbox" name="keep_course_id" value="1" <?= $options['keep_course_id'] ? 'checked' : '' ?>>
            <span>Restore as the same course ID when the ID is free on the target (best effort; existing target course is never deleted for ID reuse)</span>
        </label>
        <label class="check">
            <input type="checkbox" name="safety_backup" value="1" <?= $options['safety_backup'] ? 'checked' : '' ?>>
            <span>Create a safety backup of an existing target course before overwriting it</span>
        </label>
        <label class="check">
            <input type="checkbox" name="keep_backups" value="1" <?= $options['keep_backups'] ? 'checked' : '' ?>>
            <span>Keep local transfer copies of source backups after a successful restore</span>
        </label>
        <div class="form-actions">
            <button type="submit" class="btn btn-primary">Save options</button>
        </div>
    </form>
</section>

<section class="card">
    <div class="card-head">
        <div>
            <h2>Administrator password</h2>
            <p class="muted small">Change the password used to sign in to this tool.</p>
        </div>
    </div>
    <form method="post" action="index.php" class="form-grid">
        <?= \App\Support\Csrf::field() ?>
        <input type="hidden" name="action" value="change_password">
        <label class="field">
            <span>Current password</span>
            <input type="password" name="current_password" autocomplete="current-password" required>
        </label>
        <label class="field">
            <span>New password (min 8 characters)</span>
            <input type="password" name="new_password" autocomplete="new-password" required>
        </label>
        <label class="field">
            <span>Confirm new password</span>
            <input type="password" name="confirm_password" autocomplete="new-password" required>
        </label>
        <div class="form-actions">
            <button type="submit" class="btn btn-primary">Change password</button>
        </div>
    </form>
</section>
