{{--
    Done: the to-dos imported without a value the person skipped on the check step ("Skip for
    now"), each with what it still needs. The title opens the to-do.
--}}
@php
    $skippedTodos = $importResult?->skipped ?? [];
@endphp
@if ($skippedTodos !== [])
    <x-global::elements.section-header as="h4" :description="__('text.import_skipped')">{{ __('headlines.import_skipped') }}</x-global::elements.section-header>
    <x-global::elements.card>
        <ul class="lt-list">
            @foreach ($skippedTodos as $todo)
                <x-global::elements.list-item icon="fa-solid fa-list-check" :title="$todo['headline']" :href="BASE_URL.'#/tickets/showTicket/'.$todo['id'].($todo['projectId'] > 0 ? '?projectId='.$todo['projectId'] : '')">
                    {{ implode(' · ', array_map(fn ($field) => __('text.import_skipped_'.$field), $todo['fields'])) }}
                </x-global::elements.list-item>
            @endforeach
        </ul>
    </x-global::elements.card>
@endif
