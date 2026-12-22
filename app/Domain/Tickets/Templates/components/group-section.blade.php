{{--
    tickets::group-section — one group of a grouped to-do view (table, list, milestones): an
    elements.accordion titled with the group's label and count, coloured like the group (its
    milestone colour, else its status or priority colour). The ungrouped "all" group renders its content as is.

    Props:
      group     array   An entry of Tickets::getAllGrouped(): label (rendered raw — the service
                        escapes it), id, value, class, color, more-info, items.
      groupBy   string  The active group-by field, so a collapsed group is remembered per field
                        (status 3 and milestone 3 are different groups).
      subtitle  string  Optional line under the title, e.g. the group's more-info.
--}}
@props([
    'group',
    'groupBy' => '',
    'subtitle' => null,
])

@php
    // The group classes the old headers coloured their titles with: status labels and priorities.
    // A title is a word on the page, so it takes the readable text version of the colour.
    $classColors = [
        'label-warning' => 'var(--color-text-yellow)',
        'label-important' => 'var(--color-text-red)',
        'label-info' => 'var(--color-text-dark-blue)',
        'label-danger' => 'var(--color-text-dark-red)',
        'label-success' => 'var(--color-text-green)',
        'label-default' => 'var(--color-text-grey)',
        'priority-text-1' => 'var(--color-text-dark-red)',
        'priority-text-2' => 'var(--color-text-red)',
        'priority-text-3' => 'var(--color-text-yellow)',
        'priority-text-4' => 'var(--color-text-green)',
        'priority-text-5' => 'var(--color-text-dark-grey)',
    ];
    $groupColor = ! empty($group['color']) ? $group['color'] : ($classColors[$group['class'] ?? ''] ?? null);
    // Remember the state by the grouped value (milestone id, user id, status …): `id` is a sort key
    // built from the name for milestone and parent-task groups, so two similar names would collide.
    $stateKey = (string) ($group['value'] ?? '') !== '' ? $group['value'] : $group['id'];
@endphp

@if ($group['label'] === 'all')
    {{ $slot }}
@else
    <x-global::elements.accordion
        :id="'tickets-' . $groupBy . '-' . $stateKey"
        open
        :color="$groupColor"
        :count="count($group['items'])"
        :subtitle="$subtitle"
        {{ $attributes }}
    >
        <x-slot:title>{!! $group['label'] !!}</x-slot:title>
        {{ $slot }}
    </x-global::elements.accordion>
@endif
