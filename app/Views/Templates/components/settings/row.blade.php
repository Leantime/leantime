{{--
    settings.row — one setting: a label, one line of help, and the control on the right.

    Made from elements.list-item; it only adds what a form row needs: the title is a <label for> the
    control, and the help line has an id the control points to with aria-describedby. Put rows in a
    settings.section (or any `ul.lt-list`).

    Props:
      title        string  The setting's name (escaped). For markup use the `title` slot.
      for          string  Id of the control in the slot. Makes the title its <label>. Leave it out when
                           the control labels itself (a forms.checkbox with text, a radio group).
      help         string  One muted line under the title. Its id is "{for}-help" (or `helpId`): give
                           the control aria-describedby="{that id}".
      helpId       string  Id for the help line when there is no `for`.
      icon         string  Font Awesome classes: shown in a 32px tile before the title (ListItem lead="tile").
      tone         string  Tile colour: 'default' | 'accent' | 'success' | 'warning' | 'danger' | 'info' | 'muted'.
      tile         bool    Show a tile even without an icon (so rows in one list line up). Default: when
                           there is an icon.
      statusClass  string  A status colour class (`label-info` …): adds the coloured edge on the left
                           (ListItem edge="status"). For status lists.
      stack        bool    The control goes under the label, full width (an editor, a group of fields).
      as           string  Root tag, 'li' (default) or 'div'.

    Slots:
      default  The control: a toggle, a select, a segmented choice, a text field.
      title    The title with markup.
      leading  Replaces the tile: an avatar, a drag handle.

    Anything else (id, data-*, extra classes) passes through to the row.
--}}
@props([
    'title' => null,
    'for' => null,
    'help' => null,
    'helpId' => null,
    'icon' => null,
    'tone' => 'default',
    'tile' => null,
    'statusClass' => null,
    'stack' => false,
    'as' => 'li',
])

@php
    $titleText = isset($title) && $title instanceof \Illuminate\View\ComponentSlot ? $title : e($title ?? '');
    $helpId = $helpId ?: ($for ? $for.'-help' : null);
    $showTile = $tile ?? ($icon !== null && $icon !== '');
@endphp

<x-global::elements.list-item
    :as="$as"
    :icon="$icon"
    :tone="$tone"
    :lead="$showTile ? 'tile' : null"
    :edge="$statusClass ? 'status' : null"
    :statusClass="$statusClass"
    {{ $attributes->class(['lt-settings-row', 'lt-settings-row--stack' => $stack]) }}
>
    <x-slot:title>@if ($for)<label for="{{ $for }}">{!! $titleText !!}</label>@else{!! $titleText !!}@endif</x-slot:title>
    @isset($leading)
        <x-slot:leading>{{ $leading }}</x-slot:leading>
    @endisset
    @if ($help)
        <span @if ($helpId) id="{{ $helpId }}" @endif>{{ $help }}</span>
    @endif
    @if (trim((string) $slot) !== '')
        <x-slot:trailing>{{ $slot }}</x-slot:trailing>
    @endif
</x-global::elements.list-item>
