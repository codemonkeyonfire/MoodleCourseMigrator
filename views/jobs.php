<?php
/** @var array $jobs */
/** @var int $queuedCount */
/** @var array $counts */
/** @var int $activeCount */

$statusLabel = static function (string $status): string {
    return ucfirst(str_replace('_', ' ', $status));
};
$activeStatuses = ['starting', 'backing_up', 'transferring', 'restoring'];
?>
<div class="page-head">
    <div>
        <h1>Migration jobs</h1>
        <p class="muted">Backups and restores run in the background. Keep this page open or run the worker CLI.</p>
    </div>
    <div class="page-actions">
        <form method="post" action="index.php" class="inline">
            <?= \App\Support\Csrf::field() ?>
            <input type="hidden" name="action" value="process_queue">
            <button class="btn btn-primary btn-sm" type="submit" <?= $queuedCount === 0 ? 'disabled' : '' ?>>Process next job now</button>
        </form>
        <a class="btn btn-ghost btn-sm" href="index.php?p=courses">Export more courses</a>
    </div>
</div>

<div class="stat-row">
    <div class="stat"><span class="stat-value" data-count="queued"><?= e((string) ($counts['queued'] ?? 0)) ?></span><span class="stat-label">Queued</span></div>
    <div class="stat"><span class="stat-value" data-count="active"><?= e((string) $activeCount) ?></span><span class="stat-label">In progress</span></div>
    <div class="stat"><span class="stat-value" data-count="completed"><?= e((string) ($counts['completed'] ?? 0)) ?></span><span class="stat-label">Completed</span></div>
    <div class="stat"><span class="stat-value" data-count="failed"><?= e((string) ($counts['failed'] ?? 0)) ?></span><span class="stat-label">Failed</span></div>
</div>

<div class="callout">
    Run continuously from the server with:
    <code class="mono">php bin/worker.php --loop</code>
    (or add it to cron). The button above processes a single job per request and may take several minutes for large courses.
</div>

<section class="card">
    <?php if ($jobs === []): ?>
        <p class="empty">No jobs yet. Select courses on the <a href="index.php?p=courses">Courses</a> page.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table jobs-table" id="jobsTable" data-active="<?= e((string) $activeCount) ?>" data-queued="<?= e((string) $queuedCount) ?>">
                <thead>
                <tr>
                    <th>#</th>
                    <th>Course</th>
                    <th>Status</th>
                    <th>Progress</th>
                    <th>Target</th>
                    <th>Created</th>
                    <th class="col-actions">Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($jobs as $job): ?>
                    <?php
                    $id = (int) $job['id'];
                    $status = (string) $job['status'];
                    $progress = (int) $job['progress'];
                    $isActive = in_array($status, $activeStatuses, true) || $status === 'queued';
                    ?>
                    <tr data-job-row="<?= e((string) $id) ?>">
                        <td class="mono"><?= e((string) $id) ?></td>
                        <td>
                            <div class="strong"><?= e($job['fullname']) ?></div>
                            <div class="muted small mono"><?= e($job['shortname']) ?> · id <?= e((string) $job['source_courseid']) ?></div>
                            <?php if (!empty($job['error'])): ?>
                                <div class="error-text small"><?= e($job['error']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="badge badge-<?= e(status_class($status)) ?>" data-job-status="<?= e((string) $id) ?>"><?= e($statusLabel($status)) ?></span>
                        </td>
                        <td class="progress-cell">
                            <div class="progress"><div class="progress-bar" data-job-progress="<?= e((string) $id) ?>" style="width: <?= e((string) $progress) ?>%"></div></div>
                            <div class="small muted" data-job-step="<?= e((string) $id) ?>"><?= e((string) $job['step']) ?></div>
                        </td>
                        <td class="small" data-job-target="<?= e((string) $id) ?>">
                            <?php if (!empty($job['target_courseid'])): ?>
                                <span class="mono">id <?= e((string) $job['target_courseid']) ?></span>
                                <?= !empty($job['target_existed']) ? '<span class="badge badge-warn">replaced</span>' : '<span class="badge badge-ok">new</span>' ?>
                            <?php else: ?>
                                <span class="muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="small muted"><?= e(format_iso($job['created_at'])) ?></td>
                        <td class="col-actions">
                            <button type="button" class="btn btn-ghost btn-sm log-toggle" data-target="log-<?= e((string) $id) ?>">Log</button>
                            <?php if (in_array($status, ['failed', 'cancelled'], true)): ?>
                                <form method="post" action="index.php" class="inline">
                                    <?= \App\Support\Csrf::field() ?>
                                    <input type="hidden" name="action" value="retry_job">
                                    <input type="hidden" name="job_id" value="<?= e((string) $id) ?>">
                                    <button class="btn btn-ghost btn-sm" type="submit">Retry</button>
                                </form>
                            <?php endif; ?>
                            <?php if (in_array($status, ['queued', 'failed'], true)): ?>
                                <form method="post" action="index.php" class="inline">
                                    <?= \App\Support\Csrf::field() ?>
                                    <input type="hidden" name="action" value="cancel_job">
                                    <input type="hidden" name="job_id" value="<?= e((string) $id) ?>">
                                    <button class="btn btn-ghost btn-sm" type="submit">Cancel</button>
                                </form>
                            <?php endif; ?>
                            <?php if (!$isActive): ?>
                                <form method="post" action="index.php" class="inline" onsubmit="return confirm('Delete this job and its log?');">
                                    <?= \App\Support\Csrf::field() ?>
                                    <input type="hidden" name="action" value="delete_job">
                                    <input type="hidden" name="job_id" value="<?= e((string) $id) ?>">
                                    <button class="btn btn-ghost btn-sm danger" type="submit">Delete</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr class="log-row" id="log-<?= e((string) $id) ?>" hidden>
                        <td colspan="7">
                            <pre class="log"><?= e((string) $job['log']) ?></pre>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
