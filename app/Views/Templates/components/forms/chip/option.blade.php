@props([
    'value',             // the raw value saved when picked (status key, user id, milestone id…)
    'label' => null,     // text shown on the chip after the pick (defaults to the slot's text)
    'colorClass' => '',  // color class of this value: painted on the item and put on the chip when picked
    'color' => '',       // background color of this value (milestones)
    'textColor' => '',   // text color on `color`; empty: picked per hex fill (dark text on light fills, white on dark)
])

{{--
    forms.chip.option — one value of a <x-global::forms.chip>. The slot is the item's content
    (text, or an avatar + name). Extra attributes (id, …) pass through to the <a>.
--}}
@php
    $chipLabel = $label ?? html_entity_decode(trim(strip_tags((string) $slot)), ENT_QUOTES | ENT_HTML5);
    $textColor = $textColor !== '' ? $textColor : (\Leantime\Core\Support\ColorContrast::labelTextColor($color) ?? '');
@endphp
<li class="dropdown-item">
    <a href="javascript:void(0);" {{ $attributes->class($colorClass !== '' ? [$colorClass] : []) }} data-value="{{ $value }}" data-label="{{ $chipLabel }}"@if ($colorClass !== '') data-class="{{ $colorClass }}"@endif @if ($color !== '') data-color="{{ $color }}"@if ($textColor !== '') data-text-color="{{ $textColor }}"@endif style="background-color:{{ $color }};@if ($textColor !== '') color:{{ $textColor }};@endif"@endif>{{ $slot }}</a>
</li>
