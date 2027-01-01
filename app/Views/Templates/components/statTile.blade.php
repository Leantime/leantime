{{--
    One KPI stat tile — THE shared tile, value-first (design call 2026-09-07).

    Replaces the three implementations that had drifted apart: the report deck's
    `.rd-kcell`, the core reports' `.reportStatTile`, and Resource Allocation's
    `.ra-scell`. Use it anywhere a "big number + caption" belongs.

    Props:
      value  mixed   REQUIRED. The number (or short string) that reads first.
      label  string  REQUIRED. The quiet caption beneath it.
      unit   string  Optional trailing subscript on the value — a denominator
                     ("/6"), a unit ("h"), or a qualifier ("planned").
      delta  array   Optional period-over-period change, rendered as a colored
                     pill inline with the value:
                       ['value' => float,          // signed change
                        'goodWhenUp' => bool|null, // null = no good/bad meaning
                        'label' => string|null]    // e.g. "vs. prior period"
      tone   string  'default' | 'risk' or 'danger' (red value) | 'warning' | 'success'.
      icon   string  Optional Font Awesome classes shown before the label.
      sub    mixed   Optional detail line(s) under the label — a string, or an
                     array of strings for a second, smaller line ("of 40h/wk",
                     "0h of 4200h over 105 weeks").
                     ESCAPED by default, so it is safe to pass user-derived text.
                     To include markup (e.g. a `<span class="risk">` emphasis),
                     pass an `\Illuminate\Support\HtmlString` and escape the
                     interpolated parts yourself — Blade renders Htmlable values
                     through as-is.
      subTone string 'default' | 'risk' (ambers the sub-line, e.g. "2h over plan").
      muted  bool    Empty/unset state: dims the value and sub-line so a tile
                     with no data reads as absent rather than as a real zero.

      as     string  'div' (default) or 'button', for a tile that opens something: the
                     whole tile is one real button, so Enter and Space work. The caller
                     sets what it does and its state (aria-expanded, aria-controls).
                     A button can't hold a list or a link, so keep the slot to text.
      labelFirst bool The label is the tile's name and reads before the value.
      selected bool  The open tile in a set: outlined. Set aria-expanded or
                     aria-pressed too, an outline says nothing to a screen reader.

    Anything else (id, tabindex, data-*, extra classes) passes through to the
    tile element, so drill-down behavior can be attached with `class="has-detail"`.
--}}
@props([
    'value',
    'label',
    'unit' => null,
    'delta' => null,
    'tone' => 'default',
    'icon' => null,
    'sub' => null,
    'subTone' => 'default',
    'muted' => false,
    'as' => 'div',
    'labelFirst' => false,
    'selected' => false,
])

@php
    $deltaValue = $delta['value'] ?? null;
    $goodWhenUp = $delta['goodWhenUp'] ?? null;

    // Direction drives the arrow; good/bad drives the color. They are separate:
    // "overdue went up" is an increase AND bad, so an up arrow on a red pill.
    if ($deltaValue === null || (float) $deltaValue == 0.0) {
        $deltaTone = 'flat';
    } elseif ($goodWhenUp === null) {
        $deltaTone = 'flat';
    } else {
        $deltaTone = (((float) $deltaValue > 0) === (bool) $goodWhenUp) ? 'up' : 'down';
    }

    $deltaArrow = $deltaValue === null || (float) $deltaValue == 0.0
        ? null
        : ((float) $deltaValue > 0 ? 'fa-caret-up' : 'fa-caret-down');

    // A single sub-line and a list of them are the same thing to the markup.
    // Compare against null/'' explicitly rather than a truthiness filter: an
    // HtmlString is an object and must survive, and a legitimate "0" must too.
    $subLines = $sub === null
        ? []
        : (is_array($sub)
            ? array_values(array_filter($sub, fn ($l) => $l !== null && $l !== ''))
            : [$sub]);

    // 'danger' is the same as 'risk' (red value); warning / success colour the value too.
    $toneClass = match ($tone) {
        'risk', 'danger' => ' risk',
        'warning' => ' tone-warning',
        'success' => ' tone-success',
        default => '',
    };
    $tileClasses = 'lt-stat'
        .$toneClass
        .($muted ? ' is-muted' : '')
        .($labelFirst ? ' label-first' : '')
        .($selected ? ' is-selected' : '');
    $isButton = $as === 'button';
    $part = $isButton ? 'span' : 'div';
@endphp

<{{ $isButton ? 'button' : 'div' }} {{ $attributes->merge(['class' => $tileClasses] + ($isButton ? ['type' => 'button'] : [])) }}>
    @if ($labelFirst)
        <{{ $part }} class="lt-stat-label">
            @if ($icon)<i class="fa {{ $icon }}" aria-hidden="true"></i>@endif
            <span>{{ $label }}</span>
        </{{ $part }}>
    @endif
    <{{ $part }} class="lt-stat-value">
        <span>{{ $value }}</span>
        @if ($unit !== null && $unit !== '')
            <span class="lt-stat-unit">{{ $unit }}</span>
        @endif

        @if ($deltaValue !== null)
            <span class="lt-stat-delta {{ $deltaTone }}"
                  @if (! empty($delta['label'])) data-tippy-content="{{ $delta['label'] }}" @endif>
                @if ($deltaArrow)<i class="fa {{ $deltaArrow }}" aria-hidden="true"></i>@endif
                @if ((float) $deltaValue == 0.0)
                    ±0
                @else
                    {{ (float) $deltaValue > 0 ? '+' : '−' }}{{ \Leantime\Core\Support\Format::number(abs((float) $deltaValue), 1) }}
                @endif
                {{-- The colour and the tooltip, in words. A tooltip that already has the number
                     ("+3 vs prior period") gives the words only. --}}
                @php
                    $deltaHint = trim((string) preg_replace('/\s*[+\-−]\d[\d.,]*\s*/u', ' ', (string) ($delta['label'] ?? '')));
                    $deltaWords = array_filter([
                        ['up' => __('label.change_better'), 'down' => __('label.change_worse')][$deltaTone] ?? '',
                        $deltaHint,
                    ]);
                @endphp
                @if ($deltaWords !== [])
                    <span class="sr-only">({{ implode(', ', $deltaWords) }})</span>
                @endif
            </span>
        @endif
    </{{ $part }}>

    @unless ($labelFirst)
    <{{ $part }} class="lt-stat-label">
        @if ($icon)<i class="fa {{ $icon }}" aria-hidden="true"></i>@endif
        <span>{{ $label }}</span>
    </{{ $part }}>
    @endunless

    @foreach ($subLines as $subIndex => $subLine)
        {{-- {{ }} not {!! !!}: escapes plain strings, and Blade passes Htmlable
             values (HtmlString) through untouched — so a caller opts into markup
             explicitly for one value instead of the prop being unescaped for
             everyone. --}}
        <{{ $part }} class="lt-stat-sub @if ($subIndex > 0) lt-stat-sub-more @endif @if ($subTone === 'risk' && $subIndex === 0) risk @endif">{{ $subLine }}</{{ $part }}>
    @endforeach

    {{ $slot }}
</{{ $isButton ? 'button' : 'div' }}>
