leantime.ticketsController = (function () {

    //Variables


    //Functions
    // To-dos in a part of the board: the cards on the page and the ones a column hasn't loaded yet.
    function countCards($part)
    {
        var count = $part.find('.moveable').length;
        $part.find('[data-lt-more-cards]').each(function () {
            count += parseInt(this.getAttribute('data-lt-more-cards'), 10);
        });

        return count;
    }

    function countTickets()
    {

        let ticketCounts = [];
        jQuery(".sortableTicketList").each(function (indexList) {
            jQuery(this).find(".column").each(function (indexCol) {

                if (ticketCounts[indexCol] === undefined) {
                    ticketCounts[indexCol] = 0;
                }

                var counting = countCards(jQuery(this));
                ticketCounts[indexCol] += counting;

            });

        });

        jQuery(".widgettitle .count").each(function (index) {
            jQuery(this).text(ticketCounts[index]);
        });

    }

    /**
     * Update swimlane row counts after card movement
     * Counts tickets in each swimlane row and updates the count badges
     */
    function updateSwimlaneCounts()
    {
        jQuery(".kanban-swimlane-row").each(function() {
            var $row = jQuery(this);
            var swimlaneId = $row.attr('id');

            if (!swimlaneId) return;

            // Extract the swimlane identifier from the row ID (e.g., "swimlane-row-3" -> "3")
            var swimlaneKey = swimlaneId.replace('swimlane-row-', '');

            // Find the swimlane content area and count tickets
            var $content = $row.find('.kanban-swimlane-content');
            var ticketCount = countCards($content);

            // Update all count badges in this swimlane's sidebar
            var $sidebar = $row.find('.kanban-swimlane-sidebar');
            $sidebar.find('.kanban-lane-count').text(ticketCount);

            // Update the aria-label for accessibility
            var currentLabel = $sidebar.attr('aria-label') || '';
            var taskCountLabel = leantime.i18n.__('label.task_count');
            var taskCountPattern = new RegExp(taskCountLabel.replace(/[.*+?^${}()|[\]\\]/g, '\\$&').replace('%s', '\\d+'));
            var newLabel = currentLabel.replace(taskCountPattern, taskCountLabel.replace('%s', ticketCount));
            $sidebar.attr('aria-label', newLabel);
        });

        // Also update the progress bars
        updateSwimlaneProgressBars();
    }

    function updateBoardCounts() {
        countTickets();
        updateSwimlaneCounts();
    }

    /**
     * Update swimlane progress bars after card movement
     * Recalculates status distribution and updates the micro-progress-bar segments
     */
    function updateSwimlaneProgressBars()
    {
        jQuery(".kanban-swimlane-row").each(function() {
            var $row = jQuery(this);
            var $content = $row.find('.kanban-swimlane-content');
            var $progressBar = $row.find('.micro-progress-bar .progress-segments');

            if (!$progressBar.length) return;

            // Count tickets per status in this swimlane
            var statusCounts = {};
            var totalCount = 0;

            $content.find('.contentInner').each(function() {
                var $column = jQuery(this);
                var classAttr = $column.attr('class') || '';
                var statusMatch = classAttr.match(/status_(-?\d+)/);
                if (statusMatch) {
                    var statusId = statusMatch[1];
                    var ticketCount = countCards($column);
                    if (ticketCount > 0) {
                        statusCounts[statusId] = ticketCount;
                        totalCount += ticketCount;
                    }
                }
            });

            // Get existing segments and their status IDs
            var $segments = $progressBar.find('.status-segment');

            if (totalCount === 0) {
                // No tickets - hide all segments
                $segments.css('flex', '0 1 0%').find('.segment-count').text('');
                $segments.attr('data-tippy-content', '');
                return;
            }

            // Update each segment's flex-grow proportionally
            $segments.each(function() {
                var $segment = jQuery(this);
                var classAttr = $segment.attr('class');
                if (!classAttr) return;

                var statusMatch = classAttr.match(/status-(-?\d+)/);
                if (statusMatch) {
                    var statusId = statusMatch[1];
                    var count = statusCounts[statusId] || 0;
                    var percentage = (count / totalCount) * 100;

                    // Use flex-grow proportionally so segments fill 100% without gaps
                    $segment.css('flex', percentage + ' 1 0%');

                    // Update count text
                    var $countSpan = $segment.find('.segment-count');
                    if ($countSpan.length) {
                        $countSpan.text(count > 0 ? count : '');
                    }

                    // Update tooltip - only show if count > 0
                    var currentTooltip = $segment.attr('data-tippy-content') || '';
                    var labelMatch = currentTooltip.match(/^([^:]+):/);
                    var label = labelMatch ? labelMatch[1] : leantime.i18n.__('label.status') + ' ' + statusId;
                    $segment.attr('data-tippy-content', count > 0 ? label + ': ' + count : '');
                }
            });
        });
    }

    /**
     * Move a ticket card to a different swimlane when grouped field is changed
     * @param {number} ticketId - The ticket ID
     * @param {string|number} newSwimlaneValue - The new swimlane value (priority, milestone, etc.)
     */
    var moveCardToSwimlane = function(ticketId, newSwimlaneValue) {
        // Find the card element
        var $card = jQuery("#ticket_" + ticketId);

        if (!$card.length) {
            console.warn("Card not found for ticket ID:", ticketId);
            return;
        }

        // Get current status from card's column
        var $currentColumn = $card.closest('.contentInner');
        var classAttr = $currentColumn.attr('class') || '';
        var statusMatch = classAttr.match(/status_(\d+)/);

        if (!statusMatch) {
            console.warn("Could not determine status for ticket:", ticketId);
            location.reload(); // Fallback to reload
            return;
        }

        var statusId = statusMatch[1];

        // Find target swimlane column
        // Find the lane by the value it saves, not by its id (effort lanes are keyed "000097" for M).
        var $targetColumn = jQuery(".kanbanBoard").filter(function () {
            return String(jQuery(this).attr("data-lane-value")) === String(newSwimlaneValue);
        }).find(".contentInner.status_" + statusId);

        // Exactly one lane: two lanes can carry the same value (e.g. unassigned stored as '' and 0).
        if ($targetColumn.length !== 1) {
            console.warn("Target swimlane not found or not unique:", newSwimlaneValue, statusId);
            location.reload(); // Fallback to reload
            return;
        }

        // Don't move if already in correct location
        if ($currentColumn[0] === $targetColumn[0]) {
            return;
        }

        // Add exit animation
        $card.addClass('card-moving-out');

        setTimeout(function() {
            // Move card to new swimlane
            $card.detach().appendTo($targetColumn);
            // The button for more cards stays last.
            $targetColumn.find('[data-lt-more-cards]').appendTo($targetColumn);

            // Add entrance animation
            $card.removeClass('card-moving-out').addClass('card-moving-in');

            // Update ticket counts
            countTickets();
            updateSwimlaneCounts();

            // Refresh sortable to recalculate positions
            if ($targetColumn.sortable) {
                $targetColumn.sortable('refresh');
            }

            // Remove animation class after transition
            setTimeout(function() {
                $card.removeClass('card-moving-in');
            }, 300);
        }, 200);
    };


    /**
     * The line from a board card's subtask count to the card of one of its subtasks, shown while
     * the pointer is on the count.
     *
     * LeaderLine keeps every line it drew and re-draws them all when the window is resized. It
     * stops at the first one whose card is gone, so the lines after it stay where they were.
     * That's why a line goes away together with its cards, for instance when a saved dialog
     * refreshes the board in place (core/modals.js): jQuery UI fires "remove" on an element
     * before it leaves the page.
     */
    var initSubtaskLine = function (parentTicketId, subtaskId) {
        var startElement = document.getElementById('subtaskLink_' + parentTicketId);
        var endElement = document.getElementById('ticket_' + subtaskId);

        if (!startElement || !endElement) {
            return;
        }

        var startAnchor = LeaderLine.mouseHoverAnchor({
            element: startElement,
            showEffectName: 'draw',
            style: {background: 'none', backgroundColor: 'none'},
            hoverStyle: {background: 'none', backgroundColor: 'none', cursor: 'pointer'}
        });

        var line = new LeaderLine(startAnchor, endElement, {
            startPlugColor: 'var(--accent1)',
            endPlugColor: 'var(--accent2)',
            gradient: true,
            size: 2,
            path: "grid",
            startSocket: 'bottom',
            endSocket: 'auto'
        });

        jQuery('#ticket_' + subtaskId + ', #ticket_' + parentTicketId).on('mouseup', function () {
            if (line) {
                line.position();
            }
        });

        jQuery(startElement).add(endElement).on('remove', function () {
            if (line) {
                line.remove();
                line = null;
            }
        });
    };

    var updateRemainingHours = function (element, id) {
        var value = jQuery(element).val();
        leantime.ticketsRepository.updateRemainingHours(
            id,
            value,
            function () {
                jQuery.growl({message: leantime.i18n.__("short_notifications.remaining_hours_updated"), style: "success"});
            }
        );

    };

    var updatePlannedHours = function (element, id) {
        var value = jQuery(element).val();
        leantime.ticketsRepository.updatePlannedHours(
            id,
            value,
            function () {
                jQuery.growl({message: leantime.i18n.__("short_notifications.planned_hours_updated"), style: "success"});
            }
        );

    };


    var initGanttChart = function (tasks, viewMode, readonly) {

        function htmlEntities(str)
        {
            return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        // The Gantt formats month names with Intl.DateTimeFormat, which needs the whole language
        // code: the first two letters of "kaa" (Karakalpak) are "ka" (Georgian). A code the browser
        // doesn't support (or that isn't a valid tag) falls back to English.
        function ganttLanguage()
        {
            var languageCode = leantime.i18n.__("language.code");

            try {
                return Intl.DateTimeFormat.supportedLocalesOf([languageCode]).length > 0 ? languageCode : 'en';
            } catch (error) {
                return 'en';
            }
        }

        jQuery(document).ready(
            function () {

                // The Gantt constructor fires on_view_change once while building. Persisting that
                // event would overwrite the user's saved scale with the default, so ignore any
                // view change until construction is finished; only user-driven changes save.
                var ganttInitializing = true;

                if (readonly === false) {
                    var gantt_chart = new Gantt(
                        "#gantt",
                        tasks,
                        {
                            header_height: 55,
                            column_width: 20,
                            step: 24,
                            view_modes: ['Day', 'Week', 'Month'],
                            bar_height: 40,
                            static_progress_indicator: true,
                            bar_corner_radius: 10,
                            arrow_curve: 10,
                            padding:20,
                            view_mode: viewMode,
                            date_format: leantime.i18n.__("language.momentJSDate"),
                            language: ganttLanguage(),
                            additional_rows: 5,
                            custom_popup_html: function (task) {

                                // the task object will contain the updated
                                // dates and progress value
                                var end_date = task._end;
                                var dateObject = new Date(end_date);
                                var dateTime = jQuery.datepicker.formatDate(leantime.dateHelper.getFormatFromSettings("dateformat", "jquery"),  new Date(end_date));

                                var popUpHTML = '<div class="details-container" style="min-width:600px;"> ';

                                if (task.projectName !== undefined) {
                                    popUpHTML +=  '<h3><b>' + htmlEntities(task.projectName) + '</b></h3>';
                                }
                                popUpHTML += '<small>' + htmlEntities(task.type) + ' #' + htmlEntities(task.id) + ' </small>';

                                if (task.type === 'milestone') {
                                    popUpHTML += '<h4><a href="#/tickets/editMilestone/' + htmlEntities(task.id) + '" >' + htmlEntities(task.name) + '</a></h4><br /> ' +
                                     '<p>' + leantime.i18n.__("text.expected_to_finish_by") + ' <strong>' + dateTime + '</strong><br /> ' +
                                     '' + Math.round(task.progress) + '%</p> ' +
                                     '<a href="#/tickets/editMilestone/' + htmlEntities(task.id) + '" ><span class="fa fa-map"></span> ' + leantime.i18n.__("links.edit_milestone") + '</a> | ' +
                                     '<a href="' + leantime.appUrl + '/tickets/showKanban?milestone=' + htmlEntities(task.id) + '"><span class="fa-pushpin"></span> ' + leantime.i18n.__("links.view_todos") + '</a> ';
                                } else {
                                    popUpHTML += '<h4><a href="#/tickets/showTicket/' + htmlEntities(task.id) + '">' + htmlEntities(task.name) + '</a></h4><br /> ' +
                                     '<a href="#/tickets/showTicket/' + htmlEntities(task.id) + '"><span class="fa fa-thumb-tack"></span> ' + leantime.i18n.__("links.edit_todo") + '</a> ';
                                }

                                 popUpHTML += '</div>';

                                return popUpHTML;
                            },
                            on_click: function (task) {

                            },
                            on_date_change: function (task, start, end) {

                                leantime.ticketsRepository.updateMilestoneDates(task.id, start, end, task._index+1);

                            },
                            on_sort_change: function (tasks) {

                                var sortPayload = {};

                                for (var i = 0; i < tasks.length; i++) {
                                        //start sorting counter at 1 instead of 0 since 0 will cause date comparison
                                        sortPayload[tasks[i].id] = tasks[i]._index+1;
                                }

                                leantime.rpc('Tickets.Tickets.sortTickets', { params: sortPayload })
                                    .catch(function (error) {
                                        jQuery.growl({ message: (error && error.message) ? error.message : leantime.i18n.__("short_notifications.not_saved"), style: "error" });
                                        console.error('Could not sort tickets', error);
                                    });
                            },
                            on_progress_change: function (task, progress) {

                                //_initModals();
                            },
                            on_view_change: function (mode) {

                                if (ganttInitializing) { return; }
                                leantime.usersRepository.updateUserViewSettings("roadmap", mode);

                            },
                            on_popup_show: function (task) {

                            }
                        }
                    );
                } else {
                    var gantt_chart = new Gantt(
                        "#gantt",
                        tasks,
                        {
                            readonlyGantt: true,
                            resizing: false,
                            progress: false,
                            is_draggable: false,
                            view_modes: ['Day', 'Week', 'Month'],
                            view_mode: viewMode,
                            custom_popup_html: function (task) {


                                var end_date = task._end;
                                var dateObject = new Date(end_date);
                                var dateTime = jQuery.datepicker.formatDate(leantime.dateHelper.getFormatFromSettings("dateformat", "jquery"),  new Date(end_date));

                                var popUpHTML = '<div class="details-container" style="min-width:600px;"> ';

                                if (task.projectName !== undefined) {
                                    popUpHTML +=  '<h3><b>' + htmlEntities(task.projectName) + '</b></h3>';
                                }
                                popUpHTML += '<small>' + htmlEntities(task.type) + ' #' + htmlEntities(task.id) + ' </small>';

                                if (task.type === 'milestone') {
                                    popUpHTML += '<h4>' + htmlEntities(task.name) + '</h4><br /> ' +
                                        '<p>' + leantime.i18n.__("text.expected_to_finish_by") + ' <strong>' + dateTime + '</strong><br /> ' +
                                        '' + Math.round(task.progress) + '%</p> ' +
                                        '<a href="' + leantime.appUrl + '/tickets/showKanban?milestone=' + htmlEntities(task.id) + '"><span class="fa-pushpin"></span> ' + leantime.i18n.__("links.view_todos") + '</a> ';
                                } else {
                                    popUpHTML += '<h4><a href="#/tickets/showTicket/' + htmlEntities(task.id) + '">' + htmlEntities(task.name) + '</a></h4><br /> ' +
                                        '<a href="#/tickets/showTicket/' + htmlEntities(task.id) + '"><span class="fa fa-thumb-tack"></span> ' + leantime.i18n.__("links.edit_todo") + '</a> ';
                                }

                                popUpHTML += '</div>';

                                return popUpHTML;

                            },
                            on_click: function (task) {

                            },
                            on_date_change: function (task, start, end) {


                            },
                            on_progress_change: function (task, progress) {


                            },
                            on_view_change: function (mode) {

                                if (ganttInitializing) { return; }
                                leantime.usersRepository.updateUserViewSettings("roadmap", mode);

                            }
                        }
                    );
                }

                jQuery("#ganttTimeControl").on(
                    "click",
                    "a",
                    function () {

                        var $btn = jQuery(this);
                        var mode = $btn.attr("data-value");
                        gantt_chart.change_view_mode(mode);
                        $btn.parent().parent().find('a').removeClass('active');
                        $btn.addClass('active');
                        var label = $btn.text();
                        jQuery(".viewText").text(label);
                    }
                );

                // Constructor already built the chart at the saved viewMode; construction is done,
                // so from here on real user-driven view changes are allowed to persist.
                ganttInitializing = false;

            }
        );

    };

    var initSprintDates = function () {

        jQuery.datepicker.setDefaults(
            { beforeShow: function (i) {
                if (jQuery(i).attr('readonly')) {
                    return false; } } }
        );

        var dateFormat = leantime.dateHelper.getFormatFromSettings("dateformat", "jquery"),

            from = jQuery("#sprintStart")
                .datepicker(
                    {
                        numberOfMonths: 1,
                        dateFormat: leantime.dateHelper.getFormatFromSettings("dateformat", "jquery"),
                        dayNames: leantime.i18n.__("language.dayNames").split(","),
                        dayNamesMin:  leantime.i18n.__("language.dayNamesMin").split(","),
                        dayNamesShort: leantime.i18n.__("language.dayNamesShort").split(","),
                        monthNames: leantime.i18n.__("language.monthNames").split(","),
                        currentText: leantime.i18n.__("language.currentText"),
                        closeText: leantime.i18n.__("language.closeText"),
                        buttonText: leantime.i18n.__("language.buttonText"),
                        isRTL: leantime.i18n.__("language.isRTL") === "true" ? 1 : 0,
                        nextText: leantime.i18n.__("language.nextText"),
                        prevText: leantime.i18n.__("language.prevText"),
                        weekHeader: leantime.i18n.__("language.weekHeader"),
                        firstDay: leantime.i18n.__("language.firstDayOfWeek"),
                    }
                )
                .on(
                    "change",
                    function () {
                        to.datepicker("option", "minDate", getDate(this));

                        // Empty or not a date: the last day stays as it is.
                        var newEndDate = getDate(this);
                        if (newEndDate) {
                            to.datepicker('setDate', newEndDate.addDays(13));
                        }
                    }
                ),

            to = jQuery("#sprintEnd").datepicker(
                {
                    defaultDate: "+1w",
                    numberOfMonths: 1,
                    dateFormat: leantime.dateHelper.getFormatFromSettings("dateformat", "jquery"),
                    dayNames: leantime.i18n.__("language.dayNames").split(","),
                    dayNamesMin:  leantime.i18n.__("language.dayNamesMin").split(","),
                    dayNamesShort: leantime.i18n.__("language.dayNamesShort").split(","),
                    monthNames: leantime.i18n.__("language.monthNames").split(","),
                    currentText: leantime.i18n.__("language.currentText"),
                    closeText: leantime.i18n.__("language.closeText"),
                    buttonText: leantime.i18n.__("language.buttonText"),
                    isRTL: leantime.i18n.__("language.isRTL") === "true" ? 1 : 0,
                    nextText: leantime.i18n.__("language.nextText"),
                    prevText: leantime.i18n.__("language.prevText"),
                    weekHeader: leantime.i18n.__("language.weekHeader"),
                    firstDay: leantime.i18n.__("language.firstDayOfWeek"),
                }
            )
            .on(
                "change",
                function () {
                    from.datepicker("option", "maxDate", getDate(this));
                }
            );

        function getDate( element )
        {
            var date;
            try {
                date = jQuery.datepicker.parseDate(dateFormat, element.value);
            } catch ( error ) {
                date = null;
                console.log(error);
            }

            return date;
        }
    };

    var _initMilestoneDates = function () {
        var dateFormat = leantime.dateHelper.getFormatFromSettings("dateformat", "jquery"),
            from = jQuery("#milestoneEditFrom")
                .datepicker(
                    {
                        numberOfMonths: 1,
                        dateFormat: leantime.dateHelper.getFormatFromSettings("dateformat", "jquery"),
                        dayNames: leantime.i18n.__("language.dayNames").split(","),
                        dayNamesMin:  leantime.i18n.__("language.dayNamesMin").split(","),
                        dayNamesShort: leantime.i18n.__("language.dayNamesShort").split(","),
                        monthNames: leantime.i18n.__("language.monthNames").split(","),
                        currentText: leantime.i18n.__("language.currentText"),
                        closeText: leantime.i18n.__("language.closeText"),
                        buttonText: leantime.i18n.__("language.buttonText"),
                        isRTL: leantime.i18n.__("language.isRTL") === "true" ? 1 : 0,
                        nextText: leantime.i18n.__("language.nextText"),
                        prevText: leantime.i18n.__("language.prevText"),
                        weekHeader: leantime.i18n.__("language.weekHeader"),
                        firstDay: leantime.i18n.__("language.firstDayOfWeek"),
                    }
                )
                .on(
                    "change",
                    function () {
                        to.datepicker("option", "minDate", getDate(this));
                    }
                ),
            to = jQuery("#milestoneEditTo").datepicker(
                {
                    defaultDate: "+1w",
                    numberOfMonths: 1,
                    dateFormat: leantime.dateHelper.getFormatFromSettings("dateformat", "jquery"),
                    dayNames: leantime.i18n.__("language.dayNames").split(","),
                    dayNamesMin:  leantime.i18n.__("language.dayNamesMin").split(","),
                    dayNamesShort: leantime.i18n.__("language.dayNamesShort").split(","),
                    monthNames: leantime.i18n.__("language.monthNames").split(","),
                    currentText: leantime.i18n.__("language.currentText"),
                    closeText: leantime.i18n.__("language.closeText"),
                    buttonText: leantime.i18n.__("language.buttonText"),
                    isRTL: leantime.i18n.__("language.isRTL") === "true" ? 1 : 0,
                    nextText: leantime.i18n.__("language.nextText"),
                    prevText: leantime.i18n.__("language.prevText"),
                    weekHeader: leantime.i18n.__("language.weekHeader"),
                    firstDay: leantime.i18n.__("language.firstDayOfWeek"),
                }
            )
                .on(
                    "change",
                    function () {
                        from.datepicker("option", "maxDate", getDate(this));
                    }
                );

        function getDate( element )
        {
            var date;
            try {
                date = jQuery.datepicker.parseDate(dateFormat, element.value);
            } catch ( error ) {
                date = null;
                console.log(error);
            }

            return date;
        }
    };

    var initMilestoneDatesAsyncUpdate = function () {

        var dateFormat = leantime.dateHelper.getFormatFromSettings("dateformat", "jquery"),
            from = jQuery(".milestoneEditFromAsync")
                .datepicker(
                    {
                        numberOfMonths: 1,
                        dateFormat: leantime.dateHelper.getFormatFromSettings("dateformat", "jquery"),
                        dayNames: leantime.i18n.__("language.dayNames").split(","),
                        dayNamesMin:  leantime.i18n.__("language.dayNamesMin").split(","),
                        dayNamesShort: leantime.i18n.__("language.dayNamesShort").split(","),
                        monthNames: leantime.i18n.__("language.monthNames").split(","),
                        currentText: leantime.i18n.__("language.currentText"),
                        closeText: leantime.i18n.__("language.closeText"),
                        buttonText: leantime.i18n.__("language.buttonText"),
                        isRTL: leantime.i18n.__("language.isRTL") === "true" ? 1 : 0,
                        nextText: leantime.i18n.__("language.nextText"),
                        prevText: leantime.i18n.__("language.prevText"),
                        weekHeader: leantime.i18n.__("language.weekHeader"),
                        firstDay: leantime.i18n.__("language.firstDayOfWeek"),
                    }
                )
                .on(
                    "change",
                    function () {

                        var date = jQuery(this).val();
                        var id = jQuery(this).attr("data-id");

                        var toDatePicker = jQuery(".toDateTicket-" + id);
                        toDatePicker.datepicker("option", "minDate", getDate(this));

                        var dateTo = jQuery(".toDateTicket-" + id).val();

                        leantime.ticketsRepository.updateEditFromDates(id, date, function() {
                            jQuery.growl({message: leantime.i18n.__("short_notifications.date_updated"), style: "success"});
                        });





                    }
                ),
            to = jQuery(".milestoneEditToAsync").datepicker(
                {
                    defaultDate: "+1w",
                    numberOfMonths: 1,
                    dateFormat: leantime.dateHelper.getFormatFromSettings("dateformat", "jquery"),
                    dayNames: leantime.i18n.__("language.dayNames").split(","),
                    dayNamesMin:  leantime.i18n.__("language.dayNamesMin").split(","),
                    dayNamesShort: leantime.i18n.__("language.dayNamesShort").split(","),
                    monthNames: leantime.i18n.__("language.monthNames").split(","),
                    currentText: leantime.i18n.__("language.currentText"),
                    closeText: leantime.i18n.__("language.closeText"),
                    buttonText: leantime.i18n.__("language.buttonText"),
                    isRTL: leantime.i18n.__("language.isRTL") === "true" ? 1 : 0,
                    nextText: leantime.i18n.__("language.nextText"),
                    prevText: leantime.i18n.__("language.prevText"),
                    weekHeader: leantime.i18n.__("language.weekHeader"),
                    firstDay: leantime.i18n.__("language.firstDayOfWeek"),
                }
            )
                .on(
                    "change",
                    function () {

                        var id = jQuery(this).attr("data-id");
                        var fromDateTicket = jQuery(".fromDateTicket-" + id);
                        fromDateTicket.datepicker("option", "maxDate", getDate(this));

                        var date = jQuery(this).val();

                        var dateFrom = jQuery(".fromDateTicket-" + id).val();

                        leantime.ticketsRepository.updateEditToDates(id, date, function() {
                            jQuery.growl({message: leantime.i18n.__("short_notifications.date_updated"), style: "success"});
                        });

                    }
                );

        function getDate( element )
        {
            var date;
            try {
                date = jQuery.datepicker.parseDate(dateFormat, element.value);
            } catch ( error ) {
                date = null;
                console.log(error);
            }

            return date;
        }
    };

    var initToolTips = function () {
        jQuery('[data-toggle="tooltip"]').tooltip();
    };

    // Legacy chip binder, kept only for plugin pages (Llamadorian) that still render the old chip
    // markup. Core chips are <x-global::forms.chip> and are handled by core/chips.js.
    var initEffortDropdown = function () {

        var storyPointLabels = {
            '0.5': '< 2min',
            '1': 'XS',
            '2': 'S',
            '3': "M",
            '5': "L",
            '8' : "XL",
            '13': "XXL"
        };

        jQuery(".effortDropdown .dropdown-menu a").unbind().on("click", function () {
            if (jQuery(this).closest("[data-lt-chip]").length) {
                return;
            }

            var dataValue = jQuery(this).attr("data-value").split("_");

            if (dataValue.length === 2) {
                var ticketId = dataValue[0];
                var effortId = dataValue[1];

                leantime.rpc('Tickets.Tickets.patchTicket', { id: ticketId, values: { storypoints: effortId } })
                    .then(
                    function () {
                        jQuery("#effortDropdownMenuLink" + ticketId + " span.text").text(storyPointLabels[effortId]);
                        jQuery.growl({message: leantime.i18n.__("short_notifications.effort_updated"), style: "success"});

                        // Move card to correct swimlane if grouped by effort
                        if (leantime.kanbanGroupBy === 'storypoints') {
                            moveCardToSwimlane(ticketId, effortId);
                        }

                    }
                ).catch(function (error) {
                        jQuery.growl({ message: (error && error.message) ? error.message : leantime.i18n.__("short_notifications.not_saved"), style: "error" });
                        console.error('Could not update ticket ' + ticketId, error);
                });
            } else {
                console.log("Ticket Controller: Effort data value not set correctly");
            }
        });

    };

    // Legacy chip binder, kept only for plugin pages (Llamadorian) that still render the old chip
    // markup. Core chips are <x-global::forms.chip> and are handled by core/chips.js.
    var initMilestoneDropdown = function () {

        jQuery(".milestoneDropdown .dropdown-menu a").unbind().on("click", function () {
            if (jQuery(this).closest("[data-lt-chip]").length) {
                return;
            }

                var dataValue = jQuery(this).attr("data-value").split("_");
                var dataLabel = jQuery(this).attr('data-label');

            if (dataValue.length === 3) {
                var ticketId = dataValue[0];
                var milestoneId = dataValue[1];
                var color = dataValue[2];

                jQuery("#milestoneDropdownMenuLink" + ticketId + " span.text").append(" ...");

                leantime.rpc('Tickets.Tickets.patchTicket', { id: ticketId, values: { milestoneid: milestoneId } })
                    .then(
                    function () {
                        jQuery("#milestoneDropdownMenuLink" + ticketId + " span.text").text(dataLabel);
                        jQuery("#milestoneDropdownMenuLink" + ticketId).css("backgroundColor", color);
                        jQuery.growl({message: leantime.i18n.__("short_notifications.milestone_updated"), style: "success"});

                        // Move card to correct swimlane if grouped by milestone
                        if (leantime.kanbanGroupBy === 'milestoneid') {
                            moveCardToSwimlane(ticketId, milestoneId);
                        }
                    }
                ).catch(function (error) {
                        jQuery.growl({ message: (error && error.message) ? error.message : leantime.i18n.__("short_notifications.not_saved"), style: "error" });
                        console.error('Could not update ticket ' + ticketId, error);
                });
            }
        });
    };

    /**
     * A status change to a done status stops the user's timer on that To-Do server-side (#415).
     * When the header stopwatch shows the timer running on this ticket, ask every timer control
     * to refresh so the header and the other cards' Start buttons reflect it. This runs after
     * any status change, so it sends the refresh command, not a timer.stopped that may not have happened.
     */
    var refreshTimerIfRunningOn = function (ticketId) {
        var stopTimerLink = document.querySelector('#timerHeadMenu .punchOut');
        if (!stopTimerLink) {
            return;
        }

        var runningTimer = {};
        try {
            runningTimer = JSON.parse(stopTimerLink.getAttribute('hx-vals') || '{}');
        } catch (e) {
            return;
        }

        if (String(runningTimer.ticketId) === String(ticketId)) {
            htmx.trigger(document.body, 'lt:ui:timer.refresh');
        }
    };

    // Legacy chip binder, kept only for plugin pages (Llamadorian) that still render the old chip
    // markup. Core chips are <x-global::forms.chip> and are handled by core/chips.js.
    var initStatusDropdown = function () {

        jQuery(".statusDropdown .dropdown-menu a").unbind().on("click", function () {
            if (jQuery(this).closest("[data-lt-chip]").length) {
                return;
            }

                var dataValue = jQuery(this).attr("data-value").split("_");
                var dataLabel = jQuery(this).attr('data-label');

            if (dataValue.length == 3) {
                var ticketId = dataValue[0];
                var statusId = dataValue[1];
                var className = dataValue[2];

                leantime.rpc('Tickets.Tickets.patchTicket', { id: ticketId, values: { status: statusId } })
                    .then(
                    function () {
                        jQuery("#statusDropdownMenuLink" + ticketId + " span.text").text(dataLabel);
                        jQuery("#statusDropdownMenuLink" + ticketId).removeClass().addClass(className + " dropdown-toggle f-left status ");
                        jQuery.growl({message: leantime.i18n.__("short_notifications.status_updated"), style: "success"});
                        refreshTimerIfRunningOn(ticketId);

                    }
                ).catch(function (error) {
                        jQuery.growl({ message: (error && error.message) ? error.message : leantime.i18n.__("short_notifications.not_saved"), style: "error" });
                        console.error('Could not update ticket ' + ticketId, error);
                });
            }
        });

    };

    var initAsyncInputChange = function () {

        jQuery(".asyncInputUpdate").on("change", function () {
            var dataLabel = jQuery(this).attr('data-label').split("-");

            if (dataLabel.length == 2) {
                var fieldName = dataLabel[0];
                var entityId = dataLabel[1];
                var value = jQuery(this).val();

                leantime.rpc('Tickets.Tickets.patchTicket', { id: entityId, values: { [fieldName]: value } })
                    .then(
                    function () {
                        jQuery.growl({message: leantime.i18n.__("notifications.subtask_saved"), style: "success"});
                    }
                ).catch(function (error) {
                        jQuery.growl({ message: (error && error.message) ? error.message : leantime.i18n.__("short_notifications.not_saved"), style: "error" });
                        console.error('Could not update ticket ' + entityId, error);
                });
            }

        });
    };

    var initSimpleColorPicker = function () {

            var colors = ['#821219',
                '#BB1B25',
                '#75BB1B',
                '#4B7811',
                '#fdab3d',
                '#1bbbb1',
                '#006d9f',
                '#124F7D',
                '#082236',
                '#5F0F40',
                '#bb1b75',
                '#F26CA7',
                '#BB611B',
                '#aaaaaa',
                '#4c4c4c',
            ];
            jQuery('input.simpleColorPicker').simpleColorPicker(
                { colors: colors,
                    onChangeColor: function (color) {
                        jQuery(this).css('background', color);
                        jQuery(this).css('color', "#fff");
                    }
                }
            );

            var currentColor = jQuery('input.simpleColorPicker').val();

        if (currentColor != '') {
            jQuery('input.simpleColorPicker').css('background', currentColor);
        }


    };

    var initDueDateTimePickers = function () {
        // Reset due date by clicking a button on the task in the dashboard
        // (off first: this runs again whenever to-dos are added to the page)
        jQuery(".date-picker-form-control .reset-button").off('click.resetDueDate').on('click.resetDueDate', function () {
            // Ticket id for api patch call
            const id = jQuery(this).attr("data-id");

            // Update date input to have "text-anytime" instead of old date
            jQuery("#due-date-picker-"+id).val(leantime.i18n.__("text.anytime"));

            // A button that saves itself (hx-post, the My To-Dos widget) already sends its own
            // request; saving here as well would clear the date twice.
            if (this.hasAttribute('hx-post')) {
                return;
            }

            // Set date to null to reset
            leantime.ticketsRepository.updateDueDates(id, null, function () {
                // Notify user that due date is updated
                jQuery.growl({message: leantime.i18n.__("short_notifications.duedate_updated"), style: "success"});
            });
        });

        leantime.dateController.initDatePicker(".quickDueDates, .duedates", function(date, instance) {
            // A field that saves itself (hx-post, the My To-Dos widget) gets a real change event,
            // so a picked date is saved by the same request as a typed one and the widget moves
            // the to-do to its new group. jQuery UI fires no change event when onSelect is set.
            if (this.hasAttribute('hx-post')) {
                this.dispatchEvent(new Event('change', { bubbles: true }));
                return;
            }

            //TODO: Update to use htmx, this is awful
            var day = instance.currentDay;
            var month = instance.currentMonth;
            var year = instance.currentYear;

            var dateObject = new Date(year, month, day);
            var parsed = jQuery.datepicker.formatDate(leantime.dateHelper.getFormatFromSettings("dateformat", "jquery"), dateObject);

            var id = jQuery(this).attr("data-id");
            var input = this;

            leantime.ticketsRepository.updateDueDates(id, parsed, function () {
                syncDueDateCell(input, dateObject, parsed);
                jQuery.growl({message: leantime.i18n.__("short_notifications.duedate_updated"), style: "success"});
            });

        });

    };

    // The stored form of a due date picked for a day: the end of that day in the person's
    // timezone, in UTC (what the server saves), so a cell sorts among the rows rendered with
    // the stored value.
    var dueDateSortKey = function (dateObject) {
        var zone = leantime.i18n.__("usersettings.timezone");
        if (typeof luxon !== 'undefined' && zone) {
            var endOfDay = luxon.DateTime.fromObject({
                year: dateObject.getFullYear(),
                month: dateObject.getMonth() + 1,
                day: dateObject.getDate(),
                hour: 23,
                minute: 59,
                second: 59
            }, { zone: zone });

            if (endOfDay.isValid) {
                return endOfDay.toUTC().toFormat('yyyy-LL-dd HH:mm:ss');
            }
        }

        var pad = function (number) { return (number < 10 ? '0' : '') + number; };

        return dateObject.getFullYear() + '-' + pad(dateObject.getMonth() + 1) + '-' + pad(dateObject.getDate()) + ' 23:59:59';
    };

    // The To-Do table sorts and exports a due date from its cell (data-order: the stored
    // value, data-export: the date as shown), not from the field. Keep both in step after a
    // date is picked, and let the table read the cell again.
    var syncDueDateCell = function (input, dateObject, shownDate) {
        var cell = input && input.closest ? input.closest('td') : null;
        if (!cell || !cell.hasAttribute('data-order')) {
            return;
        }

        cell.setAttribute('data-order', dueDateSortKey(dateObject));
        cell.setAttribute('data-export', shownDate);

        var table = jQuery(cell).closest('table');
        if (jQuery.fn.dataTable && jQuery.fn.dataTable.isDataTable(table)) {
            table.DataTable().cell(cell).invalidate('dom').draw(false);
        }
    };

    var initTimeSheetChart = function (labels, d2, d3, canvasId) {

        // The dialog can be closed again (Escape) before its scripts run: then there is no chart to draw.
        var canvas = document.getElementById(canvasId);
        if (!canvas) {
            return;
        }

        var ctx = canvas.getContext('2d');
        var stackedLine = new Chart(ctx, {
            type: 'line',
            data: {
                labels: labels,
                datasets:[{
                    label: leantime.i18n.__("label.booked_hours"),
                    backgroundColor: 'rgba(201,48,44, 0.5)',
                    borderColor: 'rgb(201,48,44)',
                    data:d2
                },
                    {
                        label:leantime.i18n.__("label.planned_hours"),
                        backgroundColor: 'rgba(54, 162, 235, 0.5)',
                        borderColor:'rgb(54, 162, 235)',
                        data:d3
                }]
            },
            options: {
                scales: {
                    x: {
                        display: true,
                        title: {
                            display: true,
                            text: leantime.i18n.__("label.booked_hours"),
                        },
                        type: 'time',
                        time: {
                            unit: 'day'
                        }
                    },
                    y: {
                        display: true,
                        title: {
                            display: true,
                            text: leantime.i18n.__("label.planned_hours")
                        },
                        ticks: {
                            beginAtZero: true
                        }
                    }
                }
            }
        });
    };

    var colorTicketBoxes = function (currentBox) {

        var color = "#fff";
        jQuery(".ticketBox").each(function (index) {

            var value = jQuery(this).find(".statusDropdown > a").attr("class");

            if (value != undefined) {
                if (value.indexOf("important") > -1) {
                    color = "#b94a48";
                } else if (value.indexOf("info") > -1) {
                        color = "#2d6987";
                } else if (value.indexOf("warning") > -1) {
                    color = "#f89406";
                } else if (value.indexOf("success") > -1) {
                    color = "#468847";
                } else if (value.indexOf("default") > -1) {
                    color = "#999999";
                } else {
                    color = "#999999";
                }

                jQuery(this).css("borderLeft", "5px solid " + color);

                if (currentBox != null) {
                    if (jQuery(this).attr("data-val") == currentBox) {
                        jQuery("#ticket_" + currentBox + " .ticketBox").animate({backgroundColor: color}, 'fast').animate({backgroundColor: "#fff"}, 'slow');
                    }
                }
            }

        });

    };

    var initTicketSearchSubmit = function (url) {

        jQuery("#ticketSearch").on('submit', function (e) {
            e.preventDefault();

            var project = jQuery("#projectIdInput").val();
            var users = jQuery("#userSelect").val();
            var milestones = jQuery("#milestoneSelect").val();
            var term = jQuery("#termInput").val();
            var sprints = jQuery("#sprintSelect").val();
            var types = jQuery("#typeSelect").val();
            var priority = jQuery("#prioritySelect").val();
            var status = jQuery("#statusSelect").val();
            var projects = jQuery("#projectsSelect").val();
            var sort = jQuery("#sortBySelect").val();
            var groupBy = jQuery("input[name='groupBy']:checked").val();
            var showTasks = jQuery("input[name='showTasks']:checked").val();

            // Encode each value: these come from the DOM (filter inputs) and are concatenated
            // into a URL, so encodeURIComponent keeps special characters (&, #, spaces, commas)
            // from breaking the query and closes the DOM-text-to-navigation sink.
            var query = "?search=true";
            if (project != "" && project != undefined) {
                query = query + "&projectId=" + encodeURIComponent(project)}
            if (users != "" && users != undefined) {
                query = query + "&users=" + encodeURIComponent(users)}
            if (milestones != ""  && milestones != undefined) {
                query = query + "&milestone=" + encodeURIComponent(milestones)}
            if (term != ""  && term != undefined) {
                query = query + "&term=" + encodeURIComponent(term);}
            if (sprints != ""  && sprints != undefined) {
                query = query + "&sprint=" + encodeURIComponent(sprints);}
            if (types != "" && types != undefined) {
                query = query + "&type=" + encodeURIComponent(types);}
            if (priority != "" && priority != undefined) {
                query = query + "&priority=" + encodeURIComponent(priority);}
            if (status != "" && status != undefined) {
                query = query + "&status=" + encodeURIComponent(status);}
            if (projects != "" && projects != undefined) {
                query = query + "&projects=" + encodeURIComponent(projects);}
            if (sort != "" && sort != undefined) {
                query = query + "&sort=" + encodeURIComponent(sort);}
            if (groupBy != "" && groupBy != undefined) {
                query = query + "&groupBy=" + encodeURIComponent(groupBy);}
            if (showTasks != "" && showTasks != undefined) {
                query = query + "&showTasks=" + encodeURIComponent(showTasks);}

            var rediredirectUrl = url + query;

            window.location.href = rediredirectUrl;

        });
    };

    var initTicketSearchUrlBuilder = function (url) {

            var project = jQuery("#projectIdInput").val();
            var users = jQuery("#userSelect").val();
            var milestones = jQuery("#milestoneSelect").val();
            var term = jQuery("#termInput").val();
            var sprints = jQuery("#sprintSelect").val();
            var types = jQuery("#typeSelect").val();
            var priority = jQuery("#prioritySelect").val();
            var status = jQuery("#statusSelect").val();
            var projects = jQuery("#projectsSelect").val();
            var sort = jQuery("#sortBySelect").val();
            var groupBy = jQuery("input[name='groupBy']:checked").val();

            // Encode each value (DOM-sourced filter inputs concatenated into a URL) — see the
            // matching note in initTicketSearchSubmit.
            var query = "?search=true";
        if (project != "" && project != undefined) {
            query = query + "&projectId=" + encodeURIComponent(project)}
        if (users != "" && users != undefined) {
            query = query + "&users=" + encodeURIComponent(users)}
        if (milestones != ""  && milestones != undefined) {
            query = query + "&milestone=" + encodeURIComponent(milestones)}
        if (term != ""  && term != undefined) {
            query = query + "&term=" + encodeURIComponent(term);}
        if (sprints != ""  && sprints != undefined) {
            query = query + "&sprint=" + encodeURIComponent(sprints);}
        if (types != "" && types != undefined) {
            query = query + "&type=" + encodeURIComponent(types);}
        if (priority != "" && priority != undefined) {
            query = query + "&priority=" + encodeURIComponent(priority);}
        if (status != "" && status != undefined) {
            query = query + "&status=" + encodeURIComponent(status);}
        if (projects != "" && projects != undefined) {
            query = query + "&projects=" + encodeURIComponent(projects);}
        if (sort != "" && sort != undefined) {
            query = query + "&sort=" + encodeURIComponent(sort);}
        if (groupBy != "" && groupBy != undefined) {
            query = query + "&groupBy=" + encodeURIComponent(groupBy);}

            var rediredirectUrl = url + query;

            window.location.href = rediredirectUrl;

    };

    var setUpKanbanColumns = function () {

        jQuery(document).ready(function () {

            countTickets();
            updateSwimlaneCounts();

            jQuery(".filterBar .row-fluid").css("opacity", "1");

            jQuery(".sortableTicketList").each(function(){

                let kanbanLaneId = jQuery(this).attr("id");

                // Skip collapsed swimlanes - let CSS handle their height
                var swimlaneRow = jQuery(this).closest('.kanban-swimlane-row');
                if (swimlaneRow.length && swimlaneRow.attr('data-expanded') === 'false') {
                    return;
                }

                let height = 250;

                jQuery(this).find(".column .contentInner").each(function () {
                    if (jQuery(this).height() > height) {
                        height = jQuery(this).height();
                    }
                });

                jQuery("#"+kanbanLaneId+" .column .contentInner").css("height", height);

            });

        });

    }

    /**
     * @param {string[]} ticketStatusListParameter status keys of the board columns
     * @param {Object} [options]
     * @param {boolean} [options.manualSort=true] false when the board is sorted by a field (#1536):
     *        dragging then only changes status, never the stored manual order.
     */
    var initTicketKanban = function (ticketStatusListParameter, options) {

        var ticketStatusList = ticketStatusListParameter;
        var manualSort = !options || options.manualSort !== false;

        // On the board, so cards that load later have it too.
        jQuery(".sortableTicketList.kanbanBoard").on('mouseenter', '.ticketBox', function () {
            jQuery(this).css("background", "var(--kanban-card-hover)");
        }).on('mouseleave', '.ticketBox', function () {
            jQuery(this).css("background", "var(--kanban-card-bg)");
        });

        var position_updated = false;

        jQuery(".sortableTicketList").each(function () {

            var currentElement = this;

            jQuery(currentElement).find(".contentInner").sortable({
                connectWith: ".contentInner",
                items: "> .moveable",
                tolerance: 'intersect',
                placeholder: "ui-state-highlight",
                forcePlaceholderSize: true,
                cancel: ".portlet-toggle,:input,a,input",
                distance: 10,

                start: function (event, ui) {
                    ui.item.addClass('tilt');
                    tilt_direction(ui.item);

                    // Store original swimlane for cross-swimlane detection
                    var $originalSwimlane = ui.item.closest('.sortableTicketList.kanbanBoard');
                    ui.item.data('originalSwimlaneId', $originalSwimlane.attr('id'));
                    ui.item.data('originalColumn', ui.item.parent()[0]);
                },
                stop: function (event, ui) {
                    ui.item.removeClass("tilt");
                    jQuery("html").unbind('mousemove', ui.item.data("move_handler"));
                    ui.item.removeData("move_handler");

                    // Sorted by a field: the order inside a column follows that field, so a drop
                    // back into the same column is undone instead of saved (#1536).
                    var droppedInSameColumn = ui.item.parent()[0] === ui.item.data('originalColumn');
                    ui.item.removeData('originalColumn');
                    if (!manualSort && droppedInSameColumn) {
                        jQuery(this).sortable('cancel');
                        ui.item.removeData('originalSwimlaneId');
                        return;
                    }

                    countTickets();
                    updateSwimlaneCounts();

                    // Update empty state for all columns after drag-and-drop
                    jQuery(".sortableTicketList").find(".contentInner").each(function() {
                        var $container = jQuery(this);
                        var hasTickets = countCards($container) > 0;

                        if (hasTickets) {
                            // Column has tickets - remove empty state
                            $container.removeClass("empty-column");
                            $container.attr("data-empty-text", "");
                            var currentLabel = $container.attr("aria-label") || "";
                            $container.attr("aria-label", leantime.i18n.__("label.column_items").replace("%s", currentLabel.replace(leantime.i18n.__("label.empty_column"), "")));
                        } else {
                            // Column is empty - add empty state
                            $container.addClass("empty-column");
                            $container.attr("data-empty-text", "Empty");
                            $container.attr("aria-label", leantime.i18n.__("label.empty_column"));
                        }
                    });

                    // Every write triggered by this drop; a field-sorted board reloads once all settled.
                    var pendingWrites = [];

                    // Detect cross-swimlane movement and update groupBy field
                    var $newSwimlane = ui.item.closest('.sortableTicketList.kanbanBoard');
                    var newSwimlaneId = $newSwimlane.attr('id');
                    var originalSwimlaneId = ui.item.data('originalSwimlaneId');

                    if (originalSwimlaneId && newSwimlaneId && originalSwimlaneId !== newSwimlaneId) {
                        // Card moved to different swimlane - update the groupBy field
                        var ticketId = ui.item[0].id.replace('ticket_', '');
                        var newLaneId = newSwimlaneId.replace('kanboard-', '');
                        // The lane says what a card dropped into it saves; its id is only its key
                        // (for effort and priority also its sort order, e.g. "000097" for M).
                        var newGroupValue = $newSwimlane.attr('data-lane-value');
                        if (newGroupValue === undefined) {
                            newGroupValue = newLaneId;
                        }

                        // Map groupBy values to API field names
                        var groupByFieldMap = {
                            'milestoneid': 'milestoneid',
                            'editorId': 'editorId',
                            'priority': 'priority',
                            'storypoints': 'storypoints',
                            'sprint': 'sprint',
                            'dueDate': 'dateToFinish'
                        };

                        var groupBy = leantime.kanbanGroupBy;
                        var fieldName = groupByFieldMap[groupBy];

                        // Special handling for dueDate - calculate actual date from bucket ID
                        if (groupBy === 'dueDate') {
                            var today = new Date();
                            today.setHours(12, 0, 0, 0); // Set to noon to avoid timezone issues

                            // Bucket IDs: 0=overdue, 1=due-this-week, 2=due-next-week, 3=due-later, 4=no-due-date
                            switch (newLaneId) {
                                case '0': // Overdue - set to yesterday
                                    var yesterday = new Date(today);
                                    yesterday.setDate(yesterday.getDate() - 1);
                                    newGroupValue = yesterday.toISOString().split('T')[0];
                                    break;
                                case '1': // Due This Week - set to end of this week (Saturday)
                                    var endOfWeek = new Date(today);
                                    var daysUntilSaturday = 6 - endOfWeek.getDay();
                                    if (daysUntilSaturday < 0) daysUntilSaturday = 0;
                                    endOfWeek.setDate(endOfWeek.getDate() + daysUntilSaturday);
                                    newGroupValue = endOfWeek.toISOString().split('T')[0];
                                    break;
                                case '2': // Due Next Week - set to next week Saturday
                                    var nextWeekEnd = new Date(today);
                                    var daysUntilNextSaturday = 6 - nextWeekEnd.getDay() + 7;
                                    nextWeekEnd.setDate(nextWeekEnd.getDate() + daysUntilNextSaturday);
                                    newGroupValue = nextWeekEnd.toISOString().split('T')[0];
                                    break;
                                case '3': // Due Later - set to 3 weeks from now
                                    var later = new Date(today);
                                    later.setDate(later.getDate() + 21);
                                    newGroupValue = later.toISOString().split('T')[0];
                                    break;
                                case '4': // No Due Date - clear the date
                                    newGroupValue = '';
                                    break;
                            }
                        }

                        if (fieldName && ticketId) {
                            var $card = jQuery('#ticket_' + ticketId);

                            // OPTIMISTIC UI UPDATE - update visuals immediately before server confirms
                            if (groupBy === 'milestoneid') {
                                // Find the new swimlane's label for the milestone
                                var $newSwimlaneHeader = jQuery('#swimlane-row-' + newLaneId + ' .swimlane-header-label');
                                var newLabel = $newSwimlaneHeader.text() || leantime.i18n.__("label.no_milestone");

                                // Update milestone dropdown on card
                                var $milestoneDropdown = $card.find('.milestoneDropdown .dropdown-toggle .text');
                                if ($milestoneDropdown.length) {
                                    $milestoneDropdown.text(newLabel);
                                }

                                // The milestone's color is on its chip option.
                                var $milestoneMenuItem = $card.find('.milestoneDropdown .dropdown-menu a[data-value="' + newGroupValue + '"]');
                                var milestoneColor = $milestoneMenuItem.attr('data-color');
                                // A fill with no picked text color (not a hex color) keeps the chip's CSS text color.
                                var milestoneTextColor = $milestoneMenuItem.attr('data-text-color') || '';
                                if (!milestoneColor) {
                                    // "No Milestone": the grey of every empty chip
                                    milestoneColor = 'var(--grey)';
                                    milestoneTextColor = 'var(--grey-text-color)';
                                }

                                // Update the dropdown toggle colors (the text color is picked per fill)
                                $card.find('.milestoneDropdown .dropdown-toggle').css({
                                    'background-color': milestoneColor,
                                    'color': milestoneTextColor
                                });

                            } else if (groupBy === 'priority') {
                                // Update priority border and dropdown on card
                                $card.removeClass(function(index, className) {
                                    return (className.match(/(^|\s)priority-border-\S+/g) || []).join(' ');
                                }).addClass('priority-border-' + newGroupValue);

                                // Update priority dropdown text and background
                                var priorityLabels = {'1': 'Critical', '2': 'High', '3': 'Medium', '4': 'Low', '5': 'Lowest'};
                                var $priorityDropdown = jQuery('#priorityDropdownMenuLink' + ticketId);
                                if ($priorityDropdown.length) {
                                    $priorityDropdown.find('span.text').text(priorityLabels[newGroupValue] || newGroupValue);
                                    $priorityDropdown.removeClass('priority-bg-1 priority-bg-2 priority-bg-3 priority-bg-4 priority-bg-5');
                                    $priorityDropdown.addClass('priority-bg-' + newGroupValue);
                                }

                            } else if (groupBy === 'editorId') {
                                // Update user dropdown on card
                                var $userDropdown = jQuery('#userDropdownMenuLink' + ticketId);
                                if ($userDropdown.length) {
                                    // Update user image
                                    $userDropdown.find('span.text span img').attr('src', leantime.appUrl + '/users/profileImage/' + newGroupValue);

                                    // Get the new user's name from swimlane header
                                    var $newSwimlaneHeader = jQuery('#swimlane-row-' + newLaneId + ' .swimlane-header-label');
                                    var newUserName = $newSwimlaneHeader.text() || leantime.i18n.__("label.not_assigned_to_user");
                                    $userDropdown.find('span.text span#user' + ticketId).text(newUserName);
                                }

                            } else if (groupBy === 'storypoints') {
                                // Update effort dropdown on card
                                var storyPointLabels = {'0.5': '< 2min', '1': 'XS', '2': 'S', '3': 'M', '5': 'L', '8': 'XL', '13': 'XXL'};
                                var $effortDropdown = jQuery('#effortDropdownMenuLink' + ticketId);
                                if ($effortDropdown.length) {
                                    var newEffortLabel = storyPointLabels[newGroupValue];
                                    if (newEffortLabel) {
                                        // A size clears the empty chip's grey, as picking one from the chip does (core/chips.js).
                                        $effortDropdown.find('span.text').text(newEffortLabel);
                                        $effortDropdown.css({'background-color': '', 'color': ''});
                                    } else if (newGroupValue === '') {
                                        // No effort: grey with "?", like every empty chip.
                                        $effortDropdown.find('span.text').text(leantime.i18n.__('label.story_points_unkown'));
                                        $effortDropdown.css({'background-color': 'var(--grey)', 'color': 'var(--grey-text-color)'});
                                    } else {
                                        // A value the chip doesn't know (e.g. a lane's sort key): show it, leave the colours.
                                        $effortDropdown.find('span.text').text(newGroupValue);
                                    }
                                }

                            } else if (groupBy === 'sprint') {
                                // Update sprint dropdown on card
                                var $sprintDropdown = jQuery('#sprintDropdownMenuLink' + ticketId);
                                if ($sprintDropdown.length) {
                                    // Get the new sprint's name from swimlane header
                                    var $newSwimlaneHeader = jQuery('#swimlane-row-' + newLaneId + ' .swimlane-header-label');
                                    var newSprintName = $newSwimlaneHeader.text() || leantime.i18n.__("label.backlog");
                                    $sprintDropdown.find('span.text').text(newSprintName);
                                }

                            } else if (groupBy === 'dueDate') {
                                // Update due date display on card
                                var $dateDisplay = $card.find('.dues .fa-calendar').parent();
                                if ($dateDisplay.length && newGroupValue) {
                                    // Format the date for display (MM/DD/YYYY)
                                    var dateParts = newGroupValue.split('-');
                                    var formattedDate = dateParts[1] + '/' + dateParts[2] + '/' + dateParts[0];
                                    $dateDisplay.contents().filter(function() {
                                        return this.nodeType === 3; // Text nodes only
                                    }).first().replaceWith(' ' + formattedDate);
                                } else if ($dateDisplay.length && !newGroupValue) {
                                    // Clear the date display for "No Due Date"
                                    $dateDisplay.contents().filter(function() {
                                        return this.nodeType === 3;
                                    }).first().replaceWith(' ' + leantime.i18n.__("text.no_due_date"));
                                }
                            }

                            // Show success notification immediately for better perceived speed
                            jQuery.growl({message: leantime.i18n.__("short_notifications.todo_updated"), style: "success"});

                            var swimlaneValues = {};
                            swimlaneValues[fieldName] = newGroupValue;

                            // PATCH the ticket with the new swimlane value (confirmation happens in background)
                            var swimlaneWrite = leantime.rpc('Tickets.Tickets.patchTicket', { id: ticketId, values: swimlaneValues });
                            pendingWrites.push(swimlaneWrite);
                            swimlaneWrite
                                .catch(function() {
                                    jQuery.growl({message: leantime.i18n.__("short_notifications.not_saved") || "Error updating ticket", style: "error"});
                                    // Reload on failure to restore correct state
                                    location.reload();
                                });
                        }
                    }

                    // Clean up stored data
                    ui.item.removeData('originalSwimlaneId');

                    // Get the new parent swimlane for status update
                    var $targetSwimlane = ui.item.closest('.sortableTicketList');

                    var sortPayload = {};
                    var sortHandler = ui.item[0].id;


                    for (var i = 0; i < ticketStatusList.length; i++) {
                        if ($targetSwimlane.find(".contentInner.status_" + ticketStatusList[i]).length) {
                            sortPayload[ticketStatusList[i]] = $targetSwimlane.find(".contentInner.status_" + ticketStatusList[i]).sortable('serialize');
                        }
                    }

                    var statusWrite = leantime.rpc('Tickets.Tickets.updateTicketStatusAndSorting', { params: sortPayload, handler: sortHandler, preserveSortIndex: !manualSort });
                    pendingWrites.push(statusWrite);
                    statusWrite
                        .then(function () {
                            refreshTimerIfRunningOn(String(sortHandler).replace('ticket_', ''));
                        })
                        .catch(function (error) {
                            console.error('Could not update ticket status and sorting', error);
                        });

                    // Field-sorted board (#1536): the card sits where it was dropped, not at its sorted
                    // position. Once the status (and any swimlane) write has settled, reload so every
                    // column follows the sort again (a failed write also needs the reload to recover).
                    if (!manualSort) {
                        Promise.allSettled(pendingWrites).then(function () {
                            // In place: keeps the scroll position and the cards loaded so far.
                            leantime.modals.softReload();
                        });
                    }

                }
            });

        });

        function tilt_direction(item)
        {
            var left_pos = item.position().left,
                move_handler = function (e) {

                    if ((e.pageX + 5) > left_pos) {
                        item.addClass("right");
                        item.removeClass("left");
                    } else if (e.pageX < (left_pos + 5)) {
                        item.addClass("left");
                        item.removeClass("right");
                    } else {
                        item.removeClass("left");
                        item.removeClass("right");
                    }

                    left_pos = e.pageX;

                };
            jQuery("html").bind("mousemove", move_handler);
            item.data("move_handler", move_handler);
        }

        jQuery(".portlet")
            .addClass("ui-widget ui-widget-content ui-helper-clearfix ui-corner-all")
            .find(".portlet-header")
            .addClass("ui-widget-header ui-corner-all")
            .prepend("<span class='ui-icon ui-icon-minusthick portlet-toggle'></span>");

        jQuery(".portlet-toggle").click(function () {
            var icon = jQuery(this);
            icon.toggleClass("ui-icon-minusthick ui-icon-plusthick");
            icon.closest(".portlet").find(".portlet-content").toggle();
        });

    };

    /**
     * Grouped table views render one DataTable per group, but only the first table drives the
     * column picker. Each table also state-saves its own column visibility, so on load copy the
     * first table's visibility to the other groups and keep them in sync afterwards (#2235).
     */
    // True while fitTicketTableColumns changes column visibility on every table at once, so
    // the per-change sync and redraw below is skipped for those changes.
    var fittingTableColumns = false;

    var syncGroupedColumnVisibility = function (allTickets) {

        var tableCount = allTickets.tables().context.length;

        if (tableCount < 2) {
            return;
        }

        var applyToOtherTables = function (colIdx, visibility) {
            for (var i = 1; i < tableCount; i++) {
                allTickets.table(i).column(colIdx).visible(visibility, false);
            }
        };

        allTickets.table(0).columns().every(function (colIdx) {
            applyToOtherTables(colIdx, this.visible());
        });
        allTickets.columns.adjust().draw(false);

        allTickets.table(0).on(
            'column-visibility',
            function ( e, settings, colIdx, visibility ) {
                if (fittingTableColumns) {
                    return;
                }
                applyToOtherTables(colIdx, visibility);
                allTickets.columns.adjust().draw(false);
            }
        );
    };

    // To-do table columns that may be hidden when the table is wider than its box, least needed
    // first. Title, status and due date are never in this list. Hiding goes through DataTables'
    // own column visibility, so the Columns menu shows what is hidden and can bring it back.
    var TABLE_FIT_ORDER = [
        'planned-hours-col', 'remaining-hours-col', 'booked-hours-col', 'tags-col', 'effort-col',
        'sprint-col', 'priority-col', 'milestone-col', 'user-col', 'id-col'
    ];

    // Columns that stay off until the person switches them on in the Columns menu.
    var TABLE_OFF_BY_DEFAULT = ['planned-hours-col', 'remaining-hours-col'];

    /**
     * Keeps the to-do table inside its box by hiding columns from TABLE_FIT_ORDER until it
     * fits, and showing them again when there is room (on load, and when the table's box
     * changes width: window, side menu, opening a group). A column the person switched on in
     * the Columns menu is never hidden, and their own picks don't move other columns: what is
     * left over scrolls inside the box (.lt-table-scroll). Which columns were hidden to fit
     * (auto) and which the person switched on (user) are kept in the table's saved state, by
     * column class.
     */
    var fitTicketTableColumns = function (allTickets) {

        var first = allTickets.table(0);
        var without = function (list, item) {
            return list.filter(function (entry) {
                return entry !== item;
            });
        };

        var columnsOf = function (cls) {
            return allTickets.columns('.' + cls);
        };

        var isVisible = function (cls) {
            var cols = columnsOf(cls);
            return cols.count() > 0 && first.column('.' + cls).visible();
        };

        // State saved before ltFit existed: a column that is on although off by default is the
        // person's pick. One they switched off needs no entry, fit() only brings back auto columns.
        var loaded = (first.state.loaded() || {}).ltFit || {};
        var memory = {
            auto: Array.isArray(loaded.auto) ? loaded.auto : [],
            user: Array.isArray(loaded.user) ? loaded.user : TABLE_OFF_BY_DEFAULT.filter(isVisible)
        };

        // A closed group has no width to measure; it is fitted when it opens.
        var overflows = function (table) {
            var box = table.parentNode;
            return box.offsetParent !== null && table.offsetWidth > box.clientWidth + 1;
        };

        var tableCount = allTickets.tables().context.length;

        var visibleHeaders = function (i) {
            return allTickets.table(i).columns(':visible').header().toArray();
        };

        var shownBox = function () {
            for (var i = 0; i < tableCount; i++) {
                var box = allTickets.table(i).node().parentNode;
                if (box.offsetParent !== null) {
                    return box;
                }
            }
            return null;
        };

        // Grouped view: one table per group. Each column's width across all open groups, with
        // every table laid out at tableWidth ('1px' gives each column's narrowest width,
        // 'max-content' its widest), measured on the header cells.
        var columnWidths = function (tableWidth) {
            var result = [];
            for (var i = 0; i < tableCount; i++) {
                var table = allTickets.table(i).node();
                if (table.parentNode.offsetParent === null) {
                    continue;
                }
                var before = [table.style.width, table.style.minWidth];
                // min-width too: on phones mobile.css gives tables a minimum width.
                table.style.width = tableWidth;
                table.style.minWidth = '0';
                visibleHeaders(i).forEach(function (th, col) {
                    result[col] = Math.max(result[col] || 0, th.getBoundingClientRect().width);
                });
                table.style.width = before[0];
                table.style.minWidth = before[1];
            }
            return result;
        };

        var total = function (list) {
            return list.reduce(function (a, b) {
                return a + b;
            }, 0);
        };

        var unalign = function () {
            for (var i = 0; i < tableCount; i++) {
                allTickets.table(i).node().classList.remove('lt-table-aligned');
                allTickets.table(i).columns().header().toArray().forEach(function (th) {
                    th.style.width = '';
                });
            }
        };

        // Gives every group's table the same column widths, so columns line up from group to
        // group: the room in the box is shared out the way the browser does it for one table
        // (each column at least its narrowest, spare room by how much more it could use).
        var align = function () {
            if (tableCount < 2) {
                return;
            }
            unalign();
            var box = shownBox();
            if (!box) {
                return;
            }
            var mins = columnWidths('1px');
            var maxs = columnWidths('max-content');
            var room = box.clientWidth;
            var minSum = total(mins);
            var maxSum = total(maxs);
            var widths = mins.map(function (min, col) {
                var max = Math.max(maxs[col] || 0, min);
                if (minSum >= room) {
                    return min;
                }
                if (maxSum <= room) {
                    return max + (room - maxSum) * max / maxSum;
                }
                return min + (room - minSum) * (max - min) / (maxSum - minSum);
            });
            for (var i = 0; i < tableCount; i++) {
                allTickets.table(i).node().classList.add('lt-table-aligned');
                visibleHeaders(i).forEach(function (th, col) {
                    th.style.width = Math.floor(widths[col]) + 'px';
                });
            }
        };

        // Grouped, the columns must fit with every group's widest content at once.
        var fits = function () {
            if (tableCount < 2) {
                return !allTickets.tables().nodes().toArray().some(overflows);
            }
            var box = shownBox();
            return !box || total(columnWidths('1px')) <= box.clientWidth + 1;
        };

        // Floating chip menus are placed by core/menus.js with inline styles; a chip that stops
        // floating drops them, so its menu opens in place again.
        var setFloating = function (chip, on) {
            if (on) {
                chip.setAttribute('data-lt-dropdown-float', '');
                return;
            }
            chip.removeAttribute('data-lt-dropdown-float');
            chip.classList.remove('lt-dropdown-up');
            var menu = chip.querySelector(':scope > .dropdown-menu');
            if (menu) {
                ['position', 'left', 'top', 'right', 'bottom', 'maxHeight', 'maxWidth', 'overflowY']
                    .forEach(function (prop) {
                        menu.style[prop] = '';
                    });
            }
        };

        // Only a table that is still too wide scrolls in its box. Its chip menus then open
        // against the window (actions.dropdown's floating), or the box would clip them. Every
        // cell is marked, also those on other pages or in hidden columns (not in the DOM).
        var markOverflow = function () {
            for (var i = 0; i < allTickets.tables().context.length; i++) {
                var api = allTickets.table(i);
                var table = api.node();
                var over = overflows(table);
                if (table.ltOverflowing === over) {
                    continue;
                }
                table.ltOverflowing = over;
                table.parentNode.classList.toggle('lt-table-scroll--overflowing', over);
                api.cells().nodes().to$().find('[data-lt-chip]').each(function () {
                    setFloating(this, over);
                });
            }
        };

        var fit = function () {
            fittingTableColumns = true;
            unalign();

            memory.auto.forEach(function (cls) {
                columnsOf(cls).visible(true, false);
            });
            memory.auto = [];

            for (var i = 0; i < TABLE_FIT_ORDER.length && !fits(); i++) {
                var cls = TABLE_FIT_ORDER[i];
                if (memory.user.indexOf(cls) === -1 && isVisible(cls)) {
                    columnsOf(cls).visible(false, false);
                    memory.auto.push(cls);
                }
            }

            fittingTableColumns = false;
            allTickets.columns.adjust();
            align();
            markOverflow();
            first.state.save();
        };

        // After a draw (paging, sorting, a column switched on or off in the Columns menu) the
        // widths are worked out again, without hiding anything.
        var drawTimer = null;
        var realign = function () {
            clearTimeout(drawTimer);
            drawTimer = setTimeout(function () {
                if (!fittingTableColumns && document.contains(first.table().node())) {
                    align();
                    markOverflow();
                }
            }, 50);
        };

        first.on('stateSaveParams.dt', function (e, settings, data) {
            data.ltFit = memory;
        });

        // A change made in the Columns menu is the person's own pick.
        first.on('column-visibility.dt', function (e, settings, colIdx, visible) {
            if (fittingTableColumns) {
                return;
            }
            var header = first.column(colIdx).header();
            TABLE_FIT_ORDER.forEach(function (cls) {
                if (header && header.classList.contains(cls)) {
                    memory.auto = without(memory.auto, cls);
                    memory.user = without(memory.user, cls);
                    if (visible) {
                        memory.user.push(cls);
                    }
                }
            });
            first.state.save();
            realign();
        });

        var timer = null;
        var observer = null;

        // The page swaps in a new table after a to-do is saved in a dialog: the old one stops
        // here, so it never saves its out-of-date state over the new table's.
        var gone = function () {
            if (document.contains(first.table().node())) {
                return false;
            }
            clearTimeout(timer);
            observer.disconnect();
            return true;
        };

        var later = function () {
            clearTimeout(timer);
            timer = setTimeout(function () {
                if (!gone()) {
                    fit();
                }
            }, 150);
        };

        // Refit when a table's box changes width: the window, the side menu opening or closing,
        // or a closed group (no width) being opened. Closing a group (width 0) needs no refit.
        var widths = new WeakMap();
        observer = new ResizeObserver(function (entries) {
            if (gone()) {
                return;
            }
            var changed = entries.some(function (entry) {
                var width = Math.round(entry.contentRect.width);
                var before = widths.get(entry.target);
                widths.set(entry.target, width);
                return before !== undefined && before !== width && width > 0;
            });
            if (changed) {
                later();
            }
        });
        allTickets.tables().nodes().toArray().forEach(function (table) {
            observer.observe(table.parentNode);
        });
        // Paging and sorting can change how wide a table is, and so can a chip picked in a
        // cell (a longer label).
        allTickets.on('draw.dt', realign);
        allTickets.tables().nodes().toArray().forEach(function (table) {
            table.addEventListener('lt:chip:changed', realign);
        });

        fit();
    };

    var initTicketsTable = function (groupBy) {

        function isNumeric(n)
        {
            return !isNaN(parseFloat(n)) && isFinite(n);
        }

        jQuery(document).ready(function () {

            var size = 100;
            var columnIndex = false;


            var defaultOrder = [];

            var allTickets = jQuery(".ticketTable").DataTable({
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
                // The table sits in its own scroll box (.lt-table-scroll) so a table wider than
                // the page content scrolls there; autoWidth off lets the browser size columns to
                // the room there is (fitTicketTableColumns hides what doesn't fit).
                "dom": '<"top">r<"lt-table-scroll"t><"bottom">p<"clear">',
                "autoWidth": false,
                "searching": false,
                "stateSave": true,
                "displayLength":100,
                "order": defaultOrder,
                "columnDefs": [
                        { "visible": false, "targets": TABLE_OFF_BY_DEFAULT },
                        { "target": "no-sort", "orderable": false},
                        // Plain-text description: never shown in the table, only exported to CSV (#786).
                        { "visible": false, "orderable": false, "targets": "description-col" },
                    ],
                "footerCallback": function ( row, data, start, end, display ) {
                    var api = this.api(), data;

                    // converting to interger to find total
                    var intVal = function ( i ) {
                        return typeof i === 'string' ?
                            i.replace(/[\$,]/g, '') * 1 :
                            typeof i === 'number' ?
                        i : 0;
                    };

                    // Adding decimals picks up floating-point noise (0.25 + 0.33 + 0.17 + 0.67 gives
                    // 1.4200000000000002), so each total is shown to two decimals, without trailing
                    // zeros (#4204).
                    var roundHours = function (hours) {
                        return Math.round((parseFloat(hours) || 0) * 100) / 100;
                    };

                    // computing column Total of the complete result


                    var plannedHours = api
                        .column(10)
                        .data()
                        .reduce(function (a, b) {

                            if (isNumeric(a) === false) {
                                a = jQuery(a).val();
                            }

                            if (isNumeric(b) === false) {
                                b = jQuery(b).val();
                            }

                            if (isNaN(a)) {
                                a = 0; }
                            if (isNaN(b)) {
                                b = 0; }


                            return parseFloat(a) + parseFloat(b);
                        }, 0);

                    var hoursLeft = api
                        .column(11)
                        .data()
                        .reduce(function (a, b) {

                            if (isNumeric(a) === false) {
                                a = jQuery(a).val();
                            }

                            if (isNumeric(b) === false) {
                                b = jQuery(b).val();
                            }

                            if (isNaN(a)) {
                                a = 0; }
                            if (isNaN(b)) {
                                b = 0; }


                            return parseFloat(a) + parseFloat(b);
                        }, 0);

                    var loggedHours = api
                        .column(12)
                        .data()
                        .reduce(function (a, b) {
                            return parseFloat(a) + parseFloat(b);
                        }, 0);


                    // Update footer by showing the total with the reference of the column index
                    jQuery(api.column(9).footer()).html(leantime.i18n.__("label.total"));
                    jQuery(api.column(10).footer()).html(roundHours(plannedHours));
                    jQuery(api.column(11).footer()).html(roundHours(hoursLeft));
                    jQuery(api.column(12).footer()).html(roundHours(loggedHours));

                },

            });

            var buttons = new jQuery.fn.dataTable.Buttons(allTickets.table(0), {
                buttons: [
                    {
                        extend: 'csvHtml5',
                        title: leantime.i18n.__("label.filename_fileexport"),
                        charset: 'utf-8',
                        bom: true,
                        exportOptions: {
                            // Skip the unlabelled per-row actions menu (.no-sort): it has no export value and
                            // dumped its menu markup into every CSV row (#2042, #2192).
                            columns: ':not(.no-sort)',
                            format: {
                                body: function ( data, row, column, node ) {

                                    // data-export: readable value when the sort key is numeric (priority, effort),
                                    // or a formula-safe value (description). attr(), not data(): data() would
                                    // JSON-parse text that looks like an object/array/number.
                                    if ( typeof jQuery(node).attr('data-export') !== 'undefined') {
                                        return jQuery(node).attr('data-export');
                                    }
                                    if ( typeof jQuery(node).data('order') !== 'undefined') {
                                        return jQuery(node).data('order');
                                    }

                                    // No explicit export value: export the visible text, never raw HTML.
                                    return jQuery('<div>').html(data).text().replace(/\s+/g, ' ').trim();
                                }
                            }
                        }
                },
                {
                    extend: 'colvis',
                    // The row actions column has no name to show in the menu.
                    columns: ':not(.noVis):not(.no-sort)',
                    // The button sits at the right end of the bar: open the menu leftwards
                    // from its right edge so it stays on screen.
                    align: 'button-right'
                }
                ]
            }).container().appendTo(jQuery('#tableButtons'));

            // Buttons keeps the menu inside the window, but measures from the bar's offset
            // parent and can end a few pixels past the edge: nudge it fully on screen.
            jQuery('#tableButtons').on('buttons-popover.dt', '.dt-button-collection', function () {
                var rect = this.getBoundingClientRect();
                var gap = 8;
                var shift = Math.max(gap - rect.left, Math.min(0, window.innerWidth - gap - rect.right));
                if (shift !== 0) {
                    this.style.left = (parseFloat(getComputedStyle(this).left) + shift) + 'px';
                }
            });

            syncGroupedColumnVisibility(allTickets);
            fitTicketTableColumns(allTickets);

            jQuery('.ticketTable input').on('change', function ( e, settings, column, state ) {

                jQuery(this).parent().attr('data-order',jQuery(this).val());
                allTickets.draw();

            });
        });
    };

    var initTicketsList = function (groupBy) {

        jQuery(document).ready(function () {

            var size = 50;
            var columnIndex = false;
            var collapsedGroups = {};

            var defaultOrder = [];


            var allTickets = jQuery(".listStyleTable").DataTable({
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
                "dom": '<"top">rt<"bottom"<"center"p>><"clear">',
                "searching": false,
                "stateSave": true,
                "displayLength":25,
                "order": defaultOrder,
                "fnDrawCallback": function (oSettings) {

                    if (oSettings._iDisplayLength > oSettings.fnRecordsDisplay()) {
                        jQuery(oSettings.nTableWrapper).find('.dataTables_paginate').hide();
                    } else {
                        jQuery(oSettings.nTableWrapper).find('.dataTables_paginate').show();
                    }

                }
            });


        });
    };

    var initMilestoneTable = function (groupBy) {

        function isNumeric(n)
        {
            return !isNaN(parseFloat(n)) && isFinite(n);
        }

        jQuery(document).ready(function () {

            var size = 100;
            var columnIndex = false;


            var defaultOrder = [];

            var allTickets = jQuery(".ticketTable").DataTable({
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
                "dom": '<"top">rt<"bottom"><"clear">',
                "searching": false,
                "stateSave": true,
                "displayLength":100,
                "order": defaultOrder,
                "columnDefs": [
                    { "visible": false, "targets": 7 },
                    { "visible": false, "targets": 8 },
                    { "target": "no-sort", "orderable": false},
                ]

            });

            var buttons = new jQuery.fn.dataTable.Buttons(allTickets.table(0), {
                buttons: [
                    {
                        extend: 'csvHtml5',
                        title: leantime.i18n.__("label.filename_fileexport"),
                        charset: 'utf-8',
                        bom: true,
                        exportOptions: {
                            // Skip the unlabelled per-row actions menu (.no-sort): it has no export value and
                            // dumped its menu markup into every CSV row (#2042, #2192).
                            columns: ':not(.no-sort)',
                            format: {
                                body: function ( data, row, column, node ) {

                                    // data-export: readable value when the sort key is numeric (priority, effort),
                                    // or a formula-safe value (description). attr(), not data(): data() would
                                    // JSON-parse text that looks like an object/array/number.
                                    if ( typeof jQuery(node).attr('data-export') !== 'undefined') {
                                        return jQuery(node).attr('data-export');
                                    }
                                    if ( typeof jQuery(node).data('order') !== 'undefined') {
                                        return jQuery(node).data('order');
                                    }

                                    // No explicit export value: export the visible text, never raw HTML.
                                    return jQuery('<div>').html(data).text().replace(/\s+/g, ' ').trim();
                                }
                            }
                        }
                },
                    {
                        extend: 'colvis',
                        columns: ':not(.noVis)'
                }
                ]
            }).container().appendTo(jQuery('#tableButtons'));

            syncGroupedColumnVisibility(allTickets);

            jQuery('.ticketTable input').on('change', function ( e, settings, column, state ) {

                jQuery(this).parent().attr('data-order',jQuery(this).val());
                allTickets.draw();

            });

        });
    };

    var loadTicketToContainer = function (id, element, event) {

        // The list's detail pane is hidden on small screens (showList's mainClass): open the
        // to-do in its dialog there instead, the same as a #/tickets/showTicket/ link. A tap on
        // the row's status chip only opens the chip's menu.
        var target = jQuery(element)[0];
        if (target && target.offsetParent === null) {
            if (!(event && event.target && event.target.closest && event.target.closest('[data-lt-chip]'))) {
                window.location.hash = '#/tickets/showTicket/' + id;
            }
            return;
        }

        // Destroy any Tiptap editors before loading new content
        if (window.leantime && window.leantime.tiptapController && window.leantime.tiptapController.registry) {
            leantime.tiptapController.registry.destroyAll();
        }

        jQuery(".ticketRows").removeClass("active");
        jQuery("#row-" + id).addClass("active");

        var loadingHtml = "<div class='center'><img src='" + leantime.appUrl + "/dist/images/svg/loading-animation.svg' width='100px' /></div>";

        // The detail goes in with jQuery, not htmx: release the old content's enhanced selects
        // (their dropdown panels sit on <body>) before replacing it.
        function replaceContent(html)
        {
            var container = jQuery(element)[0];
            if (container && leantime.selectController) {
                leantime.selectController.destroyWithin(container);
            }
            jQuery(element).html(html);
        }

        // ... and initialize the new content the way an htmx swap would (selects, tags, dates).
        function showTicket(html)
        {
            replaceContent(html);
            leantime.initLoadedContent(jQuery(element)[0]);
            formSubmitHandler(element);
        }

        replaceContent(loadingHtml);

        function formSubmitHandler(element)
        {

            jQuery(element).find("form").each(function () {

                jQuery(this).on("submit", function (e) {

                    e.preventDefault();

                    // Destroy any Tiptap editors before submitting
                    if (window.leantime && window.leantime.tiptapController && window.leantime.tiptapController.registry) {
                        leantime.tiptapController.registry.destroyAll();
                    }

                    var data = jQuery(this).serialize();
                    var action = jQuery(this).attr("action");

                    replaceContent(loadingHtml);

                    jQuery.ajax({
                        url: action,
                        data: data,
                        type: "post",
                        success: function (data) {

                            showTicket(data);

                        },
                        error: function () {

                        }
                    });
                });

            });
        }



        jQuery.get(leantime.appUrl + '/tickets/showTicket/' + id, function ( data ) {

            showTicket(data);

        });

    };


    var addCommentTimesheetContent = function (commentId, taskId) {
        var content = leantime.i18n.__("text.discussion_on_todo").replace("%s", taskId)
        + "\n\r"
        + jQuery("#commentText-" + commentId).text();

        jQuery('li a[href*="timesheet"]').click();

        jQuery("#timesheet #description").val(content);

    };

    var openMilestoneModalManually = function (url) {
        jQuery.nmManual(url, {
            stack: true,
            sizes: {
                minW: 500,
                minH: 500
            }
        });
    };

    var openTicketModalManually = function (url) {
        jQuery.nmManual(url, {
            sizes: {
                minW: 1800,
                minH: 1800
            },
            resizable: true,
            autoSizable: true,
        });
    };

    // A ticket chip was changed (core/chips.js): keep the rest of the page in step.
    document.addEventListener('lt:chip:changed', function (event) {
        var chip = event.detail;
        if (chip.adapter !== 'ticket') {
            return;
        }

        // Grouped kanban: move the card to the swimlane of its new value.
        if (leantime.kanbanGroupBy && leantime.kanbanGroupBy === chip.field) {
            moveCardToSwimlane(chip.entityId, chip.value);
        }

        if (chip.field === 'priority') {
            jQuery(chip.element).parents(".ticketBox")
                .removeClass("priority-border-1 priority-border-2 priority-border-3 priority-border-4 priority-border-5")
                .addClass("priority-border-" + chip.value);
        }

        // A done status stops a timer running on this to-do server-side (#415).
        if (chip.field === 'status') {
            refreshTimerIfRunningOn(chip.entityId);
        }
    });

    // Make public what you want to have public, everything else is private
    return {

        initGanttChart:initGanttChart,
        updateRemainingHours:updateRemainingHours,
        updatePlannedHours:updatePlannedHours,
        initTimeSheetChart:initTimeSheetChart,
        initTicketSearchSubmit:initTicketSearchSubmit,
        initTicketKanban:initTicketKanban,
        initSubtaskLine:initSubtaskLine,
        initTicketsTable:initTicketsTable,
        initEffortDropdown:initEffortDropdown,
        initMilestoneDropdown:initMilestoneDropdown,
        initStatusDropdown:initStatusDropdown,
        initToolTips:initToolTips,
        initMilestoneDatesAsyncUpdate:initMilestoneDatesAsyncUpdate,
        initAsyncInputChange:initAsyncInputChange,
        initDueDateTimePickers:initDueDateTimePickers,
        setUpKanbanColumns:setUpKanbanColumns,
        updateBoardCounts:updateBoardCounts,
        addCommentTimesheetContent:addCommentTimesheetContent,
        initMilestoneTable:initMilestoneTable,
        initMilestoneDates:_initMilestoneDates,
        initTicketsList:initTicketsList,
        loadTicketToContainer:loadTicketToContainer,
        initTicketSearchUrlBuilder:initTicketSearchUrlBuilder,
        initSprintDates:initSprintDates,
        initSimpleColorPicker:initSimpleColorPicker,
        openMilestoneModalManually:openMilestoneModalManually,
        openTicketModalManually:openTicketModalManually
    };
})();
