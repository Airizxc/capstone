/**
 * SMS 2 — Co-Curricular Module UI Enhancer
 * Strictly isolated to modules/cocurricular/ pages.
 * Provides:
 *  - Active subnav item auto-centering on narrow viewports
 *  - Lightweight non-destructive client-side pagination & live filter for tables marked with [data-cc-paginate]
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        // 1. Scroll active subnav pill into view on smaller viewports
        var activeSubnav = document.querySelector('.cc-subnav .cc-subnav-link.is-active');
        if (activeSubnav && typeof activeSubnav.scrollIntoView === 'function') {
            try {
                activeSubnav.scrollIntoView({ behavior: 'auto', block: 'nearest', inline: 'center' });
            } catch (e) {
                // ignore older browsers
            }
        }

        // 2. Non-destructive table pagination & optional live search/status filter
        var tables = document.querySelectorAll('table[data-cc-paginate]');
        tables.forEach(function (table) {
            var tbody = table.querySelector('tbody');
            if (!tbody) return;

            var pageSize = parseInt(table.getAttribute('data-cc-page-size') || '10', 10);
            if (!pageSize || pageSize < 1) pageSize = 10;

            var pagerSelector = table.getAttribute('data-cc-pager-target');
            var pagerHost = pagerSelector ? document.querySelector(pagerSelector) : null;
            if (!pagerHost) {
                var card = table.closest('.cc-card') || table.closest('.card') || table.parentElement;
                if (card) {
                    pagerHost = document.createElement('div');
                    pagerHost.className = 'cc-pagination-bar cc-no-print';
                    card.appendChild(pagerHost);
                }
            }
            if (!pagerHost) return;

            var searchSelector = table.getAttribute('data-cc-search-input');
            var filterSelector = table.getAttribute('data-cc-status-select');
            var countSelector  = table.getAttribute('data-cc-count-badge');
            var searchInput = searchSelector ? document.querySelector(searchSelector) : null;
            var statusSelect = filterSelector ? document.querySelector(filterSelector) : null;
            var countBadge = countSelector ? document.querySelector(countSelector) : null;

            var currentPage = 1;

            function getAllRows() {
                return Array.prototype.slice.call(tbody.querySelectorAll('tr:not(.cc-empty-filter-row)'));
            }

            function getFilteredRows() {
                var q = searchInput ? searchInput.value.trim().toLowerCase() : '';
                var st = statusSelect ? statusSelect.value.trim().toLowerCase() : '';

                return getAllRows().filter(function (row) {
                    var rowStatus = (row.getAttribute('data-status') || '').toLowerCase();
                    var matchesStatus = (st === '' || rowStatus === st);
                    var matchesQuery = (q === '' || (row.textContent || '').toLowerCase().indexOf(q) !== -1);
                    return matchesStatus && matchesQuery;
                });
            }

            function render() {
                var allRows = getAllRows();
                var filtered = getFilteredRows();
                var total = filtered.length;
                var totalPages = Math.max(1, Math.ceil(total / pageSize));
                if (currentPage > totalPages) currentPage = totalPages;
                if (currentPage < 1) currentPage = 1;

                var start = (currentPage - 1) * pageSize;
                var end = start + pageSize;

                // Hide all rows first, then show current slice
                allRows.forEach(function (r) { r.style.display = 'none'; });
                filtered.slice(start, end).forEach(function (r) { r.style.display = ''; });

                // Empty filter row handling
                var emptyRow = tbody.querySelector('tr.cc-empty-filter-row');
                if (total === 0 && allRows.length > 0) {
                    if (!emptyRow) {
                        var colCount = (table.querySelectorAll('thead th').length) || 6;
                        emptyRow = document.createElement('tr');
                        emptyRow.className = 'cc-empty-filter-row';
                        emptyRow.innerHTML = '<td colspan="' + colCount + '" class="text-center py-4 text-muted">'
                            + '<i class="fas fa-search me-1"></i> No matching records found for your current filter.</td>';
                        tbody.appendChild(emptyRow);
                    }
                    emptyRow.style.display = '';
                } else if (emptyRow) {
                    emptyRow.style.display = 'none';
                }

                // Update count badge if wired
                if (countBadge) {
                    var noun = countBadge.getAttribute('data-cc-noun') || 'record';
                    countBadge.textContent = total + ' ' + noun + (total === 1 ? '' : 's');
                }

                // Render pager controls
                if (total <= pageSize && totalPages === 1) {
                    pagerHost.style.display = total > 0 ? 'flex' : 'none';
                    pagerHost.innerHTML = '<span>Showing <strong>' + total + '</strong> of <strong>' + total + '</strong> record' + (total === 1 ? '' : 's') + '</span>'
                        + '<span class="small">Page 1 of 1</span>';
                    return;
                }

                pagerHost.style.display = 'flex';
                var fromIdx = total === 0 ? 0 : start + 1;
                var toIdx = Math.min(end, total);

                var infoHtml = '<span>Showing <strong>' + fromIdx + '–' + toIdx + '</strong> of <strong>' + total + '</strong> records</span>';
                var btnsHtml = '<div class="cc-pagination-btns" role="navigation" aria-label="Table pagination">';
                btnsHtml += '<button type="button" class="cc-page-btn" data-cc-page="' + (currentPage - 1) + '"' + (currentPage <= 1 ? ' disabled' : '') + ' aria-label="Previous page">&lsaquo;</button>';

                var startP = Math.max(1, currentPage - 2);
                var endP = Math.min(totalPages, startP + 4);
                if (endP - startP < 4) startP = Math.max(1, endP - 4);

                for (var p = startP; p <= endP; p++) {
                    btnsHtml += '<button type="button" class="cc-page-btn' + (p === currentPage ? ' is-active' : '') + '" data-cc-page="' + p + '">' + p + '</button>';
                }
                btnsHtml += '<button type="button" class="cc-page-btn" data-cc-page="' + (currentPage + 1) + '"' + (currentPage >= totalPages ? ' disabled' : '') + ' aria-label="Next page">&rsaquo;</button>';
                btnsHtml += '</div>';

                pagerHost.innerHTML = infoHtml + btnsHtml;

                pagerHost.querySelectorAll('.cc-page-btn[data-cc-page]').forEach(function (btn) {
                    btn.addEventListener('click', function () {
                        var targetPage = parseInt(btn.getAttribute('data-cc-page') || '1', 10);
                        if (!isNaN(targetPage) && targetPage >= 1 && targetPage <= totalPages) {
                            currentPage = targetPage;
                            render();
                        }
                    });
                });
            }

            if (searchInput) {
                searchInput.addEventListener('input', function () {
                    currentPage = 1;
                    render();
                });
            }
            if (statusSelect) {
                statusSelect.addEventListener('change', function () {
                    currentPage = 1;
                    render();
                });
            }

            // Re-render if rows change status dynamically (e.g., AJAX approve/reject)
            table._ccRefreshPagination = render;
            render();
        });
    });
})();
