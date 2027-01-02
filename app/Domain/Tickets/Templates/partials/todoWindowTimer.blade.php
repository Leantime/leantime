{{--
    Start / stop timer in the to-do window's title band. Same requests and refresh events as
    tickets::partials.timerButton, shown as a round play or stop button; its tooltip says what it does.
--}}
@props([
    'parentTicketId' => false,
    'onTheClock' => false,
])

<div class="timerContainer lt-todo-timer"
    data-todo-section="timer"
    hx-get="{{ BASE_URL }}/tickets/timerButton/get-status-window/{{ $parentTicketId }}"
    hx-trigger="{{ \Leantime\Domain\Timesheets\Events\TimerStarted::CLIENT_EVENT }} from:body, {{ \Leantime\Domain\Timesheets\Events\TimerStopped::CLIENT_EVENT }} from:body, {{ \Leantime\Core\Events\Htmx\HtmxUiEvents::TimerRefresh->value }} from:body"
    hx-swap="outerHTML">
    @if ($onTheClock === false)
        <x-global::forms.button inputType="button" contentRole="primary" icon="fa fa-play" :ariaLabel="__('links.start_work')" data-lt-permitted
            data-lt-refresh-container
            hx-patch="{{ BASE_URL }}/hx/timesheets/stopwatch/start-timer/"
            hx-target="#timerHeadMenu"
            hx-swap="outerHTML"
            :hx-vals="json_encode(['ticketId' => $parentTicketId, 'action' => 'start'])" />
    @elseif ((string) $onTheClock['id'] === (string) $parentTicketId)
        <x-global::forms.button inputType="button" contentRole="primary" icon="fa fa-stop" data-lt-permitted
            :ariaLabel="strip_tags(sprintf(__('links.stop_work_started_at'), dtHelper()->userNow()->setTimestamp((int) $onTheClock['since'])->format(__('language.timeformat'))))"
            data-lt-refresh-container
            hx-patch="{{ BASE_URL }}/hx/timesheets/stopwatch/stop-timer/"
            hx-target="#timerHeadMenu"
            hx-swap="outerHTML"
            :hx-vals="json_encode(['ticketId' => $parentTicketId, 'action' => 'stop'])" />
    @else
        <span class="working">{{ __('text.timer_set_other_todo') }}</span>
    @endif
</div>
