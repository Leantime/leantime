leantime.calendarController = (function () {

    /**
     * Ticket dates (in the user's date/time formats) for a moved, resized or received calendar event.
     *
     * Read from FullCalendar's startStr/endStr, which carry the calendar's own timezone offset, so the
     * values are the wall-clock time the user dropped the event on. Reading the JS Date with
     * luxon.DateTime.fromJSDate() used the browser's timezone instead and shifted every time by the
     * difference whenever the calendar's zone (the user's setting) and the browser's differ.
     *
     * FullCalendar leaves `end` null for single-point events (a task with only a due date, or a to-do
     * dragged in); fall back to the start: same day for all-day events, one hour later for timed ones
     * (#3139, #3733).
     *
     * @param {Object} fcEvent    FullCalendar EventApi
     * @param {string} dateFormat Luxon date format
     * @param {string} timeFormat Luxon time format
     * @returns {{editFrom: string, timeFrom: string, editTo: string, timeTo: string}}
     */
    /**
     * Removes every other copy of the same entry, keeping keptEvent. A to-do can have two entries,
     * its due date and its planned time (dateContext); they are not copies of each other.
     *
     * FullCalendar's getEvents() returns new EventApi wrappers on each call, so comparing them with
     * keptEvent by identity never matched and the kept event removed itself too: a to-do dropped on
     * the calendar was saved but vanished until the page was reloaded. The kept event is tagged with
     * a unique marker instead and recognised by that.
     *
     * @param {Object} calendar  FullCalendar Calendar
     * @param {Object} keptEvent FullCalendar EventApi to keep (enitityType, enitityId and dateContext say what it is)
     */
    var removeStaleCopies = function (calendar, keptEvent) {
        var entry = keptEvent.extendedProps;
        var keepMarker = 'keep-' + Date.now() + '-' + Math.random().toString(36).slice(2);

        keptEvent.setExtendedProp('keepMarker', keepMarker);

        calendar.getEvents().forEach(function (otherEvent) {
            if (otherEvent.extendedProps.keepMarker !== keepMarker
                && otherEvent.extendedProps.enitityType == entry.enitityType
                && otherEvent.extendedProps.dateContext == entry.dateContext
                && String(otherEvent.extendedProps.enitityId) === String(entry.enitityId)) {
                otherEvent.remove();
            }
        });
    };

    var buildTicketDateValues = function (fcEvent, dateFormat, timeFormat) {
        var start = luxon.DateTime.fromISO(fcEvent.startStr, { setZone: true });
        var end = fcEvent.endStr
            ? luxon.DateTime.fromISO(fcEvent.endStr, { setZone: true })
            : (fcEvent.allDay ? start : start.plus({ hours: 1 }));

        return {
            editFrom: start.toFormat(dateFormat),
            timeFrom: start.toFormat(timeFormat),
            editTo: end.toFormat(dateFormat),
            timeTo: end.toFormat(timeFormat),
        };
    };

    // Saves an entry someone moved, resized or dropped, and puts it back when that is refused or fails.
    // Resolves to whether it was saved.
    var saveOrRevert = function (info, request) {
        return request.then(function (success) {
            if (!success) {
                throw new Error(leantime.i18n.__("short_notifications.not_saved"));
            }
            showInOtherCalendars(info);
            return true;
        }).catch(function (error) {
            jQuery.growl({ message: (error && error.message) ? error.message : leantime.i18n.__("short_notifications.not_saved"), style: "error" });
            info.revert();
            console.error('Could not save the calendar change', error);
            return false;
        });
    };

    var saveTicketDates = function (info, ticketId) {
        return saveOrRevert(info, leantime.rpc('Tickets.Tickets.patchTicket', {
            id: ticketId,
            values: buildTicketDateValues(
                info.event,
                leantime.dateHelper.getFormatFromSettings("dateformat", "luxon"),
                leantime.dateHelper.getFormatFromSettings("timeformat", "luxon")
            )
        }));
    };

    // Dates of a moved or resized personal event, in UTC as they are stored. FullCalendar gives an
    // all-day entry no time (it starts at midnight in the calendar's timezone), and no end after a
    // move between the hours and the all-day row: then it lasts that day, or one hour.
    var buildEventValues = function (fcEvent, timeZone) {
        var start = luxon.DateTime.fromISO(fcEvent.startStr, { zone: timeZone });
        var end = fcEvent.endStr
            ? luxon.DateTime.fromISO(fcEvent.endStr, { zone: timeZone })
            : (fcEvent.allDay ? start : start.plus({ hours: 1 }));
        var forDb = function (date) {
            return date.toUTC().toFormat('yyyy-MM-dd HH:mm:ss');
        };

        return { dateFrom: forDb(start), dateTo: forDb(end), allDay: fcEvent.allDay ? 'true' : 'false' };
    };

    // eventDrop and eventResize of the calendars on My Work and in the side panel.
    var onEntryMoved = function (info) {
        var entry = info.event.extendedProps;
        if (entry.enitityType == "event") {
            saveOrRevert(info, leantime.rpc('Calendar.Calendar.patch', {
                id: entry.enitityId,
                params: buildEventValues(info.event, leantime.i18n.__("usersettings.timezone"))
            }));
        } else if (entry.dateContext == "due") {
            saveOrRevert(info, leantime.rpc('Tickets.Tickets.patchTicket', {
                id: entry.enitityId,
                values: { dateToFinish: info.event.startStr }
            }));
        } else if (entry.enitityType == "ticket") {
            saveTicketDates(info, entry.enitityId);
        }
    };

    // eventReceive: a to-do dropped from My To-Dos. The dropped event is the only one with the new
    // dates (the event source is a server-rendered snapshot), so keep it, make it behave like a
    // scheduled to-do, and drop a copy still shown at its old slot (#3733).
    var onTodoDropped = function (info) {
        info.event.setExtendedProp('enitityType', 'ticket');
        info.event.setExtendedProp('enitityId', info.event.id);
        info.event.setExtendedProp('dateContext', 'edit');
        saveTicketDates(info, info.event.id).then(function (saved) {
            if (saved) {
                removeStaleCopies(info.view.calendar, info.event);
            }
        });
    };

    // My Work can show two calendars, the widget and the side panel: what changes in one shows in
    // the other.
    var pageCalendars = [];

    var addPageCalendar = function (calendar) {
        pageCalendars.push(calendar);
    };

    var showInOtherCalendars = function (info) {
        pageCalendars = pageCalendars.filter(function (calendar) {
            return calendar.el.isConnected;
        });
        pageCalendars.forEach(function (calendar) {
            if (calendar !== info.view.calendar) {
                removeStaleCopies(calendar, calendar.addEvent(info.event.toPlainObject()));
            }
        });
    };

    // Lets the to-dos in My To-Dos be dropped on the calendars on the page. One for the list,
    // however many calendars there are: with two, every drop would be saved twice.
    var todoDraggable = null;
    var todoList = null;

    var makeTodosDraggable = function () {
        var list = document.getElementById('yourToDoContainer');
        if (list === todoList) {
            return;
        }
        if (todoDraggable) {
            todoDraggable.destroy();
        }
        todoList = list;
        todoDraggable = list ? new FullCalendar.ThirdPartyDraggable(list, {
            itemSelector: '.draggable-todo',
            mirrorClass: 'dragging-mirror',
            eventDragMinDistance: 10,
            // Must be a CSS selector string, not a function: FullCalendar calls
            // document.querySelector(this.mirrorSelector) on it directly. Matches
            // mirrorClass above (the class FullCalendar itself adds to the mirror).
            mirrorSelector: '.dragging-mirror',
            eventData: function (todo) {
                var ticket = jQuery(todo).data("event");

                return {
                    id: ticket.id,
                    title: ticket.title,
                    color: ticket.color,
                    enitityType: "ticket",
                    duration: '01:00',
                    url: ticket.url,
                    // Shown on its own line as soon as it's dropped, as after a reload.
                    projectName: ticket.projectName || '',
                };
            }
        }) : null;
    };

    // The event's hover text: its title, after its project when it has one ("Food Pantry: Order
    // supplies"). The cards show only the title; the project is on hover only.
    var setEventHoverTitle = function (info) {
        if (!info || !info.el || !info.event || !info.event.title) {
            return;
        }
        var projectName = info.event.extendedProps.projectName;
        info.el.setAttribute('title', projectName ? projectName + ': ' + info.event.title : info.event.title);
    };

    // The view to show for a picked view. On phones a week of seven time columns is too narrow to read
    // (each day about 37px), so "Week" shows the same week as a list there. The picked view is still
    // what gets saved, so a bigger screen shows the week grid again.
    var phoneScreen = window.matchMedia('(max-width: 575px)');

    var viewForScreen = function (view) {
        if (view === 'timeGridWeek' && phoneScreen.matches) {
            return 'listWeek';
        }

        return view;
    };

    // Turning the phone (or resizing the window) across that width swaps the week grid and the week list,
    // on the same week. A calendar that's gone from the page (an in-place refresh after a dialog save
    // renders a new one) is dropped, so it isn't kept in memory.
    var widthFollowers = [];

    var dropGoneCalendars = function () {
        widthFollowers = widthFollowers.filter(function (follower) {
            return follower.calendar.el && follower.calendar.el.isConnected;
        });
    };

    phoneScreen.addEventListener('change', function () {
        dropGoneCalendars();
        widthFollowers.forEach(function (follower) {
            // Only Week has two forms. The select can't show every saved view, so what it says for
            // the others isn't always the view on screen.
            if (follower.pickedView() !== 'timeGridWeek') {
                return;
            }

            var view = viewForScreen('timeGridWeek');
            if (follower.calendar.view.type !== view) {
                follower.calendar.changeView(view);
            }
        });
    });

    // pickedView returns the view picked in the page's view select.
    var followScreenWidth = function (calendar, pickedView) {
        dropGoneCalendars();
        widthFollowers.push({ calendar: calendar, pickedView: pickedView });
    };

    // Stacks the title under the time instead of FullCalendar's default single-line dot+time+title,
    // which left ~0px for the title in this widget's narrow columns. Builds DOM nodes with textContent
    // only, never HTML, so a title can't be parsed as markup. Reuses FullCalendar's own
    // fc-daygrid-event-dot/fc-event-time/fc-event-title classes for the existing color/theme CSS.
    var monthEventContent = function (info) {
        // info.event can be missing while an external item is being dragged over the calendar.
        if (!info || !info.event) {
            return {domNodes: []};
        }

        var wrapper = document.createElement('div');
        wrapper.className = 'dashboard-month-event';

        var dot = document.createElement('span');
        dot.className = 'fc-daygrid-event-dot';
        wrapper.appendChild(dot);

        if (info.timeText) {
            var time = document.createElement('span');
            time.className = 'fc-event-time';
            time.textContent = info.timeText;
            wrapper.appendChild(time);
        }

        var title = document.createElement('span');
        title.className = 'fc-event-title';
        title.textContent = info.event.title || '';
        wrapper.appendChild(title);

        return {domNodes: [wrapper]};
    };

    var closeModal = false;

    // Disconnected and replaced on each init, so a widget reload doesn't stack a second observer
    // reacting to the same popovers.
    var activePopoverObserver = null;

    // Lets a poll loop started by a previous init recognize it's stale and stop, since
    // disconnecting the observer above doesn't cancel an already-scheduled setTimeout.
    var activePopoverGeneration = null;

    //Functions
    var initCalendar = function (userEvents) {

        var date = new Date();
        var d = date.getDate();
        var m = date.getMonth();
        var y = date.getFullYear();

        var heightWindow = jQuery("body").height() - 260;

        var calendar = jQuery('#calendar').fullCalendar({
            timeZone: leantime.i18n.__("usersettings.timezone"),
            height: heightWindow,
            header: {
                left: 'prev,next today',
                center: 'title',
                right: 'month,agendaWeek,agendaDay,listDay'
            },
            titleFormat: {
                month: 'MMMM yyyy',
                week: "MMM d[ yyyy]{ '&#8212;'[ MMM] d yyyy}",
                day: 'dddd, MMM d, yyyy'
            },
            columnFormat: {
                month: leantime.i18n.__("language.columnFormatMonth"),
                week: leantime.i18n.__("language.columnFormatWeek"),
                day: leantime.i18n.__("language.columnFormatday")
            },
            timeFormat: { // for event elements
                '': leantime.dateHelper.getFormatFromSettings("timeformat", "luxon")
            },
            // locale
            isRTL: leantime.i18n.__("language.isRTL") == "false" ? 0 : 1,
            firstDay: leantime.i18n.__("language.firstDayOfWeek"),
            monthNames: leantime.i18n.__("language.monthNames").split(","),
            monthNamesShort: leantime.i18n.__("language.monthNamesShort").split(","),
            dayNames: leantime.i18n.__("language.dayNames").split(","),
            dayNamesShort: leantime.i18n.__("language.dayNamesShort").split(","),
            buttonText: {
                prev: '&laquo;',
                next: '&raquo;',
                prevYear: '&nbsp;&lt;&lt;&nbsp;',
                nextYear: '&nbsp;&gt;&gt;&nbsp;',
                today: leantime.i18n.__("buttons.today"),
                month: leantime.i18n.__("buttons.month"),
                week: leantime.i18n.__("buttons.week"),
                day: leantime.i18n.__("buttons.day")
            },
            select: function (start, end, allDay) {
                var title = prompt(leantime.i18n.__("label.event_title"));
                if (title) {
                    calendar.fullCalendar(
                        'renderEvent',
                        {
                            title: title,
                            start: start,
                            end: end,
                            allDay: allDay
                        },
                        true // make the event "stick"
                    );
                }
                calendar.fullCalendar('unselect');
            },
            events: userEvents,
            eventColor: '#0866c6'
        });
    };

    var initEventDatepickers = function () {

        jQuery(document).ready(function () {

            jQuery.datepicker.setDefaults(
                { beforeShow: function (i) {
                    if (jQuery(i).attr('readonly')) {
                        return false; } } }
            );

            var dateFormat = leantime.dateHelper.getFormatFromSettings("dateformat", "jquery");

            from = jQuery("#event_date_from")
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
                    function (date) {
                        to.datepicker("option", "minDate", getDate(this));

                        if (jQuery("#event_date_to").val() == '') {
                            jQuery("#event_date_to").val(jQuery("#event_date_from").val());
                        }
                    }
                ),

            to = jQuery("#event_date_to").datepicker(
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
        });


    };

    var initExportModal = function () {

        var exportModalConfig = {
            sizes: {
                minW: 400,
                minH: 350
            },
            resizable: true,
            autoSizable: true,
            callbacks: {
                afterShowCont: function () {

                    jQuery(".formModal").nyroModal(exportModalConfig);
                },
                beforeClose: function () {
                    location.reload();
                }


            },
            titleFromIframe: true
        };
        jQuery(".exportModal").nyroModal(exportModalConfig);

    }

    // eventDidMount of the calendars on My Work and in the side panel.
    var onEntryShown = function (info) {
        if (info.isDraggable === false) {
            jQuery(info.el).addClass("locked");
        }

        // Month view line-clamps long titles visually; title attribute lets sighted
        // mouse users read the full text on hover (harmless in other views too).
        setEventHoverTitle(info);

        // A meeting link opens the meeting.
        var location = info.event.extendedProps.location;
        if (location && location.indexOf("http") === 0) {
            jQuery(info.el).attr("href", location);
            jQuery(info.el).attr("target", "_blank");
        }
    };

    // For a calendar people plan their day in (My Work, the side panel): entries can be moved and
    // resized, to-dos dropped on it. Not `editable: true`: with that, FullCalendar also lets an
    // entry be dragged from one calendar on the page into another.
    var planningOptions = {
        eventStartEditable: true,
        eventDurationEditable: true,
        droppable: true,
        eventDrop: onEntryMoved,
        eventResize: onEntryMoved,
        eventReceive: onTodoDropped,
        eventDidMount: onEntryShown
    };

    var initWidgetCalendar = function (element, initialView) {

        let calendarEl = document.querySelector(element);
        let userDateFormat = leantime.dateHelper.getFormatFromSettings("dateformat", "luxon");
        let userTimeFormat = leantime.dateHelper.getFormatFromSettings("timeformat", "luxon");

        const calendar = new FullCalendar.Calendar(calendarEl, {
            timeZone: leantime.i18n.__("usersettings.timezone"),
            height: 'calc(100% - 65px)',
            stickyHeaderDates: true,
            initialView: initialView,
            dayHeaderFormat: userDateFormat,
            eventTimeFormat: userTimeFormat,
            slotLabelFormat: userTimeFormat,
            firstDay: leantime.i18n.__("language.firstDayOfWeek"),
            // closeHint has no entry in FullCalendar's fr locale pack (and several others),
            // so it silently falls back to English; Leantime already has a string for this.
            closeHint: leantime.i18n.__("buttons.close"),
            // fr locale pack's "+N en plus" reads as an awkward double "plus"; French only,
            // every other locale keeps its own pack's moreLinkText untouched. Spread-in (not
            // `moreLinkText: ... : undefined`) so other languages' own default isn't overwritten.
            // Function form (not a plain string) is needed to match singular/plural "autre(s)".
            ...(leantime.i18n.__("language.code") === 'fr' ? {
                moreLinkText: function (num) {
                    return '+' + num + ' ' + (num === 1 ? 'autre' : 'autres');
                },
            } : {}),
            views: {
                // Kept the view id 'multiMonthOneMonth' (referenced by calendar.blade.php's Month
                // toggle) though the type below is now dayGridMonth, not multiMonth: that component
                // hardcodes dayMaxEvents/dayMaxEventRows to true internally, ignoring the options
                // below, which is why #3863's dayMaxEvents: false never fully worked here.
                multiMonthOneMonth: {
                    type: 'dayGridMonth',
                    titleFormat: {month: 'long', year: 'numeric'},
                    dayHeaderFormat: {weekday: 'short'},
                    fixedWeekCount: false,
                    dayMaxEvents: 2,
                    moreLinkClick: 'popover',
                    eventContent: monthEventContent,
                },
                timeGridDay: {
                    dayHeaders: false
                },
                listWeek: {
                    listDayFormat: {weekday: 'long'},
                    listDaySideFormat: leantime.dateHelper.getFormatFromSettings("dateformat", "luxon"),
                }
            },
            ...planningOptions,
            eventSources: eventSources,
            headerToolbar: false,
            nowIndicator: true,
            bootstrapFontAwesome: {
                close: 'fa-times',
                prev: 'fa-chevron-left',
                next: 'fa-chevron-right',
                prevYear: 'fa-angle-double-left',
                nextYear: 'fa-angle-double-right'
            }
        });

        addPageCalendar(calendar);

        jQuery(document).ready(function () {
            makeTodosDraggable();
            initButtons();
            calendar.scrollToTime(Date.now());
        });

        function initButtons() {

            calendar.setOption('locale', leantime.i18n.__("language.code"));
            calendar.render();

            calendar.scrollToTime(Date.now());

            // FullCalendar positions the "+N more" popover with no regard for whether it fits
            // the window or a clipping ancestor, and its CSS max-height is a fixed cap even when
            // less space is actually available. getVisibleLimits finds the tightest top/bottom
            // bound in viewport coordinates (window + every non-"visible overflow" ancestor);
            // shrinkPopoverBodyToFit and clampPopoverToVisibleArea below use it to fix both.
            var getVisibleLimits = function (el, margin) {
                var top = margin;
                var bottom = window.innerHeight - margin;
                var ancestor = el.parentElement;
                while (ancestor && ancestor !== document.body) {
                    var ancestorStyle = getComputedStyle(ancestor);
                    if (ancestorStyle.overflowY !== 'visible' || ancestorStyle.overflowX !== 'visible') {
                        var ancestorRect = ancestor.getBoundingClientRect();
                        top = Math.max(top, ancestorRect.top + margin);
                        bottom = Math.min(bottom, ancestorRect.bottom - margin);
                    }
                    ancestor = ancestor.parentElement;
                }

                return {top: top, bottom: bottom};
            };

            // Caps the popover body's height to the space actually available (limits minus
            // header and .fc-popover's own border), never more than calendar.css's min(45vh,
            // 320px). No minimum floor: a floor could itself push the popover past a clipping
            // ancestor's edge in the exact cramped case this exists to handle.
            var shrinkPopoverBodyToFit = function (node, limits) {
                var body = node.querySelector('.fc-popover-body');
                if (!body) {
                    return;
                }
                var header = node.querySelector('.fc-popover-header');
                var headerHeight = header ? header.getBoundingClientRect().height : 0;
                var popoverStyle = getComputedStyle(node);
                var borderHeight = parseFloat(popoverStyle.borderTopWidth || 0)
                    + parseFloat(popoverStyle.borderBottomWidth || 0);
                var maxAllowed = Math.min(320, window.innerHeight * 0.45);
                var available = (limits.bottom - limits.top) - headerHeight - borderHeight;
                body.style.maxHeight = Math.max(0, Math.min(available, maxAllowed)) + 'px';
            };

            // Translates the popover's CSS `top` by `delta`, a pure viewport-space difference
            // (rect/limits are re-measured from scratch each call, so delta never accumulates
            // across repeated calls) -- valid regardless of which coordinate system `top` is
            // itself expressed in. Checks both edges, not just the bottom.
            var clampPopoverToVisibleArea = function (node, margin) {
                var limits = getVisibleLimits(node, margin);
                shrinkPopoverBodyToFit(node, limits);
                var rect = node.getBoundingClientRect();
                var currentTop = parseFloat(node.style.top) || 0;
                var delta = 0;
                if (rect.bottom > limits.bottom) {
                    delta = limits.bottom - rect.bottom;
                } else if (rect.top < limits.top) {
                    delta = limits.top - rect.top;
                }
                if (delta !== 0) {
                    node.style.top = (currentTop + delta) + 'px';
                }
            };

            // FullCalendar can still be populating the popover after it's inserted, so a single
            // check right after insertion undershoots. requestAnimationFrame and a ResizeObserver
            // on the popover both proved unreliable here (confirmed via logging in the deployed
            // bundle); setTimeout is the one that reliably keeps firing, hence this short,
            // bounded poll loop (15 checks, 50ms apart). thisGeneration lets a poll loop from a
            // previous init recognize it's superseded.
            if (activePopoverObserver) {
                activePopoverObserver.disconnect();
            }
            var thisGeneration = {};
            activePopoverGeneration = thisGeneration;
            activePopoverObserver = new MutationObserver(function (mutations) {
                mutations.forEach(function (mutation) {
                    mutation.addedNodes.forEach(function (node) {
                        if (node.nodeType !== 1 || !node.classList || !node.classList.contains('fc-popover')) {
                            return;
                        }
                        var margin = 8;
                        var checksLeft = 15;
                        var pollOnce = function () {
                            if (activePopoverGeneration !== thisGeneration || !document.body.contains(node) || checksLeft <= 0) {
                                return;
                            }
                            checksLeft -= 1;
                            clampPopoverToVisibleArea(node, margin);
                            setTimeout(pollOnce, 50);
                        };
                        pollOnce();
                    });
                });
            });
            activePopoverObserver.observe(calendarEl, {childList: true, subtree: true});

            jQuery('.minCalendar .fc-prev-button').click(function () {
                calendar.prev();
                calendar.getCurrentData()
            });
            jQuery('.minCalendar .fc-next-button').click(function () {
                calendar.next();
            });
            jQuery('.minCalendar .fc-today-button').click(function () {
                calendar.today();
            });
            jQuery(".minCalendar .calendarViewSelect").on("click", function (e) {

                var newView = jQuery(this).data("value");
                calendar.changeView(newView);

                // Show the day selector only in day view
                if (newView === 'timeGridDay') {
                    jQuery('.day-selector').show();
                } else {
                    jQuery('.day-selector').hide();
                }

                leantime.rpc('Api.Api.setSubmenuState', {
                    submenu: "dashboardCalendarView",
                    state: newView
                }).catch(function (e) { console.error('Could not update submenu state', e); });

            });

            // Initialize day selector buttons (only active in day view)
            jQuery('.day-button').on('click', function() {
                var date = jQuery(this).data('date');
                calendar.gotoDate(date);

                // Update active state
                jQuery('.day-button').removeClass('active');
                jQuery(this).addClass('active');
            });
        }
    };

    // The calendar in the side-app panel (Hxcontrollers/SideApp), and the day it was left on: the
    // panel body is re-rendered, e.g. after saving a to-do, and the calendar stays on that day.
    var sideAppCalendar = null;
    var sideAppDay = null;

    // One day: to-dos can be dropped on it, entries moved and resized, a click opens their dialog.
    // Its data comes from the element (data-event-sources), not from page globals, so it can sit
    // next to the dashboard's calendar widget.
    var initSideAppCalendar = function (calendarEl) {

        var timeZone = leantime.i18n.__("usersettings.timezone");
        var userTimeFormat = leantime.dateHelper.getFormatFromSettings("timeformat", "luxon");

        sideAppCalendar = new FullCalendar.Calendar(calendarEl, {
            timeZone: timeZone,
            locale: leantime.i18n.__("language.code"),
            height: '100%',
            initialView: 'timeGridDay',
            initialDate: sideAppDay || undefined,
            headerToolbar: { left: 'prev,next today', center: '', right: '' },
            buttonText: { today: leantime.i18n.__("buttons.today") },
            dayHeaderFormat: { weekday: 'long', month: 'short', day: 'numeric' },
            eventTimeFormat: userTimeFormat,
            slotLabelFormat: userTimeFormat,
            nowIndicator: true,
            scrollTime: Math.max(0, luxon.DateTime.now().setZone(timeZone).hour - 1) + ':00:00',
            ...planningOptions,
            eventSources: JSON.parse(calendarEl.getAttribute('data-event-sources'))
        });

        addPageCalendar(sideAppCalendar);
        makeTodosDraggable();
        sideAppCalendar.render();
    };

    if (window.htmx) {
        htmx.onLoad(function (content) {
            if (content.matches && content.matches('.lt-sideapp-calendar')) {
                initSideAppCalendar(content);
            }
            // My To-Dos (re)loaded next to a calendar.
            if (content.id === 'yourToDoContainer' && pageCalendars.length > 0) {
                makeTodosDraggable();
            }
        });

        // Also sent when the panel is closed or shows another app (modals.js, releaseContent).
        document.addEventListener('htmx:beforeCleanupElement', function (event) {
            if (sideAppCalendar && event.target.contains(sideAppCalendar.el)) {
                sideAppDay = sideAppCalendar.getDate();
                sideAppCalendar.destroy();
                sideAppCalendar = null;
            }
        });
    }

    // Make public what you want to have public, everything else is private
    return {
        buildTicketDateValues: buildTicketDateValues,
        buildEventValues: buildEventValues,
        planningOptions: planningOptions,
        addPageCalendar: addPageCalendar,
        removeStaleCopies: removeStaleCopies,
        initCalendar:initCalendar,
        initEventDatepickers:initEventDatepickers,
        initExportModal:initExportModal,
        initWidgetCalendar:initWidgetCalendar,
        setEventHoverTitle:setEventHoverTitle,
        viewForScreen:viewForScreen,
        followScreenWidth:followScreenWidth
    };
})();
