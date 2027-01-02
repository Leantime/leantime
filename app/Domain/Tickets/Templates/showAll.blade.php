@extends($layout)

@section('content')

@php
    $allTicketGroups = $allTickets;
    $todoTypeIcons = $ticketTypeIcons;
    $statusLabels = $allTicketStates;
    $newField = $newField ?? [];
    $numberofColumns = count($allTicketStates) - 1;
    $size = floor(100 / $numberofColumns);

    // Phones get the List view in place of the table, with this address's own query (filters,
    // project, sprint). fromTable=1 tells the list page to keep the table as the remembered view.
    $phoneListUrl = $boardTabs['list']['url'] ?? BASE_URL.'/tickets/showList';
    // The router adds act/request_parts/id to the query; they belong to this page, not the list.
    $phoneListQuery = array_diff_key(request()->query(), array_flip(['act', 'request_parts', 'id']));
    $phoneListUrl .= (str_contains($phoneListUrl, '?') ? '&' : '?')
        .http_build_query($phoneListQuery + ['fromTable' => 1]);
@endphp

{{-- In the head, so a phone leaves before the table is drawn. 575.98px is mobile.css's phone width.
     The #fragment goes along, so a #/tickets/showTicket/… link still opens its to-do. --}}
@push('styles')
    <script>
        if (window.matchMedia('(max-width: 575.98px)').matches) {
            document.documentElement.style.visibility = 'hidden';
            window.location.replace(@json($phoneListUrl) + window.location.hash);
        }
    </script>
@endpush

{!! $tpl->displayNotification() !!}

@include('tickets::submodules.ticketHeader')

<div class="maincontent">

    @include('tickets::submodules.ticketBoardTabs', ['tableButtons' => true])

    <x-global::layout.content-box>

        @if (isset($availableProjects))
            {{-- Program (cross-project) board: consistent inline quick-add with a required
                 project picker, matching the kanban/list add affordance. --}}
            <form action="" method="post" data-lt-save-in-place class="tw-mb-m" style="display:flex; gap:10px; align-items:flex-start; flex-wrap:wrap;">
                <input type="text" name="headline" placeholder="{{ __('input.placeholders.create_task') }}" style="flex:1 1 280px; min-width:240px;" />
                <x-global::forms.select name="quickaddProjectId" class="form-control" required style="width:auto;" aria-label="{{ __('label.project') }}">
                    <option value="">{{ __('label.project') }}…</option>
                    @foreach ($availableProjects as $quickAddProjectId => $quickAddProjectName)
                        <option value="{{ $quickAddProjectId }}">{{ $quickAddProjectName }}</option>
                    @endforeach
                </x-global::forms.select>
                <input type="hidden" name="sprint" value="{{ $currentSprint }}" />
                <input type="hidden" name="milestone" value="{{ htmlspecialchars((string) ($searchCriteria['milestone'] ?? ''), ENT_QUOTES, 'UTF-8') }}" />
                <input type="hidden" name="quickadd" value="1" />
                <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" name="saveTicket" />
            </form>
        @endif

        @if (isset($allTicketGroups['all']))
            @php $allTickets = $allTicketGroups['all']['items']; @endphp
        @endif

        {{-- The first rows on the page are complete, the others get their controls when they come into
             view (ticketTableRows.js). --}}
        @php $fullRows = \Leantime\Domain\Tickets\Hxcontrollers\TableRows::FIRST_ROWS; @endphp
        @foreach ($allTicketGroups as $group)
            <x-tickets::group-section :group="$group" :groupBy="$searchCriteria['groupBy'] ?? ''" :subtitle="$group['more-info'] ?? ''">

                @php $allTickets = $group['items']; @endphp

                @dispatchEvent('allTicketsTable.before', ['tickets' => $allTicketGroups])
                <table class="table table-bordered display ticketTable lt-table-pending" style="width:100%" @can('tickets.edit') data-lt-editable @endcan>
                <colgroup>
                    <col class="con1">
                    <col class="con0" style="max-width:200px;">
                    <col class="con1">
                    <col class="con0">
                    <col class="con1">
                    <col class="con0">
                    <col class="con1">
                    <col class="con0">
                    <col class="con1">
                    <col class="con0">
                    <col class="con1">
                    <col class="con0">
                    <col class="con1">
                    <col class="con0">
                    <col class="con1">
                </colgroup>
                @dispatchEvent('allTicketsTable.beforeHead', ['tickets' => $allTickets])
                <thead>
                    @dispatchEvent('allTicketsTable.beforeHeadRow', ['tickets' => $allTickets])
                    <tr>
                        <th class="id-col">{!! __('label.id') !!}</th>
                        <th class="title-col">{!! __('label.title') !!}</th>
                        <th class="status-col">{!! __('label.todo_status') !!}</th>
                        <th class="milestone-col">{!! __('label.milestone') !!}</th>
                        <th class="effort-col">{!! __('label.effort') !!}</th>
                        <th class="priority-col">{!! __('label.priority') !!}</th>
                        <th class="user-col">{!! __('label.editor') !!}.</th>
                        <th class="sprint-col">{!! __('label.sprint') !!}</th>
                        <th class="tags-col">{!! __('label.tags') !!}</th>
                        <th class="duedate-col">{!! __('label.due_date') !!}</th>
                        <th class="planned-hours-col">{!! __('label.planned_hours') !!}</th>
                        <th class="remaining-hours-col">{!! __('label.estimated_hours_remaining') !!}</th>
                        <th class="booked-hours-col">{!! __('label.booked_hours') !!}</th>
                        <th class="no-sort"></th>
                        {{-- Hidden in the table, included in the CSV export as plain text (#786). --}}
                        <th class="description-col noVis">{!! __('label.description') !!}</th>
                    </tr>
                    @dispatchEvent('allTicketsTable.afterHeadRow', ['tickets' => $allTickets])
                </thead>
                @dispatchEvent('allTicketsTable.afterHead', ['tickets' => $allTickets])
                <tbody>
                    @dispatchEvent('allTicketsTable.beforeFirstRow', ['tickets' => $allTickets])
                    @include('tickets::partials.tableRows', ['rows' => $allTickets, 'fullRows' => max(0, $fullRows)])
                    @php $fullRows -= count($allTickets); @endphp
                    @dispatchEvent('allTicketsTable.afterLastRow', ['tickets' => $allTickets])
                </tbody>
                @dispatchEvent('allTicketsTable.afterBody', ['tickets' => $allTickets])
                    <tfoot align="right">
                        <tr><td colspan="9"></td><td></td><td></td><td></td><td></td><td></td><td></td></tr>
                    </tfoot>

                </table>
                @dispatchEvent('allTicketsTable.afterClose', ['tickets' => $allTickets])

            </x-tickets::group-section>
        @endforeach

        {{-- The chips' menus, printed once for all rows; core/chips.js fills a menu when it opens. --}}
        @stack('chip-menus')


    </x-global::layout.content-box>
</div>

@once @push('scripts')
<script type="text/javascript">

    jQuery(document).ready(function() {
        @dispatchEvent('scripts.afterOpen')


        @can('tickets.edit')
            leantime.ticketsController.initDueDateTimePickers();

        @else
        leantime.authController.makeInputReadonly(".maincontentinner");
        @endcan



        leantime.ticketsController.initTicketsTable("{{ $searchCriteria['groupBy'] }}");

        @dispatchEvent('scripts.beforeClose')

    });

</script>
@endpush @endonce

@endsection
