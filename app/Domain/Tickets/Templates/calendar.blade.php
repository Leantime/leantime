@extends($layout)

@section('content')

@php
    $milestones = $milestones ?? [];
    // Milestones are all-day spans, so their days are read in the viewer's timezone (the
    // calendar's timeZone below).
    $calendarTimezone = dtHelper()->userNow()->getTimezone()->getName();
    // The calendar's last view (saved by the view select via Api.Api.setSubmenuState).
    $projectCalendarView = app(\Leantime\Core\UI\UiState::class)->get('myProjectCalendarView', 'dayGridMonth');
@endphp

{!! $tpl->displayNotification() !!}

@include('tickets::submodules.timelineHeader')

<div class="maincontent">
    @include('tickets::submodules.timelineTabs')
    <x-global::layout.content-box>

        {{-- New / Filter moved into the nav bar (timelineTabs). The month
             title and the FullCalendar prev/next controls remain here. --}}
        <div class="row">
            {{-- Empty leading column keeps the month title optically centered on
                 the page: it is centered WITHIN its column, so it needs the
                 middle third, not the left half. --}}
            <div class="col-md-4"></div>
            <div class="col-md-4">
                <div class="fc-center center" id="calendarTitle" style="padding-top:5px;">
                    <h2>..</h2>
                </div>
            </div>
            <div class="col-md-4">

                <button class="fc-next-button btn btn-default right" type="button" aria-label="{{ __('datatables.next') }}" style="margin-right:5px;">
                    <span class="fc-icon fc-icon-chevron-right" aria-hidden="true"></span>
                </button>
                <button class="fc-prev-button btn btn-default right" type="button" aria-label="{{ __('datatables.previous') }}" style="margin-right:5px;">
                    <span class="fc-icon fc-icon-chevron-left" aria-hidden="true"></span>
                </button>

                <button class="fc-today-button btn btn-default right" style="margin-right:5px;">{{ __('label.today_lowercase') }}</button>


                <x-global::forms.select id="my-select" width="sm" style="margin-right:5px;" class="right">
                    <option class="fc-timeGridDay-button fc-button fc-state-default fc-corner-right" value="timeGridDay" {{ $projectCalendarView == 'timeGridDay' ? 'selected' : '' }}>{{ __('buttons.day', 'Day') }}</option>
                    <option class="fc-timeGridWeek-button fc-button fc-state-default fc-corner-right" value="timeGridWeek" {{ $projectCalendarView == 'timeGridWeek' ? 'selected' : '' }}>{{ __('buttons.week', 'Week') }}</option>
                    <option class="fc-dayGridMonth-button fc-button fc-state-default fc-corner-right" value="dayGridMonth" {{ $projectCalendarView == 'dayGridMonth' ? 'selected' : '' }}>{{ __('buttons.month', 'Month') }}</option>
                    <option class="fc-multiMonthYear-button fc-button fc-state-default fc-corner-right" value="multiMonthYear" {{ $projectCalendarView == 'multiMonthYear' ? 'selected' : '' }}>{{ __('label.year', 'Year') }}</option>
                </x-global::forms.select>

            </div>

        </div>
        <div class="calendar-wrapper">
            <div id="calendar"></div>
        </div>

    </x-global::layout.content-box>
</div>

