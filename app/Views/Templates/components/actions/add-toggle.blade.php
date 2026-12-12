@props([
    'for' => null,          // id of the actions.add-panel this opens (leave out with href)
    'href' => null,         // opens a dialog or page instead of a panel (e.g. "#/ideas/ideaDialog")
    'label' => null,        // what it adds; default "Add To-Do"
    'variant' => 'inline',  // inline: "+ Add To-Do" text link | icon: a small "+" (label as tooltip)
    'reveal' => 'always',   // always | hover: shows while you point at its [data-lt-add-scope] area
    'expanded' => false,    // its panel is open on load (a form re-shown after a failed save)
])

{{--
    actions.add-toggle — the "add one here" control of a list or board column: To-Do kanban
    columns, Weekly Planner days, My ToDos groups, subtasks, Blueprint boxes, the idea board.

    Two pieces, because the control and what it opens don't always sit together (a "+" in a
    column's header opens a form at the top of the column):
      <x-global::actions.add-toggle for="add-todo-3" />      the control
      <x-global::actions.add-panel id="add-todo-3"> form </x-global::actions.add-panel>

    Variants:
      inline  "+ Add To-Do" link at the top of a list. Hides itself while its panel is open (the
              form takes its place).
      icon    a small "+" button, in a header's actions slot or a corner. Stays, pressed, while its
              panel is open. Its label is the tooltip and the accessible name.
      With href, either variant is a link to a dialog or page instead (no panel).

    reveal="hover": the control shows while you point at the nearest ancestor with
    data-lt-add-scope (a column, a day), has focus or its panel is open; on touch screens it's
    always there. Put data-lt-add-scope on the area that should reveal it. Areas that share a
    value are one area: data-lt-add-scope="status-3" on a column's header and on the column
    below it (when they're separate elements, as on the kanban) shows the header's "+" while you
    point at either.

    Behaviour (core/addToggle.js): click toggles the panel and focuses its first field (or
    [data-lt-add-focus]); Escape in the panel closes and clears it; a click outside closes it
    when nothing was typed. The panel fires lt:add:opened / lt:add:closed (bubbling) for
    page-specific follow-ups (the kanban saves a typed to-do when you click away).

    Without a toggle: data-lt-add-open="{panel id}" on any element opens that panel (a menu item,
    e.g. "Add Subtask" in a to-do's ⋮), and data-lt-add-close on a button inside a panel is its
    Cancel (closes, clears, and puts focus back on the toggle, or on the opener item or the
    trigger of its menu). Neither needs an inline onclick.
--}}
@php
    $label ??= __('links.add_todo_no_icon');
    $isLink = $href !== null;
    if (! $isLink && ($for === null || $for === '')) {
        throw new \InvalidArgumentException('actions.add-toggle: pass `for` (the add-panel id) or `href`.');
    }
    $classes = [
        'lt-add-toggle',
        'lt-add-toggle--'.($variant === 'icon' ? 'icon' : 'inline'),
        'lt-add-toggle--reveal' => $reveal === 'hover',
    ];
    $toggleAttributes = $isLink ? [] : [
        'data-lt-add-toggle' => true,
        'role' => 'button',
        'aria-controls' => $for,
        'aria-expanded' => $expanded ? 'true' : 'false',
    ];
@endphp

@if ($variant === 'icon')
    <x-global::forms.button tag="a" :link="$isLink ? $href : 'javascript:void(0);'" icon="fa fa-plus" contentRole="ghost" scale="s"
                            :ariaLabel="$label" {{ $attributes->class($classes)->merge($toggleAttributes) }} />
@else
    {{-- The kanban's link (quickAddLink inline-add), so lists keep today's look. --}}
    <a href="{{ $isLink ? $href : 'javascript:void(0);' }}"
       {{ $attributes->class(array_merge(['quickAddLink', 'inline-add'], $classes))->merge($toggleAttributes) }}
       @if (! $isLink && $expanded) hidden @endif>
        <i class="fa-solid fa-plus" aria-hidden="true"></i>
        <span>{{ $label }}</span>
    </a>
@endif
