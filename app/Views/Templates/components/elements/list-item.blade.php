{{--
    elements.list-item — one row of a list: leading icon (or avatar), title, a muted meta line,
    and trailing badges / numbers / actions.

    Put the rows in `<ul class="lt-list">`; rows after the first get a hairline divider.
    Title 14 / semibold, meta 12px muted (type rule in COMPONENTS.md).

    Props:
      title   string  Row title (escaped). For markup use the `title` slot.
      href    string  Makes the title a link. Extra link attributes (class="milestoneModal") go in `linkClass`.
      linkClass string Classes for the title link (modal openers etc.).
      icon    string  Font Awesome classes for the leading icon.
      tone    string  Icon colour: 'default' | 'accent' | 'success' | 'warning' | 'danger' | 'info' | 'muted'.
      as      string  Root tag, 'li' (default) or 'div'.

    Opt-in variants (leave them out and the row renders as before):
      lead         string  'tile': the icon sits in a 32px rounded square tinted with its tone (settings
                           menus and rows: Modules, Integrations). A tile row without an icon shows an
                           empty neutral tile, so rows still line up.
      current      bool    "You are here": the row of the page or section that is open. Tinted with the
                           accent and the title in the accent colour; a title link gets aria-current="page",
                           a row without a link gets aria-current="true".
      edge         string  'status': a 3px coloured edge on the left in a status colour (Statuses).
      statusClass  string  The status colour class for the edge (`label-info`, `label-purple` …), the same
                           value BoardColumnHeader takes. Without it the edge is grey.

    Slots:
      title     Title with markup.
      default   The meta line under the title (dates, owner, "overdue since …").
      leading   Replaces the icon: an avatar, a status dot, a checkbox.
      trailing  Right side: badges, a number, a ⋮ menu.

    Anything else (id, data-*, hx-*, extra classes) passes through to the row.
--}}
@props([
    'title' => null,
    'href' => null,
    'linkClass' => '',
    'icon' => null,
    'tone' => 'default',
    'as' => 'li',
    'lead' => null,
    'current' => false,
    'edge' => null,
    'statusClass' => null,
])

@php
    $as = $as === 'div' ? 'div' : 'li';
    $tones = ['default', 'accent', 'success', 'warning', 'danger', 'info', 'muted'];
    $tone = in_array($tone, $tones, true) ? $tone : 'default';
    $titleContent = isset($title) && $title instanceof \Illuminate\View\ComponentSlot ? $title : e($title ?? '');
    $hasMeta = trim((string) $slot) !== '';
    $isTile = $lead === 'tile';
    $hasEdge = $edge === 'status';
    $tileClass = $isTile ? ' lt-list-item-tile' : '';
    $currentAttribute = $current ? ' aria-current="page"' : '';
    // The edge borrows the board columns' status colour map (`title-border-label-*` sets --status-color).
    $edgeMarkup = $hasEdge
        ? '<span class="lt-list-item-edge'.($statusClass ? ' title-border-'.e($statusClass) : '').'" aria-hidden="true"></span>'
        : '';
@endphp

<{{ $as }} {{ $attributes->class([
    'lt-list-item',
    'lt-list-item--tile' => $isTile,
    'lt-list-item--current' => $current,
    'lt-list-item--edge' => $hasEdge,
])->merge($current && ! $href ? ['aria-current' => 'true'] : []) }}>{!! $edgeMarkup !!}
    @isset($leading)
        <div class="lt-list-item-lead{{ $tileClass }}">{{ $leading }}</div>
    @elseif ($icon)
        <div class="lt-list-item-lead{{ $tileClass }} lt-list-item-icon--{{ $tone }}"><i class="{{ $icon }}" aria-hidden="true"></i></div>
    @elseif ($isTile)
        <div class="lt-list-item-lead lt-list-item-tile lt-list-item-icon--{{ $tone }}" aria-hidden="true"></div>
    @endisset

    <div class="lt-list-item-main">
        <div class="lt-list-item-title">
            @if ($href)
                <a href="{{ $href }}" @if ($linkClass) class="{{ $linkClass }}" @endif{!! $currentAttribute !!}>{!! $titleContent !!}</a>
            @else
                {!! $titleContent !!}
            @endif
        </div>
        @if ($hasMeta)
            <div class="lt-list-item-meta">{{ $slot }}</div>
        @endif
    </div>

    @isset($trailing)
        <div class="lt-list-item-trail">{{ $trailing }}</div>
    @endisset
</{{ $as }}>
