{{--
    Rows of the to-do table (showAll). A complete row is mostly its controls, so on a long table only
    the first rows are complete. The others are plain: the same cells with the same sort and export
    values, and text in place of the controls. ticketTableRows.js gets the complete row from
    Hxcontrollers\TableRows, which renders this partial too, when a plain one comes into view.

    rows      array  The to-dos to show.
    fullRows  int    How many of them, from the first, are complete.
--}}
@php $statusLabels = $statusLabels ?? $allTicketStates; @endphp
@foreach ($rows as $rowNum => $row)
    @php $isFull = $rowNum < $fullRows; @endphp
    {{-- Thousands of plain rows: without the space this template leaves between the tags they are half as long. --}}
    @php if (! $isFull) { ob_start(static fn (string $html): string => preg_replace('/(?<=>)\s+|\s+(?=<)/', '', $html) ?? $html); } @endphp
    <tr style="height:1px;" @if ($isFull) data-lt-row="{{ $row['id'] }}" @else data-lt-row-plain="{{ $row['id'] }}" @endif>
        @dispatchEvent('allTicketsTable.afterRowStart', ['rowNum' => $rowNum, 'tickets' => $rows])
        <td data-order="{{ $row['id'] }}">
            #{{ $row['id'] }}
        </td>

        <td data-order="{{ $row['headline'] }}">
            @if ($row['dependingTicketId'] > 0)
                <small><a href="#/tickets/showTicket/{{ $row['dependingTicketId'] }}" preload="mouseover">{{ $row['parentHeadline'] }}</a></small> //<br />
            @endif
            <a class='ticketModal' href="#/tickets/showTicket/{{ $row['id'] }}" preload="mouseover">{{ $row['headline'] }}</a></td>

        @php
        // On a program (cross-project) board each row must render and edit
        // with statuses from ITS OWN project, never a shared set, so a status
        // change always writes a key valid in that project.
        $rowStatusLabels = (isset($statusLabelsByProject) && isset($statusLabelsByProject[$row['projectId']]))
            ? $statusLabelsByProject[$row['projectId']]
            : $statusLabels;

        if (isset($rowStatusLabels[$row['status']])) {
            $class = $rowStatusLabels[$row['status']]['class'];
            $name = $rowStatusLabels[$row['status']]['name'];
            $sortKey = $rowStatusLabels[$row['status']]['sortKey'];
        } else {
            $class = 'label-important';
            $name = 'new';
            $sortKey = 0;
        }

        // One printed menu per kind for the whole table (forms.chip). Statuses belong to a
        // project; a milestone's own menu leaves itself out, so it prints its own.
        $isMilestoneRow = ($row['type'] ?? '') === 'milestone';
        $statusMenu = 'status-'.(isset($statusLabelsByProject[$row['projectId']]) ? $row['projectId'] : 'all');
        @endphp
        <td data-order="{{ $name }}">
            @if ($isFull)
                <x-tickets::chip-status :shared-menu="$statusMenu" :ticket-id="$row['id']" :status="$row['status']" :labels="$rowStatusLabels" />
            @else
                {{ $name }}
            @endif
        </td>

        @php
        if ($row['milestoneid'] != '' && $row['milestoneid'] != 0) {
            $milestoneHeadline = $tpl->escape($row['milestoneHeadline']);
        } else {
            $milestoneHeadline = __('label.no_milestone');
        }
        @endphp

        <td data-order="{{ $milestoneHeadline }}">
            @if ($isFull)
                <x-tickets::chip-milestone :shared-menu="$isMilestoneRow ? '' : 'milestone'" :ticket-id="$row['id']" :milestone-id="$row['milestoneid']" :headline="$row['milestoneHeadline'] ?? ''" :color="$row['milestoneColor'] ?? ''" :milestones="$milestones" />
            @else
                {{ $milestoneHeadline }}
            @endif
        </td>
        {{-- Sort by effort SIZE, not its label (L/M/S/XL sorted alphabetically); unknown last. --}}
        <td data-order="{{ $row['storypoints'] ? (float) $row['storypoints'] : 999 }}" data-export="{{ $row['storypoints'] ? $efforts[''.$row['storypoints'].''] ?? '?' : __('label.story_points_unkown') }}">
            @if ($isFull)
                <x-tickets::chip-effort shared-menu="effort" :ticket-id="$row['id']" :storypoints="$row['storypoints']" :efforts="$efforts" />
            @else
                {{ $row['storypoints'] ? $efforts[''.$row['storypoints'].''] ?? '?' : '' }}
            @endif
        </td>

        {{-- Sort by the priority NUMBER (1 = Critical), not its label, which sorted alphabetically (#1715); unknown last. The label is the CSV value. --}}
        <td data-order="{{ ($row['priority'] != '' && $row['priority'] > 0) ? (int) $row['priority'] : 99 }}" data-export="@php if ($row['priority'] != '' && $row['priority'] > 0) { echo $priorities[$row['priority']] ?? __('label.priority_unkown'); } else { echo __('label.priority_unkown'); } @endphp">
            @if ($isFull)
                <x-tickets::chip-priority shared-menu="priority" :ticket-id="$row['id']" :priority="$row['priority']" :priorities="$priorities" />
            @else
                {{ $row['priority'] != '' && $row['priority'] > 0 ? $priorities[$row['priority']] ?? '' : '' }}
            @endif
        </td>
        <td data-order="{{ $row['editorFirstname'] != '' ? $tpl->escape($row['editorFirstname']) : __('dropdown.not_assigned') }}">
            @if ($isFull)
                <x-tickets::chip-user class="f-left" shared-menu="user" :ticket-id="$row['id']" :editor-id="$row['editorId']" :editor-name="$row['editorFirstname'] ?? ''" :users="$users" :collaborators="$row['collaboratorPreview'] ?? []" :collaborator-overflow="$row['collaboratorOverflow'] ?? 0" />
            @else
                {{ $row['editorFirstname'] }}
            @endif
        </td>
        @php
        if ($row['sprint'] != '' && $row['sprint'] != 0 && $row['sprint'] != -1) {
            $sprintHeadline = $tpl->escape($row['sprintName']);
        } else {
            $sprintHeadline = __('label.not_assigned_to_sprint');
        }
        @endphp

        <td  data-order="{{ $sprintHeadline }}">

            @if ($isFull)
                <x-tickets::chip-sprint shared-menu="sprint" :ticket-id="$row['id']" :sprint-id="$row['sprint']" :sprint-name="$row['sprintName'] ?? ''" :sprints="$sprints" />
            @else
                {{ $sprintHeadline }}
            @endif
        </td>

        <td data-order="{{ $row['tags'] }}">
            @if (! $isFull)
                {{ $row['tags'] }}
            @elseif ($row['tags'] != '')
                @php $tagsArray = explode(',', $row['tags']); @endphp
                <x-global::elements.tag-list :tags="$tagsArray" />
            @endif
        </td>

        @php
        if ($row['dateToFinish'] == '0000-00-00 00:00:00' || $row['dateToFinish'] == '1969-12-31 00:00:00' || empty($row['dateToFinish'])) {
            $date = __('text.anytime');
        } else {
            $date = format($row['dateToFinish'])->date(__('text.anytime'));
        }
        @endphp
        {{-- Sort on the raw UTC value; export the date the user sees (not "0000-00-00 00:00:00"). --}}
        <td data-order="{{ $row['dateToFinish'] }}" data-export="{{ $date }}">
            @if ($isFull)
                <input type="text" title="{{ __('label.due') }}" value="{{ $date }}" class="quickDueDates secretInput" data-id="{{ $row['id'] }}" name="date" />
            @else
                {{ $date }}
            @endif
        </td>
        <td data-order="{{ $row['planHours'] }}">
            @if ($isFull)
                <input type="text" value="{{ $row['planHours'] }}" name="planHours" class="small-input secretInput" onchange="leantime.ticketsController.updatePlannedHours(this, '{{ $row['id'] }}'); jQuery(this).parent().attr('data-order',jQuery(this).val());" />
            @else
                {{ $row['planHours'] }}
            @endif
        </td>
        <td data-order="{{ $row['hourRemaining'] }}">
            @if ($isFull)
                <input type="text" value="{{ $row['hourRemaining'] }}" name="remainingHours" class="small-input secretInput" onchange="leantime.ticketsController.updateRemainingHours(this, '{{ $row['id'] }}');" />
            @else
                {{ $row['hourRemaining'] }}
            @endif
        </td>

        <td data-order="{{ ($row['bookedHours'] === null || $row['bookedHours'] == '') ? '0' : $row['bookedHours'] }}">
            {{ ($row['bookedHours'] === null || $row['bookedHours'] == '') ? '0' : $row['bookedHours'] }}
        </td>
        <td>
            @includeWhen($isFull, 'tickets::partials.ticketsubmenu', ['ticket' => $row, 'onTheClock' => $onTheClock])
        </td>
        {{-- Only for the export (#786). A plain row's description is read when someone exports. --}}
        @php $descriptionText = $isFull ? \Leantime\Core\Support\Format::plainText($row['description'] ?? '') : ''; @endphp
        <td data-export="{{ \Leantime\Core\Support\Format::spreadsheetSafe($descriptionText) }}">{{ $descriptionText }}</td>
        @dispatchEvent('allTicketsTable.beforeRowEnd', ['tickets' => $rows, 'rowNum' => $rowNum])
    </tr>
    @php if (! $isFull) { ob_end_flush(); } @endphp
@endforeach
