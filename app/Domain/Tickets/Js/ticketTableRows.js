/**
 * The to-do table (showAll) loads with its first rows complete. The others hold text (tableRows.blade.php):
 * sorting, totals, columns and the export work with those as they are. A plain row gets its controls
 * (status, person, due date, …) from the server when it comes near the screen.
 */
leantime.ticketTableRows = (function () {

    var url = function (action) {
        return leantime.appUrl + '/hx/tickets/tableRows/' + action;
    };

    // A row the export needs may sit on a page of the table nobody opened: ask in parts.
    var AT_ONCE = 200;

    var post = function (action, ids) {
        return fetch(url(action), {
            method: 'POST',
            credentials: 'include',
            headers: { 'HX-Request': 'true', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
            body: new URLSearchParams({ ids: ids.join(',') })
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            return response;
        });
    };

    var tableOf = function (tables, row) {
        for (var i = 0; i < tables.tables().context.length; i++) {
            if (tables.table(i).body().contains(row)) {
                return tables.table(i);
            }
        }
        return null;
    };

    // Menus the page doesn't have yet: the statuses of another project on a program's table.
    var addMenus = function (loaded, page) {
        loaded.querySelectorAll('template[data-lt-chip-choices]').forEach(function (menu) {
            var name = menu.getAttribute('data-lt-chip-choices');
            if (!page.querySelector('template[data-lt-chip-choices="' + CSS.escape(name) + '"]')) {
                page.appendChild(menu);
            }
        });
    };

    // Cell by cell, not the row as a whole: DataTables holds on to the row and its cells, also those
    // of columns that are switched off, and keeps the values it sorts by.
    var complete = function (table, row, loadedRow) {
        Array.from(loadedRow.cells).forEach(function (loadedCell, column) {
            var cell = table.cell(row, column).node();
            if (cell) {
                cell.replaceChildren.apply(cell, Array.from(loadedCell.childNodes));
                if (loadedCell.hasAttribute('data-export')) {
                    cell.setAttribute('data-export', loadedCell.getAttribute('data-export'));
                }
            }
        });
        row.removeAttribute('data-lt-row-plain');
        row.setAttribute('data-lt-row', loadedRow.getAttribute('data-lt-row'));
    };

    /**
     * @param {Object} tables DataTables API of the page's tables (one per group)
     * @param {function} onInputChange what a changed field in a row does
     */
    var init = function (tables, onInputChange) {
        var waiting = new Map(); // to-do id -> plain row, for the next request
        var asked = new Set(); // to-do ids of requests that aren't back yet
        var timer = null;
        var editable = tables.table(0).node().hasAttribute('data-lt-editable');

        var initDatePickers = function () {
            if (editable) {
                leantime.ticketsController.initDueDateTimePickers();
            }
        };

        var load = function () {
            var rows = new Map(Array.from(waiting).slice(0, AT_ONCE));
            rows.forEach(function (row, id) { waiting.delete(id); asked.add(id); });
            if (waiting.size > 0) {
                timer = setTimeout(load, 0);
            }

            post('rows', Array.from(rows.keys())).then(function (response) { return response.text(); }).then(function (html) {
                var loaded = new DOMParser().parseFromString(html, 'text/html');
                var page = tables.table(0).node().closest('.maincontentinner') || document.body;
                var changed = new Set();
                addMenus(loaded, page);

                loaded.querySelectorAll('tr[data-lt-row]').forEach(function (loadedRow) {
                    var row = rows.get(loadedRow.getAttribute('data-lt-row'));
                    var table = row && row.isConnected ? tableOf(tables, row) : null;
                    if (!table) {
                        return; // sorted to another page of the table meanwhile: loads when it is back
                    }
                    // Before the cells move to their row: those of columns that are switched off are on
                    // no page, and need this too.
                    if (editable) {
                        jQuery(loadedRow).find('input').on('change', onInputChange);
                    } else {
                        leantime.authController.makeInputReadonly(loadedRow);
                    }
                    complete(table, row, loadedRow);
                    changed.add(table.node());
                    leantime.initLoadedContent(row);
                });

                if (changed.size > 0) {
                    initDatePickers();
                }
                changed.forEach(function (table) {
                    table.dispatchEvent(new CustomEvent('lt:rows:completed'));
                });
                rows.forEach(function (row, id) { asked.delete(id); });
                watch();
            }).catch(function (error) {
                rows.forEach(function (row, id) { asked.delete(id); });
                console.error('Could not load the rows', error);
                jQuery.growl({ message: leantime.i18n.__('notification.internal_error'), style: 'error' });
            });
        };

        var nearScreen = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    nearScreen.unobserve(entry.target);
                    waiting.set(entry.target.getAttribute('data-lt-row-plain'), entry.target);
                }
            });
            if (waiting.size > 0) {
                clearTimeout(timer);
                timer = setTimeout(load, 40);
            }
        }, { rootMargin: '600px' });

        var watch = function () {
            nearScreen.disconnect();
            tables.tables().nodes().toArray().forEach(function (table) {
                table.querySelectorAll('tr[data-lt-row-plain]').forEach(function (row) {
                    var id = row.getAttribute('data-lt-row-plain');
                    if (!waiting.has(id) && !asked.has(id)) {
                        nearScreen.observe(row);
                    }
                });
            });
        };

        // Another page of the table, or another order.
        tables.on('draw.dt', watch);
        // The due dates of rows that were completed while their column was switched off.
        tables.on('column-visibility.dt', initDatePickers);
        watch();
    };

    /**
     * Fills in the descriptions the export needs, of the rows that are still plain.
     *
     * @param {Object} table DataTables API of the exported table
     * @returns {Promise<void>}
     */
    var addDescriptions = function (table) {
        var plain = table.rows().nodes().toArray().filter(function (row) {
            return row.hasAttribute('data-lt-row-plain') && !row.hasAttribute('data-lt-described');
        });
        var parts = [];
        for (var i = 0; i < plain.length; i += AT_ONCE) {
            parts.push(plain.slice(i, i + AT_ONCE));
        }

        return parts.reduce(function (before, part) {
            return before.then(function () {
                return post('descriptions', part.map(function (row) { return row.getAttribute('data-lt-row-plain'); }));
            }).then(function (response) { return response.json(); }).then(function (descriptions) {
                part.forEach(function (row) {
                    var cell = table.cell(row, '.description-col').node();
                    cell.setAttribute('data-export', descriptions[row.getAttribute('data-lt-row-plain')] || '');
                    row.setAttribute('data-lt-described', '');
                });
            });
        }, Promise.resolve());
    };

    return {
        init: init,
        addDescriptions: addDescriptions
    };
})();
