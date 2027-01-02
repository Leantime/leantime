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
            if (tables.table(i).row(row).any()) {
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
    // of columns that are switched off. Returns whether a value was changed since the page loaded:
    // sorting, totals and the export then use the new one.
    var complete = function (table, row, loadedRow) {
        var changed = false;
        Array.from(loadedRow.cells).forEach(function (loadedCell, column) {
            var cell = table.cell(row, column).node();
            if (!cell) {
                return;
            }
            ['data-order', 'data-export'].forEach(function (name) {
                var value = loadedCell.getAttribute(name);
                if (value !== null && value !== cell.getAttribute(name)) {
                    changed = changed || name === 'data-order';
                    cell.setAttribute(name, value);
                }
            });
            // Grouped by parent, the page shows the parent at the top. The row alone only knows the next one.
            var parent = cell.querySelector('[data-lt-parent]');
            var loadedParent = loadedCell.querySelector('[data-lt-parent]');
            if (parent && loadedParent) {
                loadedParent.replaceWith(parent);
            }
            cell.replaceChildren.apply(cell, Array.from(loadedCell.childNodes));
            jQuery(cell).removeData('order'); // what the export remembered
        });
        row.removeAttribute('data-lt-row-plain');
        row.setAttribute('data-lt-row', loadedRow.getAttribute('data-lt-row'));
        if (changed) {
            table.row(row).invalidate('dom');
        }

        return changed;
    };

    /**
     * Does something that changes how high rows are, without moving the row in the middle of the screen:
     * the page scrolls along with it.
     *
     * @param {function} change
     */
    var keepPlace = function (change) {
        var middle = window.innerHeight / 2;
        var row = Array.from(document.querySelectorAll('.ticketTable > tbody > tr')).find(function (row) {
            var place = row.getBoundingClientRect();
            return place.height > 0 && place.bottom > middle;
        });
        // Above or below the table nothing needs to stay.
        if (!row || row.getBoundingClientRect().top > window.innerHeight) {
            change();
            return;
        }
        var before = row.getBoundingClientRect().top;
        change();
        if (document.contains(row)) {
            window.scrollBy({ top: row.getBoundingClientRect().top - before, behavior: 'instant' });
        }
    };

    var stopLast = function () {};

    /**
     * @param {Object} tables DataTables API of the page's tables (one per group)
     * @param {function} onInputChange what a changed field in a row does
     */
    var init = function (tables, onInputChange) {
        var waiting = new Map(); // to-do id -> plain row, for the next request
        var asked = new Set(); // to-do ids that were asked for: one that is gone by now doesn't come back
        var timer = null;
        var stopped = false;
        var pause = 0; // before asking again after a request failed, in ms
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
                if (stopped) {
                    return;
                }
                var loaded = new DOMParser().parseFromString(html, 'text/html');
                var page = tables.table(0).node().closest('.maincontentinner') || document.body;
                var completed = new Map(); // table -> whether one of its values changed
                addMenus(loaded, page);

                keepPlace(function () {
                    loaded.querySelectorAll('tr[data-lt-row]').forEach(function (loadedRow) {
                        var row = rows.get(loadedRow.getAttribute('data-lt-row'));
                        var table = row ? tableOf(tables, row) : null;
                        if (!table) {
                            return;
                        }
                        // Before the cells move to their row: those of columns that are switched off are on
                        // no page, and need this too.
                        if (editable) {
                            jQuery(loadedRow).find('input').on('change', onInputChange);
                        } else {
                            leantime.authController.makeInputReadonly(loadedRow);
                        }
                        completed.set(table.node(), complete(table, row, loadedRow) || completed.get(table.node()) || false);
                        leantime.initLoadedContent(row);
                    });

                    if (completed.size > 0) {
                        initDatePickers();
                    }
                    completed.forEach(function (changed, table) {
                        if (changed) {
                            tables.table(table).draw('page'); // the totals; the order stays
                        }
                        table.dispatchEvent(new CustomEvent('lt:rows:completed'));
                    });
                });
                pause = 0;
                watch();
            }).catch(function (error) {
                rows.forEach(function (row, id) { asked.delete(id); });
                console.error('Could not load the rows', error);
                if (pause === 0) {
                    jQuery.growl({ message: leantime.i18n.__('notification.internal_error'), style: 'error' });
                }
                pause = Math.min(60000, pause * 2 || 5000);
                setTimeout(watch, pause);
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
            if (stopped) {
                return;
            }
            tables.tables().nodes().toArray().forEach(function (table) {
                table.querySelectorAll('tr[data-lt-row-plain]').forEach(function (row) {
                    var id = row.getAttribute('data-lt-row-plain');
                    if (!waiting.has(id) && !asked.has(id)) {
                        nearScreen.observe(row);
                    }
                });
            });
        };

        // The page swaps in a new table after a to-do was saved in its window.
        stopLast();
        stopLast = function () {
            stopped = true;
            clearTimeout(timer);
            nearScreen.disconnect();
        };

        // Another page of the table, or another order. A field gets its date picker when it is on the
        // page: not yet if its row was completed while another page of the table was open, or while
        // its column was switched off.
        tables.on('draw.dt', function () {
            watch();
            // Every table of a grouped page draws: only look at all fields when one still needs it.
            if (document.querySelector('.quickDueDates:not(.hasDatepicker)')) {
                initDatePickers();
            }
        });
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
                    if (!row.hasAttribute('data-lt-row-plain')) {
                        return; // completed meanwhile, with its description
                    }
                    var cell = table.cell(row, '.description-col').node();
                    cell.setAttribute('data-export', descriptions[row.getAttribute('data-lt-row-plain')] || '');
                    row.setAttribute('data-lt-described', '');
                });
            });
        }, Promise.resolve());
    };

    return {
        init: init,
        keepPlace: keepPlace,
        addDescriptions: addDescriptions
    };
})();
