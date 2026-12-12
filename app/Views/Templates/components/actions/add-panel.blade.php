@props([
    'id',               // what the actions.add-toggle names in `for`
    'open' => false,    // shown on load (a form re-shown after a failed save)
])

{{--
    actions.add-panel — what an actions.add-toggle opens: the form that adds one item to a list,
    at the top of the list. Hidden (and taking no room) until its toggle opens it. The default
    slot is the form, so each list keeps its own fields (the kanban's status and swimlane, the
    planner's day). See actions.add-toggle for the behaviour.
--}}
<div id="{{ $id }}" data-lt-add-panel {{ $attributes->class(['lt-add-panel']) }} @unless ($open) hidden @endunless>
    {{ $slot }}
</div>
