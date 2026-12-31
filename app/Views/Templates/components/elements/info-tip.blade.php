{{--
    elements.info-tip — a small (?) button that explains the thing next to it.

    Opens on hover, focus or tap (also on touch screens, where plain data-tippy-content tooltips are
    switched off), and the text is in the page for screen readers (aria-describedby), so the
    explanation never depends on hovering.

    Props:
      text   string  The explanation (escaped).
      label  string  Accessible name of the button; default "More information".

    Slot (optional): words that belong to the tip ("Where's my key?"). They are part of the button, so
    they open it too, and they are its name unless `label` says otherwise.

    Anything else (class, id) passes through to the button.
--}}
@props([
    'text',
    'label' => null,
])

@php
    $descriptionId = 'lt-info-' . bin2hex(random_bytes(4));
    $words = trim((string) $slot);
    // Named here and not by its content: that also holds the explanation, which would be read twice.
    $label ??= $words !== '' ? trim(html_entity_decode(strip_tags($words), ENT_QUOTES | ENT_HTML5)) : __('label.more_information');
@endphp

<button type="button" aria-label="{{ $label }}" aria-describedby="{{ $descriptionId }}" aria-expanded="false"
    data-lt-info="{{ $text }}" {{ $attributes->class(['lt-info-tip', 'lt-info-tip--words' => $words !== '']) }}>
    @if ($words !== '')<span>{{ $slot }}</span>@endif
    <i class="fa-regular fa-circle-question" aria-hidden="true"></i>
    {{-- Inside the button so a heading that holds the tip keeps its own name (the button's name is its label). --}}
    <span id="{{ $descriptionId }}" class="sr-only">{{ $text }}</span>
</button>
