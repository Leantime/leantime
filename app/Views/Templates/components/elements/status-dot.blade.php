{{--
    elements.status-dot — an 8px dot in a tone colour, for a status shown next to text ("● On track").

    Give it a label: either text next to it, or a `label` here, which becomes the screen-reader text.

    Props:
      tone   string  'default' | 'accent' | 'success' | 'warning' | 'danger' | 'info' | 'muted'.
      label  string  Optional accessible name when the dot stands alone (also its tooltip).
      colorClass string  A to-do status colour class from the project's status labels ('label-info',
                       'label-purple', …), so the dot matches the status pill. Used instead of `tone`.

    Anything else passes through to the dot.
--}}
@props([
    'tone' => 'default',
    'label' => null,
    'colorClass' => null,
])

@php
    $tones = ['default', 'accent', 'success', 'warning', 'danger', 'info', 'muted'];
    $tone = in_array($tone, $tones, true) ? $tone : 'default';
    // Status colours live with the status pills (dropdowns.css); only a plain label-* class is accepted.
    $colorClass = is_string($colorClass) && preg_match('/^label-[a-z-]+$/', $colorClass) ? $colorClass : null;
@endphp

<span {{ $attributes->class(['lt-status-dot', $colorClass ?? 'lt-badge--' . $tone]) }}
    @if ($label) role="img" aria-label="{{ $label }}" title="{{ $label }}" @else aria-hidden="true" @endif></span>
