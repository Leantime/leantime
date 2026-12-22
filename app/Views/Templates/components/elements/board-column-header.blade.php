{{--
    elements.board-column-header — the title bar on top of a board column: a To-Do kanban status,
    an idea board column, a Blueprint box.

    An `h4.widgettitle.title-primary.board-column-header` bar (kanban.css): a raised card with the
    Logic Model columns' shadow and a faint tint of the status colour fading to white. The kanban
    scripts read the count by its class (`.widgettitle .count`) and the tour points at the menu in
    it, so the class names are part of the contract.

    Props:
      icon         string    Font Awesome classes for a leading icon, e.g. 'fas fa-lock'.
      count        int|null  Number shown before the title (kanban columns; their script rewrites it).
      statusClass  string    The column's status colour class (`label-info`, `label-purple` …): the
                             tint, a coloured bottom rule, and the count in that colour's readable
                             text shade (--color-text-*).
      align        string    'start' (default) or 'center' (Blueprint section and label rows).
      column       string    The column's key on its board (a status id, a day). With `focusable`,
                             the column can be highlighted (see below).
      focusable    bool      Column focus: clicking the header (anywhere but its menu), or Enter /
                             Space on the title, highlights
                             the column, its header and every body marked `data-lt-column="{key}"`
                             on the same board (`data-lt-board="{id}"` on a wrapper), swimlanes
                             included; clicking it again clears it. Remembered per browser tab and
                             board (core/boardFocus.js). A board can set a column focused on first
                             load with `data-lt-board-focus="{key}"` (the Weekly Planner: today).
      focused      bool      Render this column focused (no flash before the script runs).

    Slots:
      default  The title. Markup is allowed (translations with markup, `&nbsp;` for an empty bar).
      actions  The column's menu or edit link, floated right.

    Anything else (id, data-*, extra classes) passes through to the heading.
--}}
@props([
    'icon' => null,
    'count' => null,
    'statusClass' => null,
    'align' => 'start',
    'column' => null,
    'focusable' => false,
    'focused' => false,
])

@php
    $isFocusable = $focusable && $column !== null && $column !== '';
@endphp

<h4 {{ $attributes->class([
    'widgettitle',
    'title-primary',
    'board-column-header',
    'center' => $align === 'center',
    'title-border-'.$statusClass => (bool) $statusClass,
    'lt-column-focused' => $isFocusable && $focused,
])->merge($isFocusable ? ['data-lt-column' => $column] : []) }}>
    @isset($actions)
        {{ $actions }}
    @endisset
    @if ($count !== null)
        <strong class="count">{{ $count }}</strong>
    @endif
    @if ($icon)
        <i class="{{ $icon }}" aria-hidden="true"></i>
    @endif
    @if ($isFocusable)
        <span class="lt-column-focus" role="button" tabindex="0" aria-pressed="{{ $focused ? 'true' : 'false' }}" data-tippy-content="{{ __('label.highlight_column') }}">{{ $slot }}<span class="sr-only">, {{ __('label.highlight_column') }}</span></span>
    @else
        {{ $slot }}
    @endif
</h4>
