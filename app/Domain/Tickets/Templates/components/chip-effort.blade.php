@props([
    'ticketId',
    'storypoints' => null,  // current effort key
    'efforts' => [],        // effort key => label (XS, S, M…)
    'float' => true,
    'align' => 'start',
    'sharedMenu' => '',   // a name: print this menu's choices once per page and fill the menu when it opens (forms.chip)
])

{{-- A to-do's effort (t-shirt size) chip. Saves `storypoints`.
     No effort yet is grey like every other empty chip (label-default's grey and its text color); a picked
     size clears those colors (core/chips.js) and the chip goes back to the effort style. --}}
@php
    $hasEffort = $storypoints !== null && $storypoints !== '' && $storypoints > 0;
    $currentLabel = $hasEffort ? ($efforts[(string) $storypoints] ?? $storypoints) : __('label.story_points_unkown');
@endphp
<x-global::forms.chip
    {{ $attributes }}
    type="effort"
    field="storypoints"
    :entity-id="$ticketId"
    :value="$storypoints"
    :label="$currentLabel"
    :toggle-class="$float ? 'label-default effort f-left' : 'label-default effort'"
    :color="$hasEffort ? '' : 'var(--grey)'"
    :text-color="$hasEffort ? '' : 'var(--grey-text-color)'"
    :header="__('dropdown.how_big_todo')"
    :align="$align"
    :shared-menu="$sharedMenu">
    @if ($sharedMenu === '' || ! $__env->hasRenderedOnce('chip-menu-'.$sharedMenu))
        @foreach ($efforts as $effortKey => $effortLabel)
            <x-global::forms.chip.option :value="$effortKey" :label="$effortLabel" :id="$sharedMenu === '' ? 'ticketEffortChange'.$ticketId.$effortKey : null">{{ $effortLabel }}</x-global::forms.chip.option>
        @endforeach
    @endif
</x-global::forms.chip>
