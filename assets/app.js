(function () {
    'use strict';

    function setupCourses() {
        var form = document.getElementById('exportForm');
        if (!form) {
            return;
        }

        var checkboxes = Array.prototype.slice.call(form.querySelectorAll('.course-checkbox'));
        var selectAll = document.getElementById('selectAllCourses');
        var clearButton = document.getElementById('clearSelection');
        var countEl = document.getElementById('selectedCount');
        var exportButton = document.getElementById('exportButton');
        var sourceSearch = document.getElementById('sourceSearch');
        var categoryFilter = document.getElementById('sourceCategoryFilter');
        var visibilityFilter = document.getElementById('sourceVisibilityFilter');
        var targetSearch = document.getElementById('targetSearch');

        var sourceRows = Array.prototype.slice.call(document.querySelectorAll('#sourceTable tbody tr'));
        var targetRows = Array.prototype.slice.call(document.querySelectorAll('#targetTable tbody tr'));

        function visibleSourceRows() {
            return sourceRows.filter(function (row) { return !row.hidden; });
        }

        function updateSelection() {
            var checked = checkboxes.filter(function (box) { return box.checked; });
            if (countEl) {
                countEl.textContent = String(checked.length);
            }
            if (exportButton) {
                exportButton.disabled = checked.length === 0;
            }
            if (selectAll) {
                var rows = visibleSourceRows();
                var allChecked = rows.length > 0 && rows.every(function (row) {
                    var box = row.querySelector('.course-checkbox');
                    return box && box.checked;
                });
                selectAll.checked = allChecked;
                selectAll.indeterminate = !allChecked && rows.some(function (row) {
                    var box = row.querySelector('.course-checkbox');
                    return box && box.checked;
                });
            }
        }

        function filterSource() {
            var term = (sourceSearch ? sourceSearch.value : '').trim().toLowerCase();
            var category = categoryFilter ? categoryFilter.value : '';
            var visibility = visibilityFilter ? visibilityFilter.value : '';

            sourceRows.forEach(function (row) {
                var matches = true;
                if (term && (row.dataset.search || '').indexOf(term) === -1) {
                    matches = false;
                }
                if (category && row.dataset.category !== category) {
                    matches = false;
                }
                if (visibility && row.dataset.visible !== visibility) {
                    matches = false;
                }
                row.hidden = !matches;
            });
            updateSelection();
        }

        function filterTarget() {
            var term = (targetSearch ? targetSearch.value : '').trim().toLowerCase();
            targetRows.forEach(function (row) {
                row.hidden = term !== '' && (row.dataset.search || '').indexOf(term) === -1;
            });
        }

        if (selectAll) {
            selectAll.addEventListener('change', function () {
                var checked = selectAll.checked;
                visibleSourceRows().forEach(function (row) {
                    var box = row.querySelector('.course-checkbox');
                    if (box) {
                        box.checked = checked;
                    }
                });
                updateSelection();
            });
        }

        if (clearButton) {
            clearButton.addEventListener('click', function () {
                checkboxes.forEach(function (box) { box.checked = false; });
                updateSelection();
            });
        }

        checkboxes.forEach(function (box) {
            box.addEventListener('change', updateSelection);
        });

        if (sourceSearch) {
            sourceSearch.addEventListener('input', filterSource);
        }
        if (categoryFilter) {
            categoryFilter.addEventListener('change', filterSource);
        }
        if (visibilityFilter) {
            visibilityFilter.addEventListener('change', filterSource);
        }
        if (targetSearch) {
            targetSearch.addEventListener('input', filterTarget);
        }

        updateSelection();
    }

    function setupLogToggles() {
        document.querySelectorAll('.log-toggle').forEach(function (button) {
            button.addEventListener('click', function () {
                var target = document.getElementById(button.dataset.target);
                if (!target) {
                    return;
                }
                target.hidden = !target.hidden;
                button.textContent = target.hidden ? 'Log' : 'Hide log';
            });
        });
    }

    function badgeClass(status) {
        if (status === 'completed') { return 'badge badge-ok'; }
        if (status === 'failed') { return 'badge badge-bad'; }
        if (status === 'queued') { return 'badge badge-queued'; }
        if (['starting', 'backing_up', 'transferring', 'restoring'].indexOf(status) !== -1) {
            return 'badge badge-busy';
        }
        return 'badge badge-muted';
    }

    function statusLabel(status) {
        var label = status.replace(/_/g, ' ');
        return label.charAt(0).toUpperCase() + label.slice(1);
    }

    function setupJobsPolling() {
        var table = document.getElementById('jobsTable');
        if (!table) {
            return;
        }

        var wasActive = parseInt(table.dataset.active || '0', 10) > 0;
        var queued = parseInt(table.dataset.queued || '0', 10);
        if (!wasActive && queued === 0) {
            return;
        }

        function updateCounts(counts, queuedCount, activeCount) {
            var map = {
                queued: counts.queued || 0,
                completed: counts.completed || 0,
                failed: counts.failed || 0,
                active: activeCount
            };
            Object.keys(map).forEach(function (key) {
                var el = document.querySelector('[data-count="' + key + '"]');
                if (el) {
                    el.textContent = String(map[key]);
                }
            });
        }

        function poll() {
            fetch('index.php?p=jobs_json', { headers: { Accept: 'application/json' }, cache: 'no-store' })
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error('bad response');
                    }
                    return response.json();
                })
                .then(function (data) {
                    (data.jobs || []).forEach(function (job) {
                        var badge = document.querySelector('[data-job-status="' + job.id + '"]');
                        if (badge) {
                            badge.textContent = statusLabel(job.status);
                            badge.className = badgeClass(job.status);
                        }
                        var bar = document.querySelector('[data-job-progress="' + job.id + '"]');
                        if (bar) {
                            bar.style.width = Math.max(0, Math.min(100, parseInt(job.progress, 10) || 0)) + '%';
                        }
                        var step = document.querySelector('[data-job-step="' + job.id + '"]');
                        if (step && job.step) {
                            step.textContent = job.step;
                        }
                        var target = document.querySelector('[data-job-target="' + job.id + '"]');
                        if (target && job.target_courseid && !target.querySelector('.mono')) {
                            target.innerHTML = '<span class="mono">id ' + job.target_courseid + '</span>';
                        }
                    });
                    updateCounts(data.counts || {}, data.queued || 0, data.active || 0);

                    var activeNow = parseInt(data.active || '0', 10);
                    if (wasActive && activeNow === 0) {
                        window.location.reload();
                        return;
                    }
                    wasActive = activeNow > 0;
                })
                .catch(function () {
                    /* transient errors are ignored; next tick retries */
                });
        }

        window.setInterval(poll, 3000);
    }

    document.addEventListener('DOMContentLoaded', function () {
        setupCourses();
        setupLogToggles();
        setupJobsPolling();
    });
})();
