{{--
    forms.button-group.option — one choice in a segmented forms.button-group that has a `name`.

    A radio (visually hidden) inside a label with the segmented button look, so the picked value posts with
    the form and the browser handles the keys: Tab reaches the group, the arrow keys move the choice. The
    picked option looks like the active segment.

    Props:
      value     string  Value posted when picked. REQUIRED.
      checked   bool    Starts picked. Mark exactly one option.
      id        string  Radio id; generated when omitted.
      disabled  bool    The option can't be picked.

    Slot: the label text (markup allowed; escape user text at the call site).
    Anything else (data-*, aria-*, onchange) passes through to the radio. The group name comes from the
    parent forms.button-group.
--}}
@aware(['name' => null])

@props([
    'value',
    'checked' => false,
    'id' => null,
    'disabled' => false,
])

@php
    $id = $id ?: 'lt-segment-'.bin2hex(random_bytes(4));
@endphp

<label for="{{ $id }}" class="btn"><input type="radio" id="{{ $id }}" @if ($name !== null) name="{{ $name }}" @endif value="{{ $value }}" @checked($checked) @disabled($disabled) {{ $attributes->class(['lt-btn-group-radio', 'sr-only']) }} />{{ $slot }}</label>
