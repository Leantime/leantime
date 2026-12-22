{{--
    settings.section — one group of settings on a settings page, as a card: a title with an optional icon,
    one line of help, the rows, and the group's own Save in the footer.

    Made from elements.card + elements.section-header + a `ul.lt-list` of settings.row. No look of its own.
    Settings pages save with a button, not on change, so a section that has a form puts its Save in the
    `footer` slot, where it always shows in the same place.

    Props:
      title        string  The section title (escaped). For markup use the `title` slot.
      icon         string  Font Awesome classes for an icon before the title, e.g. 'fa fa-users'.
      description  string  One muted line under the title.
      count        int     Optional number shown as a badge on the title row ("Columns  6").
      as           string  Heading tag for the title, default 'h3'; 'h2'-'h6' to fit the page outline.
      list         bool    Default true: the slot is settings.row items inside `ul.lt-list`. false: the
                           slot goes in as it is (an editor, a paragraph, a field that isn't a row).

    Slots:
      default  The rows (settings.row), or any content with list=false.
      title    The title when it needs markup.
      actions  Extra items on the title row (a button, a menu), after the count.
      footer   The section's Save (and Cancel), or a quiet note.

    Anything else (id, data-*, extra classes) passes through to the card.
--}}
@props([
    'title' => null,
    'icon' => null,
    'description' => null,
    'count' => null,
    'as' => 'h3',
    'list' => true,
])

@php
    $titleContent = isset($title) && $title instanceof \Illuminate\View\ComponentSlot ? $title : e($title ?? '');
    $hasHeaderActions = $count !== null || isset($actions);
@endphp

<x-global::elements.card {{ $attributes->class(['lt-settings-section']) }}>
    @if (trim((string) $titleContent) !== '')
        <x-global::elements.section-header :icon="$icon" :description="$description" :as="$as">
            {!! $titleContent !!}
            @if ($hasHeaderActions)
                <x-slot:actions>
                    @if ($count !== null)
                        <x-global::elements.badge count>{{ $count }}</x-global::elements.badge>
                    @endif
                    {{ $actions ?? '' }}
                </x-slot:actions>
            @endif
        </x-global::elements.section-header>
    @endif

    @if ($list)
        <ul class="lt-list lt-settings-section-list">
            {{ $slot }}
        </ul>
    @else
        {{ $slot }}
    @endif

    @isset($footer)
        <x-slot:footer>{{ $footer }}</x-slot:footer>
    @endisset
</x-global::elements.card>
