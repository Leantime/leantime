leantime.timesheetsController = (function () {
    var closeModal = false;

    /**
     * All Timesheets: its rows come as values in #allTimesheetsRows (TimesheetTableRows in PHP lists
     * them in this order), and a row's HTML is only built when it is shown.
     */
    var allTimesheetsColumns = function (source) {
        var canEdit = source.getAttribute('data-can-edit') === '1';
        var canManage = source.getAttribute('data-can-manage') === '1';
        var editLabel = source.getAttribute('data-edit-label');

        var text = function (value) {
            return value.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
        };

        /** `value` sorts and exports the cell, `html` shows it, `exported` when the file says something else. */
        var column = function (value, html, exported) {
            return {
                data: null,
                render: function (data, type, row) {
                    if (type === 'display') {
                        return html(row);
                    }

                    return type === 'export' && exported ? exported(row) : value(row);
                }
            };
        };
        var at = function (index) {
            return function (row) {
                return row[index];
            };
        };
        var textAt = function (index) {
            return function (row) {
                return text(row[index]);
            };
        };
        var linkTo = function (path, idIndex, textIndex) {
            return function (row) {
                return '<a href="' + path + text(row[idIndex]) + '">' + text(row[textIndex]) + '</a>';
            };
        };
        /** Sorts and exports as the cell's HTML, like a column DataTables reads from the page. */
        var textColumn = function (index) {
            return column(function (row) {
                return row[index].trim().replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
            }, textAt(index));
        };
        /** The date it was marked, or a checkbox to mark it. */
        var marked = function (index, name) {
            return column(function (row) {
                return row[index] === null ? '' : row[index];
            }, function (row) {
                if (row[index] !== null) {
                    return text(row[index]);
                }

                return canManage ? '<input type="checkbox" name="' + name + '[]" class="' + name + '" value="' + text(row[0]) + '" />' : '';
            });
        };

        return [
            column(at(0), function (row) {
                return canEdit
                    ? '<a href="' + leantime.appUrl + '/timesheets/editTime/' + text(row[0]) + '" class="editTimeModal">#' + text(row[0]) + ' - ' + text(editLabel) + ' </a>'
                    : '#' + text(row[0]);
            }),
            // Sorts on the stored UTC value; exports the date the user sees.
            column(at(1), textAt(2), at(2)),
            column(at(3), function (row) {
                return text(row[3]) + ' <small class="tw-opacity-60 tw-whitespace-nowrap">(' + text(row[4]) + ')</small>';
            }),
            column(at(5), textAt(5)),
            column(at(6), textAt(6)),
            column(at(8), linkTo('#/tickets/showTicket/', 7, 8)),
            column(at(10), linkTo(leantime.appUrl + '/projects/showProject/', 9, 10)),
            column(at(12), linkTo(leantime.appUrl + '/clients/showClient/', 11, 12)),
            textColumn(13),
            // A translated label, which may hold HTML.
            column(at(14), at(14)),
            textColumn(15),
            textColumn(16),
            textColumn(17),
            marked(18, 'invoicedEmpl'),
            marked(19, 'invoicedComp'),
            marked(20, 'paid')
        ];
    };

    /** Ids of the boxes ticked on table pages that are not on screen (those rows are not in the document), by name. */
    var ticksOnOtherPages = function (table) {
        var ticks = {};
        table.$('input:checked').toArray().forEach(function (box) {
            if (!box.isConnected) {
                (ticks[box.name] = ticks[box.name] || []).push(box.value);
            }
        });

        return ticks;
    };

    /** Save sends the ticks of every table page, and "Select all" shows the page on screen. */
    var keepTicksAcrossPages = function (table) {
        var form = jQuery('#allTimesheetsTable').closest('form');

        form.on('submit', function () {
            form.find('.tickOnOtherPage').remove();
            // One field for all ids: PHP drops the fields of a request after the first 1000 (max_input_vars).
            jQuery.each(ticksOnOtherPages(table), function (name, ids) {
                jQuery('<input type="hidden" class="tickOnOtherPage" />')
                    .attr('name', 'otherPages[' + name.replace('[]', '') + ']').val(ids.join(',')).appendTo(form);
            });
        });

        jQuery('#allTimesheetsTable').on('draw.dt', function () {
            var body = jQuery(this).find('tbody');
            jQuery.each({ checkAllEmpl: 'invoicedEmpl', checkAllComp: 'invoicedComp', checkAllPaid: 'paid' }, function (selectAll, name) {
                var boxes = body.find('input.' + name);
                jQuery('#' + selectAll).prop('checked', boxes.length > 0 && boxes.not(':checked').length === 0);
            });
        });
    };

    var initTimesheetsTable = function (groupBy) {
        jQuery(document).ready(function () {
            var rowsSource = document.getElementById('allTimesheetsRows');
            var rowOptions = rowsSource ? {
                "data": JSON.parse(rowsSource.textContent),
                "columns": allTimesheetsColumns(rowsSource),
                "deferRender": true
            } : {};

            var allTimesheets = jQuery("#allTimesheetsTable").DataTable(jQuery.extend(rowOptions, {
                "language": {
                    "decimal":        leantime.i18n.__("datatables.decimal"),
                    "emptyTable":     leantime.i18n.__("datatables.emptyTable"),
                    "info":           leantime.i18n.__("datatables.info"),
                    "infoEmpty":      leantime.i18n.__("datatables.infoEmpty"),
                    "infoFiltered":   leantime.i18n.__("datatables.infoFiltered"),
                    "infoPostFix":    leantime.i18n.__("datatables.infoPostFix"),
                    "thousands":      leantime.i18n.__("datatables.thousands"),
                    "lengthMenu":     leantime.i18n.__("datatables.lengthMenu"),
                    "loadingRecords": leantime.i18n.__("datatables.loadingRecords"),
                    "processing":     leantime.i18n.__("datatables.processing"),
                    "search":         leantime.i18n.__("datatables.search"),
                    "zeroRecords":    leantime.i18n.__("datatables.zeroRecords"),
                    "paginate": {
                        "first":      leantime.i18n.__("datatables.first"),
                        "last":       leantime.i18n.__("datatables.last"),
                        "next":       leantime.i18n.__("datatables.next"),
                        "previous":   leantime.i18n.__("datatables.previous"),
                    },
                    "aria": {
                        "sortAscending":  leantime.i18n.__("datatables.sortAscending"),
                        "sortDescending":leantime.i18n.__("datatables.sortDescending"),
                    },
                    "buttons": {
                        colvis: leantime.i18n.__("datatables.buttons.colvis"),
                        csv: leantime.i18n.__("datatables.buttons.download")
                    }

                },
                // More columns than the page is wide: the table scrolls inside its box (tables.css).
                "dom": '<"top">r<"lt-table-scroll lt-table-scroll--overflowing"t><"bottom"ilp><"clear">',
                "searching": false,
                "stateSave": true,
                "displayLength":100,

            }));

            keepTicksAcrossPages(allTimesheets);

            var buttons = new jQuery.fn.dataTable.Buttons(allTimesheets, {
                buttons: [
                    {
                        extend: 'csvHtml5',
                        title: leantime.i18n.__("label.filename_fileexport"),
                        charset: 'utf-8',
                        bom: true,
                        exportOptions: {
                            orthogonal: 'export',
                            format: {
                                body: function ( data, row, column, node ) {
                                    // data-export: the value the user sees when the sort key is a raw UTC date.
                                    if ( typeof jQuery(node).attr('data-export') !== 'undefined') {
                                        return jQuery(node).attr('data-export');
                                    }
                                    if ( typeof jQuery(node).data('order') !== 'undefined') {
                                        data = jQuery(node).data('order');
                                    }
                                    return data;
                                }
                            }
                        }
                }, {
                    extend: 'colvis',
                    columns: ':not(.noVis)'
                }
                ]
            }).container().appendTo(jQuery('#tableButtons'));

            jQuery('#allTimesheetsTable').on('column-visibility.dt', function ( e, settings, column, state ) {
                allTimesheets.draw(false);
            });
        });
    };

    var initEditTimeModal = function () {
        var canvasoptions = {
            sizes: {
                minW:  700,
                minH: 1000,
            },
            resizable: true,
            autoSizable: true,
            callbacks: {
                beforeShowCont: function () {
                    jQuery(".showDialogOnLoad").show();
                    if (closeModal === true) {
                        closeModal = false;
                        leantime.modals.closeModal();
                    }
                },
                afterShowCont: function () {
                    jQuery(".editTimeModal").nyroModal(canvasoptions);
                },
                beforeClose: function () {
                    leantime.modals.refreshAfterModalClose();
                }
            },
            titleFromIframe: true

        };

        jQuery(".editTimeModal").nyroModal(canvasoptions);

        // All Timesheets builds a page of rows when it is shown: its links are new then.
        jQuery("#allTimesheetsTable").on('draw.dt', function () {
            jQuery(this).find(".editTimeModal").filter(function () {
                return !jQuery(this).data('nmObj');
            }).nyroModal(canvasoptions);
        });
    };

    /**
     * Decimal hours as "1h 15m" (display only, #2004). Mirrors Format::hoursMinutes() in PHP.
     */
    var formatHoursMinutes = function (decimalHours) {
        var hours = parseFloat(decimalHours);
        if (isNaN(hours)) {
            return '';
        }

        var totalMinutes = Math.round(Math.abs(hours) * 60);
        var sign = (hours < 0 && totalMinutes > 0) ? '-' : '';
        var wholeHours = Math.floor(totalMinutes / 60);
        var minutes = String(totalMinutes % 60).padStart(2, '0');
        var pattern = leantime.i18n.__("text.hours_minutes_short") || '%sh %sm';

        return sign + pattern.replace('%s', wholeHours).replace('%s', minutes);
    };

    /**
     * Hover hint on the weekly grid: each hour input and row total shows its value as hours +
     * minutes. Uses the native title attribute so it follows live edits without re-initialising
     * tooltips. The footer total <td>s are deliberately left untouched (their markup is asserted
     * by acceptance tests).
     */
    var refreshHoursMinutesTitles = function (tableSelector) {
        var table = jQuery(tableSelector);

        table.find("input.hourCell").each(function () {
            jQuery(this).attr("title", formatHoursMinutes(jQuery(this).val().replace(',', '.')));
        });

        table.find(".rowSum strong").each(function () {
            jQuery(this).attr("title", formatHoursMinutes(jQuery(this).text()));
        });
    };

    // Make public what you want to have public, everything else is private
    /**
     * Keeps a project select and a to-do select in step:
     *  - picking a project narrows the to-do list to that project's to-dos and clears the to-do;
     *  - picking a to-do selects its project.
     * To-do options carry `data-value="{projectId}"`. A project value of "" or "all" shows every to-do.
     * A list with more to-dos than the page holds (data-lt-search-url) asks the server for them.
     *
     * With a client select (optional, "all" shows everything) the three go together: picking a client clears
     * the project and the to-do and narrows both lists to that client, and a project selects its client.
     * Project options carry `data-client-id`.
     */
    var initProjectTicketSync = function (projectSelect, ticketSelect, clientSelect) {
        if (!projectSelect || !ticketSelect) {
            return;
        }

        // The handlers set each other's select, and setting a value fires `change`. These flags
        // stop the echo: a to-do pick sets the project (which must not then clear that to-do), and a
        // project pick clears the to-do (which must not then set the project again).
        var settingProjectFromTicket = false;
        var clearingTicket = false;
        var settingClientFromProject = false;
        var lastProject = projectSelect.value;
        var lastClient = clientSelect ? clientSelect.value : 'all';

        var clientOfProject = function (projectId) {
            var option = Array.prototype.find.call(projectSelect.options, function (candidate) {
                return candidate.value === projectId;
            });

            return option ? option.getAttribute('data-client-id') : null;
        };

        var showOnly = function (select, belongs) {
            Array.prototype.forEach.call(select.options, function (option) {
                option.style.display = option.value === '' || belongs(option) ? '' : 'none';
            });
        };

        var showTicketsOfProject = function (projectId) {
            var showAll = projectId === '' || projectId === 'all';
            var clientId = clientSelect ? clientSelect.value : 'all';
            showOnly(ticketSelect, function (option) {
                if (!showAll) {
                    return option.getAttribute('data-value') === projectId;
                }

                return clientId === 'all' || clientOfProject(option.getAttribute('data-value')) === clientId;
            });
        };

        // A long list has only the newest to-dos: get the newest ones of this project or client.
        var loadTicketsOfProject = function (projectId) {
            if (!ticketSelect.hasAttribute('data-lt-search-url')) {
                return;
            }
            if (clientSelect) {
                leantime.selectController.narrow(ticketSelect, 'clientId', clientSelect.value === 'all' ? 0 : clientSelect.value);
            }
            leantime.selectController.narrow(ticketSelect, 'projectId', projectId === '' || projectId === 'all' ? 0 : projectId);
        };

        var showProjectsOfClient = function () {
            showOnly(projectSelect, function (option) {
                return clientSelect.value === 'all' || option.getAttribute('data-client-id') === clientSelect.value;
            });
        };

        var clearTicket = function () {
            clearingTicket = true;
            leantime.selectController.setValue(ticketSelect, '');
            clearingTicket = false;
        };

        var selectClientOfProject = function () {
            var clientId = clientOfProject(projectSelect.value);
            var isListed = Array.prototype.some.call(clientSelect.options, function (option) {
                return option.value === clientId;
            });
            if (isListed && clientSelect.value !== clientId) {
                settingClientFromProject = true;
                leantime.selectController.setValue(clientSelect, clientId);
                settingClientFromProject = false;
            }
            lastClient = clientSelect.value;
            showProjectsOfClient();
        };

        projectSelect.addEventListener('change', function () {
            // Picking the same project again is no change: the to-do stays.
            if (clientSelect && projectSelect.value === lastProject) {
                return;
            }
            lastProject = projectSelect.value;
            // Clear first, filter second: setting the value of an enhanced select rewrites its
            // <option>s from the dropdown's own copy, which would undo a filter applied before it.
            if (!settingProjectFromTicket) {
                clearTicket();
            }
            if (clientSelect) {
                selectClientOfProject();
            }
            showTicketsOfProject(projectSelect.value);
            loadTicketsOfProject(projectSelect.value);
        });

        ticketSelect.addEventListener('change', function () {
            if (clearingTicket) {
                return;
            }
            var pickedOption = ticketSelect.options[ticketSelect.selectedIndex];
            var projectId = pickedOption ? pickedOption.getAttribute('data-value') : null;
            if (!projectId || projectSelect.value === projectId) {
                return;
            }
            settingProjectFromTicket = true;
            leantime.selectController.setValue(projectSelect, projectId);
            settingProjectFromTicket = false;
        });

        if (!clientSelect) {
            return;
        }

        clientSelect.addEventListener('change', function () {
            if (settingClientFromProject || clientSelect.value === lastClient) {
                return;
            }
            lastClient = clientSelect.value;
            lastProject = '';
            leantime.selectController.setValue(projectSelect, '');
            clearTicket();
            showProjectsOfClient();
            showTicketsOfProject('');
            loadTicketsOfProject('');
        });

        showProjectsOfClient();
        showTicketsOfProject(projectSelect.value);
    };

    /**
     * Edit Time: the to-do is a card that opens to pick another one. Another client or project clears the
     * to-do, and the entry is only saved once one is picked.
     */
    var initEditTimeForm = function (form) {
        var ticketSelect = form.querySelector('[name="tickets"]');
        var card = form.querySelector('.lt-time-todo details');
        var cardName = form.querySelector('.lt-time-todo-name');
        var missing = form.querySelector('.lt-time-todo-missing');
        var wasCleared = false;
        var lastTicket = ticketSelect.value;

        initProjectTicketSync(form.querySelector('[name="projects"]'), ticketSelect, form.querySelector('[name="clients"]'));

        ticketSelect.addEventListener('change', function () {
            var picked = ticketSelect.value !== '';
            cardName.textContent = picked
                ? ticketSelect.options[ticketSelect.selectedIndex].text
                : ticketSelect.getAttribute('data-placeholder');
            wasCleared = !picked;
            if (!picked) {
                card.open = true;
            } else if (ticketSelect.value !== lastTicket) {
                // Only for another to-do: a long list fires `change` again when its options arrive, and
                // someone may be typing in another field by then.
                card.open = false;
                missing.hidden = true;
                card.querySelector('summary').focus();
            }
            lastTicket = ticketSelect.value;
        });

        // Before the window's own submit handler, which sends the form.
        form.addEventListener('submit', function (event) {
            if (!wasCleared) {
                return;
            }
            event.preventDefault();
            event.stopImmediatePropagation();
            card.open = true;
            missing.hidden = false;
        }, true);
    };

    return {
        initProjectTicketSync:initProjectTicketSync,
        initEditTimeForm:initEditTimeForm,
        initTimesheetsTable:initTimesheetsTable,
        keepTicksAcrossPages:keepTicksAcrossPages,
        initEditTimeModal:initEditTimeModal,
        formatHoursMinutes:formatHoursMinutes,
        refreshHoursMinutesTitles:refreshHoursMinutesTitles,
    };
})();
