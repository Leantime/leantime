@props([
    'includeTitle' => true,
    'calendar' => [],
])

@dispatchEvent('beforeCalendar')


<x-global::actions.dropdown variant="filter" menu-class="pull-right" class="clear minCalendar" style="position:absolute; top:10px; right:35px;" :ariaLabel="__('text.calendar_view')">
    <x-slot:trigger class="btn-link btn-round-icon f-right" data-tippy-content="{{ __('text.calendar_view') }}"><i class="fa-solid fa-calendar-week"></i></x-slot:trigger>
    <li>
        <a class="fc-agendaDay-button fc-button fc-state-default fc-corner-right calendarViewSelect" href="javascript:void(0);"
           data-value="multiMonthOneMonth"
           @if($tpl->getToggleState("dashboardCalendarView") == 'multiMonthOneMonth') selected='selected' @endif>{{ __('buttons.month', 'Month') }}</a>
    </li>
    <li>
        <a class="fc-timeGridWeek-button fc-button fc-state-default fc-corner-right calendarViewSelect" href="javascript:void(0);"
           data-value="timeGridWeek" @if($tpl->getToggleState("dashboardCalendarView") == 'timeGridWeek') selected='selected' @endif>{{ __('buttons.week', 'Week') }}</a>
    </li>
    <li>
        <a class="fc-agendaWeek-button fc-button fc-state-default calendarViewSelect" href="javascript:void(0);"
           data-value="timeGridDay" @if($tpl->getToggleState("dashboardCalendarView") == 'timeGridDay' || empty($tpl->getToggleState("dashboardCalendarView")) ) selected='selected' @endif>{{ __('buttons.day', 'Day') }}</a>
    </li>
    <li><a class="fc-agendaWeek-button fc-button fc-state-default calendarViewSelect" href="javascript:void(0);"
           data-value="listWeek" @if($tpl->getToggleState("dashboardCalendarView") == 'listWeek') selected='selected' @endif>{{ __('label.list', 'List') }}</a></li>
    <li class="divider"></li>
    {{-- Per-user preference: hide To-Dos in a done status (#3236). Re-renders this widget. --}}
    <li>
        <a href="javascript:void(0);"
           hx-post="{{ BASE_URL }}/widgets/calendar/toggleDone"
           hx-target="#calendar"
           hx-swap="innerHTML">
            @if ($hideDoneTickets ?? false)
                <i class="fa-regular fa-eye"></i> {{ __('text.show_done_todos') }}
            @else
                <i class="fa-regular fa-eye-slash"></i> {{ __('text.hide_done_todos') }}
            @endif
        </a>
    </li>

</x-global::actions.dropdown>

<div class="tw-h-full minCalendar">
    {{-- A to-do changed somewhere on the page (My To-Dos, a dialog): show its new dates here too. --}}
    <div hx-get="{{ BASE_URL }}/widgets/calendar/get"
         hx-trigger="{{ \Leantime\Domain\Tickets\Events\TicketCreated::CLIENT_EVENT }} from:body, {{ \Leantime\Domain\Tickets\Events\TicketUpdated::CLIENT_EVENT }} from:body, {{ \Leantime\Domain\Tickets\Events\TicketDeleted::CLIENT_EVENT }} from:body"
         hx-target="#calendar"
         hx-swap="innerHTML"></div>
    <div class="clear"></div>
    <div class="fc-toolbar tw-z-10">
        <div class="fc-left tw-flex">
            <div class="day-selector tw-w-full tw-flex tw-gap-2 tw-mb-4 tw-justify-between"
                 @php
                     $currentView = $tpl->getToggleState("dashboardCalendarView") ?: 'timeGridDay';
                 @endphp
                 @if ($currentView !== 'timeGridDay') style="display:none" @endif>
                @php
                    $today = dtHelper()->userNow();
                    $startOfWeek = dtHelper()->userNow()->startOf("week");
                    $week = [];
                    for($i = 0; $i < 7; $i++) {
                        $date = $startOfWeek->modify("+$i days");
                        $week[] = $date;
                    }
                @endphp
                @foreach($week as $day)
                    {{-- raw-html: a day in the week strip, two lines in a square; used only here --}}
                    <button class="day-button tw-rounded-md tw-w-12 tw-h-12 tw-flex tw-flex-col tw-items-center tw-justify-center tw-text-sm {{ $day->format('Y-m-d') === $today->format('Y-m-d') ? 'today active' : '' }}" data-date="{{ $day->format('Y-m-d') }}">
                        <span class="tw-text-xs">{{ $day->format('D') }}</span>
                        <span class="tw-font-medium">{{ $day->format('d') }}</span>
                    </button>
                @endforeach
            </div>
        </div>
        <div class="clear"></div>
    </div>
    <div class="clear"></div>
    <div class="minCalendarWrapper">
    </div>
</div>

<script>

        var eventSources = [];

        var events = {events: [
            @foreach ($calendar as $event)
            {

                title: {!! json_encode($event['title']) !!},

                start: new Date({{ format($event['dateFrom'])->jsTimestamp() }}),
                @if (isset($event['dateTo']))
                    end: new Date({{ format($event['dateTo'])->jsTimestamp() }}),
                @endif
                @if ((isset($event['allDay']) && $event['allDay'] === true))
                    allDay: true,
                @else
                    allDay: false,
                @endif
                enitityId: {{ $event['id'] }},
                dateContext: '{{ $event['dateContext'] ?? '' }}',
                @if (isset($event['eventType']) && $event['eventType'] == 'calendar')
                    url: '#/calendar/editEvent/{{ $event['id'] }}',
                    backgroundColor: '{{ $event['backgroundColor'] ?? "var(--accent2)" }}',
                    borderColor: '{{ $event['borderColor'] ?? "var(--accent2)" }}',
                    enitityType: "event",
                @else
                    url: '#/tickets/showTicket/{{ $event['id'] }}?projectId={{ $event['projectId'] }}',
                    backgroundColor: '{{ $event['backgroundColor'] ?? "var(--accent2)" }}',
                    borderColor: '{{ $event['borderColor'] ?? "var(--accent2)" }}',
                    enitityType: "ticket",
                    projectName: {!! json_encode($event['projectName'] ?? '') !!},
                @endif
            },
         @endforeach
        ]};

        eventSources.push(events);

        <?php
        $externalCalendars = $externalCalendars ?? [];

        foreach ($externalCalendars as $externalCalendar) { ?>
            eventSources.push(
                {
                    url: '<?= BASE_URL ?>/calendar/externalCal/<?= $externalCalendar['id'] ?>',
                    format: 'ics',
                    color: '<?= $externalCalendar['colorClass'] ?>',
                    editable: false,
                }
            );
        <?php } ?>

        var initialView =   '{{ $tpl->getToggleState("dashboardCalendarView") ? $tpl->getToggleState("dashboardCalendarView") : "timeGridDay" }}';
        // ready: My Work loads this widget early, maybe before the calendar's own script is there.
        jQuery(document).ready(function () {
            leantime.calendarController.initWidgetCalendar(".minCalendarWrapper", initialView);
        });



    @dispatchEvent('scripts.beforeClose')

</script>
