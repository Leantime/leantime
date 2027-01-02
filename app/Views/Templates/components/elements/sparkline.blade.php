{{--
    elements.sparkline — a small trend line without axes: which way a number has been going.
    It draws the numbers it is given; the caller decides which ones and in which order.

    Props:
      values  array   The numbers, oldest first. Fewer than two numbers draw nothing.
      label   string  REQUIRED. What the line shows, for screen readers ("Hours, last 12 weeks").
                      The first and last number are added to it.
      gaps    bool    What a null (or anything that isn't a number) means. false (default): it is
                      left out. true: a missing period. It keeps its place, the line breaks there,
                      and a number alone between two breaks is a dot.
      invert  bool    Draw lower numbers higher, for a rank, where 1 is best (default false).
      width   int     Width in px (default 80).
      height  int     Height in px (default 20).

    The newest number has a dot. Never the only place a number is shown: put the value next to it.
--}}
@props([
    'values' => [],
    'label',
    'gaps' => false,
    'invert' => false,
    'width' => 80,
    'height' => 20,
])

@php
    $slots = array_map(fn ($value) => is_numeric($value) ? (float) $value : null, array_values($values));
    $numbers = array_values(array_filter($slots, fn ($value) => $value !== null));
    $drawn = count($numbers) >= 2;

    // The line in pieces: one, or one more per break.
    $pieces = [[]];
    if ($drawn) {
        $slots = $gaps ? $slots : $numbers;
        $padding = 2;
        $lowest = min($numbers);
        $range = max($numbers) - $lowest;
        $step = ($width - 2 * $padding) / (count($slots) - 1);

        foreach ($slots as $index => $value) {
            if ($value === null) {
                $pieces[] = [];

                continue;
            }
            // A number that never changes is a line through the middle.
            $share = $range > 0 ? ($value - $lowest) / $range : 0.5;
            $pieces[array_key_last($pieces)][] = [
                round($padding + $index * $step, 1),
                round($padding + ($invert ? $share : 1 - $share) * ($height - 2 * $padding), 1),
            ];
        }
        $pieces = array_values(array_filter($pieces));
    }

    $format = fn (float $value): string => \Leantime\Core\Support\Format::number($value, 2);
@endphp

@if ($drawn)
    <svg {{ $attributes->merge(['class' => 'lt-sparkline']) }}
         width="{{ $width }}" height="{{ $height }}" viewBox="0 0 {{ $width }} {{ $height }}"
         role="img" aria-label="{{ sprintf(__('label.sparkline_from_to'), $label, $format($numbers[0]), $format(end($numbers))) }}">
        @foreach ($pieces as $piece)
            @if (count($piece) > 1)
                <polyline points="{{ implode(' ', array_map(fn ($point) => implode(',', $point), $piece)) }}"
                          fill="none" stroke="var(--accent1-text, var(--accent1))" stroke-width="1.5"
                          stroke-linejoin="round" stroke-linecap="round" />
            @elseif (! $loop->last)
                <circle cx="{{ $piece[0][0] }}" cy="{{ $piece[0][1] }}" r="1.5" fill="var(--accent1-text, var(--accent1))" />
            @endif
        @endforeach
        @php $newest = array_slice(end($pieces), -1)[0]; @endphp
        <circle cx="{{ $newest[0] }}" cy="{{ $newest[1] }}" r="2" fill="var(--accent1-text, var(--accent1))" />
    </svg>
@endif
