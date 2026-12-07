<?php
/** @var array $sourceCourses */
/** @var array $targetCourses */
/** @var array $targetShortnames */
/** @var array $sourceCategories */
/** @var array $targetCategories */
/** @var string $sourceRelease */
/** @var string $targetRelease */
/** @var string|null $sourceSynced */
/** @var string|null $targetSynced */
/** @var array $jobMap */
/** @var array $options */

$sourceCategoryNames = [];
foreach ($sourceCourses as $course) {
    $sourceCategoryNames[$course['category'] !== '' ? $course['category'] : 'Uncategorised'] = true;
}
ksort($sourceCategoryNames);

$renderCategoryOptions = static function (array $categories, int $selected): void {
    foreach ($categories as $category) {
        $depth = max(1, (int) ($category['depth'] ?? 1));
        $label = str_repeat('· ', $depth - 1) . (string) $category['name'];
        $isSelected = (int) $category['id'] === $selected;
        echo '<option value="' . e((string) $category['id']) . '"' . ($isSelected ? ' selected' : '') . '>'
            . e($label) . '</option>';
    }
};

$statusLabel = static function (string $status): string {
    return ucfirst(str_replace('_', ' ', $status));
};
?>
<div class="page-head">
    <div>
        <h1>Courses</h1>
        <p class="muted">
            Source: Moodle <?= $sourceRelease !== '' ? e($sourceRelease) : '3.8' ?> ·
            <?= $sourceSynced ? 'refreshed ' . e(format_iso($sourceSynced)) : 'not refreshed yet' ?>
            &nbsp;|&nbsp;
            Target: Moodle <?= $targetRelease !== '' ? e($targetRelease) : '5.3.1' ?> ·
            <?= $targetSynced ? 'refreshed ' . e(format_iso($targetSynced)) : 'not refreshed yet' ?>
        </p>
    </div>
    <div class="page-actions">
        <form method="post" action="index.php" class="inline">
            <?= \App\Support\Csrf::field() ?>
            <input type="hidden" name="action" value="refresh">
            <input type="hidden" name="which" value="source">
            <input type="hidden" name="return" value="courses">
            <button class="btn btn-ghost btn-sm" type="submit">Refresh source</button>
        </form>
        <form method="post" action="index.php" class="inline">
            <?= \App\Support\Csrf::field() ?>
            <input type="hidden" name="action" value="refresh">
            <input type="hidden" name="which" value="target">
            <input type="hidden" name="return" value="courses">
            <button class="btn btn-ghost btn-sm" type="submit">Refresh target</button>
        </form>
    </div>
</div>

