{{--
    A date and its optional time in the to-do window. The time shows once there is a date with a time;
    the clock button adds one. Both fields are saved together (todoWindow.js, [data-todo-date]).
--}}
@php
    $range ??= null;
@endphp
<span class="lt-todo-date" data-todo-date="{{ $name }}">
    <x-global::forms.date-picker :name="$name" :id="$id" :value="$date" :range="$range" rangeGroup="todo-planned" width="auto" size="10"
        :placeholder="__('todo_window.pick_date')" />
    <x-global::forms.button icon="fa-regular fa-clock" contentRole="ghost" scale="s" :ariaLabel="__('todo_window.add_time').': '.$label" data-todo-add-time :hidden="$date === '' || $time !== ''" />
    <x-global::forms.text-input type="time" class="timepicker" :name="$timeName" :id="$timeId" autocomplete="off" :value="$time" :aria-label="__('label.time').': '.$label" :hidden="$time === ''" />
</span>
