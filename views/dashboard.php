<?php
/** @var int $sourceCount */
/** @var int $targetCount */
/** @var string $sourceRelease */
/** @var string $targetRelease */
/** @var string|null $sourceSynced */
/** @var string|null $targetSynced */
/** @var array $source */
/** @var array $target */
/** @var array $counts */
/** @var array $recent */
/** @var int $queuedCount */

$siteCard = static function (array $site, string $which, int $count, string $release, ?string $synced): void {
    $configured = $site['host'] !== '' && $site['moodle_dir'] !== '';
    ?>
    <section class="card site-card">
        <div class="card-head">
            <div>
                <h2><?= e($site['label']) ?></h2>
                <p class="muted mono"><?= e($site['user']) ?>@<?= e($site['host']) ?>:<?= e((string) $site['port']) ?></p>
            </div>
            <span class="pill <?= $configured ? 'pill-ok' : 'pill-muted' ?>"><?= $configured ? 'Configured' : 'Not configured' ?></span>
        </div>
        <dl class="meta-grid">
            <div><dt>Moodle release</dt><dd><?= $release !== '' ? e($release) : '—' ?></dd></div>
            <div><dt>Courses cached</dt><dd><?= e((string) $count) ?></dd></div>
            <div><dt>Moodle dir</dt><dd class="mono small"><?= $site['moodle_dir'] !== '' ? e($site['moodle_dir']) : '—' ?></dd></div>
            <div><dt>Last refresh</dt><dd><?= $synced ? e(format_iso($synced)) : 'never' ?></dd></div>
        </dl>
        <div class="card-actions">
            <form method="post" action="index.php" class="inline">
                <?= \App\Support\Csrf::field() ?>
                <input type="hidden" name="action" value="refresh">
                <input type="hidden" name="which" value="<?= e($which) ?>">
                <input type="hidden" name="return" value="dashboard">
                <button class="btn btn-primary btn-sm" type="submit">Refresh course list</button>
            </form>
            <form method="post" action="index.php" class="inline">
                <?= \App\Support\Csrf::field() ?>
                <input type="hidden" name="action" value="test_site">
                <input type="hidden" name="which" value="<?= e($which) ?>">
                <button class="btn btn-ghost btn-sm" type="submit">Test connection</button>
            </form>
            <?php if (!$configured): ?>
                <a class="btn btn-ghost btn-sm" href="index.php?p=settings">Configure</a>
            <?php endif; ?>
        </div>
    </section>
    <?php
};
?>
<div class="page-head">
    <div>
        <h1>Dashboard</h1>
        <p class="muted">Migrate selected courses from Moodle 3.8 to Moodle 5.3.1 using native backups.</p>
    </div>
    <a class="btn btn-primary" href="index.php?p=courses">Choose courses to export</a>
</div>

<div class="stat-row">
    <div class="stat"><span class="stat-value"><?= e((string) $sourceCount) ?></span><span class="stat-label">Source courses</span></div>
    <div class="stat"><span class="stat-value"><?= e((string) $targetCount) ?></span><span class="stat-label">Target courses</span></div>
    <div class="stat"><span class="stat-value"><?= e((string) ($counts['completed'] ?? 0)) ?></span><span class="stat-label">Completed jobs</span></div>
    <div class="stat"><span class="stat-value"><?= e((string) $queuedCount) ?></span><span class="stat-label">Queued jobs</span></div>
    <div class="stat"><span class="stat-value"><?= e((string) ($counts['failed'] ?? 0)) ?></span><span class="stat-label">Failed jobs</span></div>
</div>

<div class="site-grid">
    <?php $siteCard($source, 'source', $sourceCount, $sourceRelease, $sourceSynced); ?>
    <?php $siteCard($target, 'target', $targetCount, $targetRelease, $targetSynced); ?>
</div>

<section class="card">
    <div class="card-head">
        <h2>Recent migrations</h2>
        <a class="btn btn-ghost btn-sm" href="index.php?p=jobs">View all jobs</a>
    </div>
    <?php if ($recent === []): ?>
        <p class="empty">No migrations yet. Choose courses on the <a href="index.php?p=courses">Courses</a> page to begin.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr><th>#</th><th>Course</th><th>Status</th><th>Step</th><th>Created</th></tr>
                </thead>
                <tbody>
                <?php foreach ($recent as $job): ?>
                    <tr>
                        <td class="mono"><?= e((string) $job['id']) ?></td>
                        <td>
                            <div class="strong"><?= e($job['fullname']) ?></div>
                            <div class="muted small mono"><?= e($job['shortname']) ?></div>
                        </td>
                        <td><span class="badge badge-<?= e(status_class((string) $job['status'])) ?>"><?= e(ucfirst(str_replace('_', ' ', (string) $job['status']))) ?></span></td>
                        <td class="small"><?= e((string) $job['step']) ?></td>
                        <td class="small muted"><?= e(format_iso($job['created_at'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
