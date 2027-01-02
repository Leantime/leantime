{{--
    Hours in the to-do window's Details box: planned and left (both editable), logged time, and two
    parts that open under the row: the hours per day (the caret), and the form to add hours.
--}}
@php
    $hasHours = ! empty($hoursPerDay) || ($subtaskHours['loggedHours'] ?? 0) > 0 || ($subtaskHours['planHours'] ?? 0) > 0;
@endphp
<x-global::elements.list-item lead="tile" icon="fa fa-clock" tone="accent" data-todo-row="hours" data-todo-section="hours" :hidden="! $filled['hours']">
    <x-slot:title>
        <span class="lt-todo-hours-head">
            {{ __('label.hours') }}
            @if ($canLogTime)
                <x-global::forms.button inputType="button" contentRole="link" class="lt-todo-link" leadingVisual="fa-solid fa-plus" aria-expanded="false" aria-controls="todo-time" data-todo-toggle-time>{{ __('todo_window.add_hours') }}</x-global::forms.button>
            @endif
        </span>
    </x-slot:title>
    @if ($canLogTime && $plannedHours > 0)
        <x-global::feedback.progress size="sm" :value="$loggedHours / $plannedHours * 100"
            :label="sprintf(__('setup.count'), $loggedHours, $plannedHours)" />
    @endif
    {{-- Both fields sit inside a translated sentence, so they are rendered first. --}}
    @php
        ob_start();
    @endphp
    <x-global::forms.text-input inputmode="decimal" class="secretInput" name="planHours" id="ticket-plan-hours" data-todo-save-field data-saved-text="planned_hours"
        :value="$plannedHours > 0 ? $ticket->planHours : ''" placeholder="0" :aria-label="strip_tags(__('label.planned_hours'))" />
    @php
        $planField = trim((string) ob_get_clean());
        ob_start();
    @endphp
    <x-global::forms.text-input inputmode="decimal" class="secretInput" name="hourRemaining" data-todo-save-field data-saved-text="remaining_hours"
        :value="$hoursLeft" :placeholder="round((float) ($remainingHours ?? 0), 2)" :aria-label="strip_tags(__('label.estimated_hours_remaining'))" />
    @php
        $leftField = trim((string) ob_get_clean());
    @endphp
    <div class="lt-todo-hours-line">
        <span>{!! $canLogTime
            ? sprintf(e(__('todo_window.hours_line')), e($loggedHours), $planField, $leftField)
            : sprintf(e(__('todo_window.hours_plan')), $planField, $leftField) !!}</span>
        @if ($canLogTime && $hasHours)
            <x-global::forms.button icon="fa fa-caret-down" contentRole="link" class="lt-todo-link" :ariaLabel="__('todo_window.see_hours')" aria-expanded="false" aria-controls="todo-hours" data-todo-toggle-hours />
        @endif
    </div>
    {{-- Logged hours are entries of their own, so with some the row stays. --}}
    @if (! $loggedHours)
        @include('tickets::partials.todoWindowRemove', ['row' => 'hours'])
    @endif
</x-global::elements.list-item>

@if ($canLogTime)
    <li class="lt-todo-time" id="todo-time" data-todo-section="time" data-lt-permitted hidden>
        <form method="post" action="{{ BASE_URL }}/tickets/showTicket/{{ $ticket->id }}" data-todo-post="hours time logged">
            <input type="hidden" name="saveTimes" value="1" />
            <div class="lt-todo-time-row">
                <x-global::forms.field for="timesheetdate" :label="__('label.date')">
                    <x-global::forms.date-picker name="date" id="timesheetdate" :value="$timesheetValues['date']" width="full" />
                </x-global::forms.field>
                <x-global::forms.field for="hours" :label="__('label.hours')">
                    <x-global::forms.text-input id="hours" name="hours" value="" width="full" inputmode="decimal" placeholder="1.5" />
                </x-global::forms.field>
            </div>
            <x-global::forms.field for="kind" :label="__('label.timesheet_kind')">
                <x-global::forms.select enhanced width="full" id="kind" name="kind">
                    @foreach ($kind as $key => $row)
                        <option value="{{ $key }}">{{ strip_tags(__(strtolower($row))) }}</option>
                    @endforeach
                </x-global::forms.select>
            </x-global::forms.field>
            <x-global::forms.field for="todo-time-note" :label="__('todo_window.note')">
                <x-global::forms.textarea rows="1" id="todo-time-note" name="description" :placeholder="__('todo_window.note_placeholder')"></x-global::forms.textarea>
            </x-global::forms.field>
            <div class="lt-todo-text-actions">
                <x-global::forms.button inputType="submit" contentRole="primary">{{ __('todo_window.add_hours') }}</x-global::forms.button>
                <x-global::forms.button inputType="button" contentRole="default" data-todo-toggle-time>{{ __('links.cancel') }}</x-global::forms.button>
            </div>
        </form>
    </li>

    {{-- Always there, also without hours, so that the first ones can be shown in it. --}}
    <li class="lt-todo-time" id="todo-hours" data-todo-section="logged" hidden>
        {{-- Parent + direct subtasks (#1798). Subtask time is logged on the subtask, so no double counting. --}}
        @if (! empty($subtaskHours['subtaskCount']))
            <p class="lt-list-item-meta">
                {{ sprintf(__('label.including_subtasks'), $subtaskHours['subtaskCount']) }}:
                {{ strip_tags(__('label.planned_hours')) }} {{ round($plannedHours + $subtaskHours['planHours'], 2) }},
                {{ strip_tags(__('label.booked_hours')) }} {{ round($loggedHours + $subtaskHours['loggedHours'], 2) }}
            </p>
        @endif

        @if (! empty($hoursPerDay))
            <ul tabindex="0" aria-label="{{ strip_tags(__('label.booked_hours')) }}">
                @foreach ($hoursPerDay as $day)
                    <li><span>{{ $day['date']->formatDateForUser() }}</span> <span>{{ sprintf(__('todo_window.day_hours'), $day['hours']) }}</span></li>
                @endforeach
            </ul>
        @endif
    </li>
@endif
