{{--
    forms.button-group — buttons that belong together.

    Two looks:
      joined (default)  Buttons share borders, outer corners rounded ("Save | ▾").
      segmented         A pill track where one option is picked ("Tickets | Effort | Hours",
                        "Monthly | Yearly"). The picked button has `.active`; clicking another moves
                        `.active` and `aria-pressed` to it (core/snippets.js), so a page's own click
                        handler only has to react to the choice.

    Props:
      label      string  Accessible name of the group (aria-label), e.g. "Chart metric".
      segmented  bool    Segmented look and single-choice behaviour.
      name       string  Optional. Makes a segmented choice that posts in a form: the options are radios
                         named `name` (role="radiogroup"), so the picked value is sent with the form and
                         the arrow keys move the choice. Use forms.button-group.option for the options:
                           <x-global::forms.button-group name="projectState" :label="__('label.status')">
                               <x-global::forms.button-group.option value="0" :checked="$open">Open</…>
                               <x-global::forms.button-group.option value="-1" :checked="! $open">Closed</…>
                           </x-global::forms.button-group>
                         Without `name` the group renders as before.

    Slot: the buttons (`forms.button`, real <button type="button">s, not links). Mark the starting
    choice with class="active" aria-pressed="true" and the others aria-pressed="false"; groups that
    render without aria-pressed get it from .active on load (core/snippets.js).
    Anything else (id, class, data-*) passes through to the group.
--}}
@props([
    'label' => null,
    'segmented' => false,
    'name' => null,
])

<div role="{{ $name !== null ? 'radiogroup' : 'group' }}" @if ($label) aria-label="{{ $label }}" @endif
    {{ $attributes->class(['lt-btn-group', 'lt-btn-group--segmented' => $segmented || $name !== null, 'lt-btn-group--radio' => $name !== null]) }}>
    {{ $slot }}
</div>