<form method="post" action="index.php" id="exportForm">
    <?= \App\Support\Csrf::field() ?>
    <input type="hidden" name="action" value="export">

    <section class="card">
        <div class="card-head">
            <div>
                <h2>Export options</h2>
                <p class="muted small">Courses are queued for background-style processing by the Jobs page or the worker CLI.</p>
            </div>
        </div>
        <div class="options-grid">
            <label class="field">
                <span>Target category for new courses</span>
                <select name="categoryid">
                    <?php if ($targetCategories === []): ?>
                        <option value="0">Refresh target to load categories</option>
                    <?php else: ?>
                        <?php $renderCategoryOptions($targetCategories, (int) $options['target_categoryid']); ?>
                    <?php endif; ?>
                </select>
            </label>
            <label class="check">
                <input type="checkbox" name="overwrite" value="1" <?= $options['overwrite'] ? 'checked' : '' ?>>
                <span>Overwrite existing target course with the same shortname</span>
            </label>
            <label class="check">
                <input type="checkbox" name="keep_course_id" value="1" <?= $options['keep_course_id'] ? 'checked' : '' ?>>
                <span>Keep same course ID when free on target</span>
            </label>
            <div class="hint">
                Safety backup:
                <strong><?= $options['safety_backup'] ? 'enabled' : 'disabled' ?></strong>.
                Same-ID restore is best effort and never deletes an existing different course to reuse its ID.
            </div>
        </div>
    </section>

    <div class="courses-grid">
        <section class="card">
            <div class="card-head">
                <div>
                    <h2>Source courses <span class="count-badge"><?= e((string) count($sourceCourses)) ?></span></h2>
                    <p class="muted small">Select the courses to export to the target site.</p>
                </div>
            </div>

            <?php if ($sourceCourses === []): ?>
                <p class="empty">No source courses loaded. Use <strong>Refresh source</strong> above.</p>
            <?php else: ?>
                <div class="toolbar">
                    <input type="search" id="sourceSearch" class="input" placeholder="Search courses…" autocomplete="off">
                    <select id="sourceCategoryFilter" class="input">
                        <option value="">All categories</option>
                        <?php foreach (array_keys($sourceCategoryNames) as $categoryName): ?>
                            <option value="<?= e($categoryName) ?>"><?= e($categoryName) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select id="sourceVisibilityFilter" class="input">
                        <option value="">Any visibility</option>
                        <option value="1">Visible</option>
                        <option value="0">Hidden</option>
                    </select>
                </div>

                <div class="selection-bar">
                    <label class="check">
                        <input type="checkbox" id="selectAllCourses">
                        <span>Select all</span>
                    </label>
                    <button type="button" class="btn btn-ghost btn-sm" id="clearSelection">Clear</button>
                    <span class="muted"><strong id="selectedCount">0</strong> selected</span>
                </div>

                <div class="table-wrap">
                    <table class="table courses-table" id="sourceTable">
                        <thead>
                        <tr>
                            <th class="col-check"></th>
                            <th>Course</th>
                            <th>Category</th>
                            <th>Visibility</th>
                            <th>Last modified</th>
                            <th class="num">Enrolled</th>
                            <th>Target</th>
                            <th>Migration</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($sourceCourses as $course): ?>
                            <?php
                            $shortLower = strtolower((string) $course['shortname']);
                            $exists = isset($targetShortnames[$shortLower]);
                            $job = $jobMap[$course['id']] ?? null;
                            ?>
                            <tr data-shortname="<?= e($course['shortname']) ?>"
                                data-category="<?= e($course['category'] !== '' ? $course['category'] : 'Uncategorised') ?>"
                                data-visible="<?= e((string) $course['visible']) ?>"
                                data-search="<?= e(strtolower($course['fullname'] . ' ' . $course['shortname'] . ' ' . $course['category'])) ?>">
                                <td class="col-check">
                                    <input type="checkbox" class="course-checkbox" name="courses[]" value="<?= e((string) $course['id']) ?>">
                                </td>
                                <td>
                                    <div class="strong"><?= e($course['fullname']) ?></div>
                                    <div class="muted small mono"><?= e($course['shortname']) ?> · id <?= e((string) $course['id']) ?></div>
                                </td>
                                <td class="small"><?= $course['category'] !== '' ? e($course['category']) : '<span class="muted">Uncategorised</span>' ?></td>
                                <td>
                                    <?php if ((int) $course['visible'] === 1): ?>
                                        <span class="badge badge-ok">Visible</span>
                                    <?php else: ?>
                                        <span class="badge badge-muted">Hidden</span>
                                    <?php endif; ?>
                                </td>
                                <td class="small" title="<?= e(format_datetime((int) $course['timemodified'])) ?>"><?= e(human_time((int) $course['timemodified'])) ?></td>
                                <td class="num small"><?= e((string) $course['enrolled']) ?></td>
                                <td class="small">
                                    <?php if ($exists): ?>
                                        <span class="badge badge-warn">will overwrite</span>
                                    <?php else: ?>
                                        <span class="badge badge-ok">new course</span>
                                    <?php endif; ?>
                                </td>
                                <td class="small">
                                    <?php if ($job !== null): ?>
                                        <span class="badge badge-<?= e(status_class((string) $job['status'])) ?>"><?= e($statusLabel((string) $job['status'])) ?></span>
                                    <?php else: ?>
                                        <span class="muted">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="export-bar">
                    <span class="muted">Target category: chosen above. Overwrite: <strong><?= $options['overwrite'] ? 'yes' : 'no' ?></strong>. Keep course ID: <strong><?= $options['keep_course_id'] ? 'yes' : 'no' ?></strong>.</span>
                    <button type="submit" class="btn btn-primary" id="exportButton" disabled>Export selected courses</button>
                </div>
            <?php endif; ?>
        </section>

        <section class="card">
            <div class="card-head">
                <div>
                    <h2>Target courses <span class="count-badge"><?= e((string) count($targetCourses)) ?></span></h2>
                    <p class="muted small">Existing courses on Moodle <?= $targetRelease !== '' ? e($targetRelease) : '5.3.1' ?>.</p>
                </div>
            </div>

            <?php if ($targetCourses === []): ?>
                <p class="empty">No target courses loaded. Use <strong>Refresh target</strong> above.</p>
            <?php else: ?>
                <div class="toolbar">
                    <input type="search" id="targetSearch" class="input" placeholder="Search target courses…" autocomplete="off">
                </div>
                <div class="table-wrap">
                    <table class="table courses-table" id="targetTable">
                        <thead>
                        <tr>
                            <th>Course</th>
                            <th>Category</th>
                            <th>Visibility</th>
                            <th>Last modified</th>
                            <th class="num">Enrolled</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($targetCourses as $course): ?>
                            <tr data-search="<?= e(strtolower($course['fullname'] . ' ' . $course['shortname'] . ' ' . $course['category'])) ?>">
                                <td>
                                    <div class="strong"><?= e($course['fullname']) ?></div>
                                    <div class="muted small mono"><?= e($course['shortname']) ?> · id <?= e((string) $course['id']) ?></div>
                                </td>
                                <td class="small"><?= $course['category'] !== '' ? e($course['category']) : '<span class="muted">Uncategorised</span>' ?></td>
                                <td>
                                    <?php if ((int) $course['visible'] === 1): ?>
                                        <span class="badge badge-ok">Visible</span>
                                    <?php else: ?>
                                        <span class="badge badge-muted">Hidden</span>
                                    <?php endif; ?>
                                </td>
                                <td class="small" title="<?= e(format_datetime((int) $course['timemodified'])) ?>"><?= e(human_time((int) $course['timemodified'])) ?></td>
                                <td class="num small"><?= e((string) $course['enrolled']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </div>
</form>
