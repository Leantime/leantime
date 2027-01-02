{{--
    forms.title-field — a title people can change where it stands: the large title field (forms.text-input
    variant="headline") in a white box with a pencil, so it also reads as a field on touch screens.

    Props:
      value      string  The title.
      multiline  bool    A field that wraps long titles (a textarea; the page's script sets its height).

    Everything else (name, id, required, placeholder, aria-label, data-*) goes to the field itself.
--}}
@props([
    'value' => '',
    'multiline' => false,
])

{{-- A label, so a click anywhere in the box, on the pencil too, starts writing. --}}
<label class="lt-title-field">
    @if ($multiline)
        <textarea rows="1" {{ $attributes->class(['main-title-input']) }}>{{ $value }}</textarea>
    @else
        <x-global::forms.text-input variant="headline" width="full" :value="$value" {{ $attributes }} />
    @endif
    <i class="fa fa-pencil" aria-hidden="true"></i>
</label>
