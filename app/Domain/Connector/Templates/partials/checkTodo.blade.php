{{--
    One to-do in a check step preview: status dot in the status's colour, title, and status,
    person and effort. A subtask says which to-do it goes under, the way Leantime shows it there.
--}}
@php
    $meta = array_filter([
        $todo['status'],
        $todo['person'],
        $todo['effort'] !== '' ? sprintf(__('text.import_ready_effort'), $todo['effort']) : '',
    ]);
@endphp
@if ($todo['subtask'])
    <x-global::elements.list-item icon="fa-solid fa-sitemap" class="lt-import-subtask">
        <x-slot:title>
            {{ $todo['title'] }} <x-global::elements.badge tone="muted">{{ __('label.import_subtask') }}</x-global::elements.badge>
        </x-slot:title>
        {{ implode(' · ', array_filter([$todo['parent'] !== '' ? sprintf(__('text.import_ready_subtask_of'), $todo['parent']) : '', $todo['person']])) }}
    </x-global::elements.list-item>
@else
    <x-global::elements.list-item :title="$todo['title']">
        <x-slot:leading>
            <x-global::elements.status-dot :colorClass="$todo['statusClass']" />
        </x-slot:leading>
        {{ implode(' · ', $meta) }}
    </x-global::elements.list-item>
@endif
