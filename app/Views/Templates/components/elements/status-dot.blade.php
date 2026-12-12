{{--
    elements.status-dot — an 8px dot in a tone colour, for a status shown next to text ("● On track").

    Give it a label: either text next to it, or a `label` here, which becomes the screen-reader text.

    Props:
      tone   string  'default' | 'accent' | 'success' | 'warning' | 'danger' | 'info' | 'muted'.
      label  string  Optional accessible name when the dot stands alone (also its tooltip, Leantime's styled one).
      colorClass string  A to-do status colour class from the project's status labels ('label-info',
                       'label-purple', …), so the dot matches the status pill. Used instead of `tone`.
      priority   int|string  A to-do priority, 1 (Critical) to 5 (Lowest): the dot takes core's priority
                       colour (the chip and card edge's priority-bg-N) and, without a `label`, its name
                       ("High Priority") as accessible name. Wins over `colorClass` and `tone`; any
                       other value is ignored.

    Anything else passes through to the dot.
--}}
@props([
    'tone' => 'default',
    'label' => null,
    'colorClass' => null,
    'priority' => null,
])

@php
    $tones = ['default', 'accent', 'success', 'warning', 'danger', 'info', 'muted'];
    $tone = in_array($tone, $tones, true) ? $tone : 'default';
    // Status colours live with the status pills (dropdowns.css); only a plain label-* class is accepted.
    $colorClass = is_string($colorClass) && preg_match('/^label-[a-z-]+$/', $colorClass) ? $colorClass : null;
    // Priorities 1-5 use core's priority colours (kanban.css) and name.
    $priority = is_int($priority) || (is_string($priority) && ctype_digit(trim($priority))) ? (int) $priority : 0;
    if ($priority >= 1 && $priority <= 5) {
        $colorClass = 'priority-bg-'.$priority;
        // Read once per request: a list can show a dot on every row.
        $priorityName = once(fn () => app()->make(\Leantime\Domain\Tickets\Services\Tickets::class)->getPriorityLabels())[(string) $priority] ?? null;
        $label ??= $priorityName !== null ? sprintf(__('label.priority_level'), $priorityName) : null;
    }
@endphp

<span {{ $attributes->class(['lt-status-dot', $colorClass ?? 'lt-badge--' . $tone]) }}
    @if ($label) role="img" aria-label="{{ $label }}" data-tippy-content="{{ $label }}" @else aria-hidden="true" @endif></span>
