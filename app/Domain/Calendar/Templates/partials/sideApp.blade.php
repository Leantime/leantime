{{--
    Body of the calendar side app (Hxcontrollers\SideApp): a compact, read-only agenda, started by
    calendarController.js when htmx adds it to the page.
    Variables: $eventSources (FullCalendar event sources), $initialView.
--}}
<div
    class="lt-sideapp-calendar"
    data-initial-view="{{ $initialView }}"
    data-event-sources="{{ json_encode($eventSources) }}"
></div>