@once @push('scripts')
<script type="text/javascript">

    jQuery(document).ready(function(){


    @if (isset($_GET['showMilestoneModal']))
        @php
            $modalUrl = $_GET['showMilestoneModal'] == '' ? '' : '/'.(int) $_GET['showMilestoneModal'];
        @endphp

        window.history.pushState({},document.title, '{{ BASE_URL }}/tickets/roadmap');
        // The same dialog as a click on the milestone opens (core/modals.js).
        window.location.hash = '#/tickets/editMilestone{{ $modalUrl }}';

    @endif


});


    var events = [
        @foreach ($milestones as $mlst)
            @php
                $headline = __('label.'.strtolower($mlst->type)).': '.$mlst->headline;
                if ($mlst->type == 'milestone') {
                    $headline .= ' ('.$mlst->percentDone.'% Done)';
                }

                $color = '#8D99A6';
                if ($mlst->type == 'milestone') {
                    $color = $mlst->tags;
                }

                $sortIndex = 0;
                if ($mlst->sortIndex != '' && is_numeric($mlst->sortIndex)) {
                    $sortIndex = $mlst->sortIndex;
                }

                $dependencyList = [];
                if ($mlst->milestoneid != 0) {
                    $dependencyList[] = $mlst->milestoneid;
                }

                if ($mlst->dependingTicketId != 0) {
                    $dependencyList[] = $mlst->dependingTicketId;
                }
            @endphp

        {

            title: @json($headline),

            @if ($mlst->type == 'milestone')
                {{-- One all-day event from the first to the last planned day (the end is the day
                     after, as calendars expect). No end date: the start day only. No start: the due day. --}}
                @php
                    $milestoneDays = \Leantime\Domain\Tickets\Support\WorkStart::allDayRange($mlst->editFrom, $mlst->editTo, $calendarTimezone)
                        ?? \Leantime\Domain\Tickets\Support\WorkStart::allDayRange($mlst->dateToFinish, null, $calendarTimezone);
                @endphp
                @if ($milestoneDays !== null)
                start: @json($milestoneDays['start']),
                end: @json($milestoneDays['end']),
                @endif
            @elseif (dtHelper()->isValidDateString($mlst->dateToFinish))
                start: new Date({{ format($mlst->dateToFinish)->jsTimestamp() }}),
                end: new Date({{ format(dtHelper()->parseDbDateTime($mlst->dateToFinish)->addHour(1))->jsTimestamp() }}),
            @elseif (dtHelper()->isValidDateString($mlst->editFrom))
                start: new Date({{ format($mlst->editFrom)->jsTimestamp() }}),
                end: new Date({{ format($mlst->editTo)->jsTimestamp() }}),
            @endif


            enitityId: {{ $mlst->id }},
            @if ($mlst->type == 'milestone')
            url: '#/tickets/editMilestone/{{ $mlst->id }}',
            color: '{{ $color }}',
            enitityType: "milestone",
            allDay: true,
            @else
            url: '#/tickets/showTicket/{{ $mlst->id }}',
            color: '{{ $color }}',
            enitityType: "ticket",
            allDay: false,
            @endif

        },
        @endforeach
    ];



    // The dates to save after a drag or resize. A milestone is an all-day event, which ends on
    // the day after its last day, but Leantime saves the last day itself. To-dos save as before.
    function ticketDateValues(fcEvent) {
        if (!fcEvent.allDay || fcEvent.extendedProps.enitityType !== 'milestone') {
            return { editFrom: fcEvent.startStr, editTo: fcEvent.endStr };
        }

        let lastDay = fcEvent.startStr;
        if (fcEvent.endStr) {
            const end = new Date(fcEvent.endStr + 'T00:00:00Z');
            end.setUTCDate(end.getUTCDate() - 1);
            lastDay = end.toISOString().slice(0, 10);
        }

        return { editFrom: fcEvent.startStr, editTo: lastDay };
    }

    document.addEventListener('DOMContentLoaded', function() {
        const heightWindow = jQuery("body").height() - 190;

        const calendarEl = document.getElementById('calendar');

        const calendar = new FullCalendar.Calendar(calendarEl, {
                timeZone: leantime.i18n.__("usersettings.timezone"),
                height:heightWindow,
                initialView: leantime.calendarController.viewForScreen('{{ $projectCalendarView }}'),
                events: events,
                editable: true,
                headerToolbar: false,
                dayHeaderFormat: leantime.dateHelper.getFormatFromSettings("dateformat", "luxon"),
                eventTimeFormat: leantime.dateHelper.getFormatFromSettings("timeformat", "luxon"),
                slotLabelFormat: leantime.dateHelper.getFormatFromSettings("timeformat", "luxon"),
                views: {
                    timeGridDay: {

                    },
                    timeGridWeek: {

                    },
                    dayGridMonth: {
                        dayHeaderFormat: { weekday: 'short' },
                    },
                    multiMonthYear: {
                        multiMonthTitleFormat: { month: 'long', year: 'numeric' },
                        dayHeaderFormat: { weekday: 'short' },
                    },
                    listWeek: {
                        listDayFormat: {weekday: 'long'},
                        listDaySideFormat: leantime.dateHelper.getFormatFromSettings("dateformat", "luxon"),
                    }
                },
                nowIndicator: true,
                bootstrapFontAwesome: {
                    close: 'fa-times',
                    prev: 'fa-chevron-left',
                    next: 'fa-chevron-right',
                    prevYear: 'fa-angle-double-left',
                    nextYear: 'fa-angle-double-right'
                },
                eventDrop: function (event) {

                    leantime.rpc('Tickets.Tickets.patchTicket', {
                        id: event.event.extendedProps.enitityId,
                        values: ticketDateValues(event.event)
                    }).catch(function (error) {
                        jQuery.growl({ message: (error && error.message) ? error.message : leantime.i18n.__("short_notifications.not_saved"), style: "error" });
                        event.revert();
                        console.error('Could not update ticket dates', error);
                    });
                },
                eventResize: function (event) {

                    leantime.rpc('Tickets.Tickets.patchTicket', {
                        id: event.event.extendedProps.enitityId,
                        values: ticketDateValues(event.event)
                    }).catch(function (error) {
                        jQuery.growl({ message: (error && error.message) ? error.message : leantime.i18n.__("short_notifications.not_saved"), style: "error" });
                        event.revert();
                        console.error('Could not update ticket dates', error);
                    })

                },
                eventMouseEnter: function() {
                }
            }
        );
        calendar.setOption('locale', leantime.i18n.__("language.code"));
        calendar.render();
        leantime.calendarController.followScreenWidth(calendar, function () { return jQuery("#my-select").val(); });
        calendar.scrollToTime( 100 );
        jQuery("#calendarTitle h2").text(calendar.getCurrentData().viewTitle);

        jQuery('.fc-prev-button').click(function() {
            calendar.prev();
            calendar.getCurrentData()
            jQuery("#calendarTitle h2").text(calendar.getCurrentData().viewTitle);
        });
        jQuery('.fc-next-button').click(function() {
            calendar.next();
            jQuery("#calendarTitle h2").text(calendar.getCurrentData().viewTitle);
        });
        jQuery('.fc-today-button').click(function() {
            calendar.today();
            jQuery("#calendarTitle h2").text(calendar.getCurrentData().viewTitle);
        });
        jQuery("#my-select").on("change", function(e){

            calendar.changeView(leantime.calendarController.viewForScreen(jQuery("#my-select option:selected").val()));
            jQuery("#calendarTitle h2").text(calendar.getCurrentData().viewTitle);

            leantime.rpc('Api.Api.setSubmenuState', {
                submenu: "myProjectCalendarView",
                state: jQuery("#my-select option:selected").val()
            }).catch(function (e) { console.error('Could not update submenu state', e); });

        });
    });


</script>
@endpush @endonce

@endsection
