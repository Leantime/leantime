{{--
    Body of the calendar side app (Hxcontrollers\SideApp): one day, started by calendarController.js
    when htmx adds it to the page.
    Variables: $eventSources (FullCalendar event sources).
--}}
<div
    class="lt-sideapp-calendar"
    data-event-sources="{{ json_encode($eventSources) }}"
></div>
