@extends($layout)

@section('content')

@php
    $tickets = $tickets ?? [];
    $allTicketGroups = $allTickets;
    $reopenState = session()->get('quickadd_reopen', null);
    $currentGroupBy = $searchCriteria['groupBy'] ?? 'all';
    // Program (cross-project) board: columns are semantic status types and tickets are placed
    // by their computed statusType (resolved from each project) instead of the raw status key.
    $programBoard = $programBoard ?? false;
    $placementField = $programBoard ? 'statusType' : 'status';
    // The cards of every column (per lane). Where the board can load more ($moreCardsUrl), a column
    // starts with its first cards; after a dialog changed something, with as many as it had.
    $cardCells = \Leantime\Domain\Tickets\Support\KanbanCells::fromLanes($allTicketGroups, array_keys($allKanbanColumns), $placementField);
    $firstCards = empty($moreCardsUrl) ? PHP_INT_MAX : \Leantime\Domain\Tickets\Support\KanbanCells::firstCards($cardCells);
    // Card order inside a column (#1536). Anything but "manual" means dragging only changes status.
    $cardSort = \Leantime\Domain\Tickets\Services\KanbanViewSettings::normalizeSort($kanbanView['sort'] ?? null);
    $isManualSort = \Leantime\Domain\Tickets\Services\KanbanViewSettings::isManualSort($cardSort);
    // "+ Add To-Do": on an ungrouped board a "+" in each column's header (shown while you point at
    // the board) opens the form at the top of the column; on a grouped board each swimlane's
    // column has its own "+", since the header row is shared by every swimlane.
    $isGroupByActive = ! empty($searchCriteria['groupBy']) && $searchCriteria['groupBy'] !== 'all';
    $ungroupedSwimlaneKey = isset($allTicketGroups['all']) ? ($allTicketGroups['all']['value'] ?? $allTicketGroups['all']['id'] ?? null) : null;
    $headerAdds = ! $isGroupByActive && isset($allTicketGroups['all']);
    $canEditColumns = ! $programBoard && app(\Illuminate\Contracts\Auth\Access\Gate::class)->any(['projectsettings.labels.manage', 'projects.edit']);
@endphp

{!! $tpl->displayNotification() !!}

<script>
    leantime.kanbanGroupBy = '{{ $tpl->escape($currentGroupBy) }}';
</script>

@include('tickets::submodules.ticketHeader')

<div class="maincontent">

    @include('tickets::submodules.ticketBoardTabs')

    {{-- data-lt-board: column focus (click a column's name to highlight it in every swimlane) is remembered per board. --}}
    <x-global::layout.content-box class="kanban-board-wrapper" :data-lt-board="'todos-'.(int) session('currentProject')">

        {{-- Board actions (New / Filter / Group By) moved into the nav bar
             (ticketBoardTabs) so there's no separate toolbar row here. --}}
        <div class="clearfix"></div>

        @if ($programBoard)
            <p class="tw-text-[var(--secondary-font-color)]" style="margin-bottom:15px;">
                <i class="fa fa-circle-info" aria-hidden="true"></i>
                {{ __('text.program_status_rollup') }}
            </p>
        @endif

        @if (! $isManualSort)
            <p class="tw-text-[var(--secondary-font-color)]" style="margin-bottom:15px;">
                <i class="fa fa-arrow-down-wide-short" aria-hidden="true"></i>
                {{ sprintf(__('text.kanban_sorted_by'), __('label.kanban_sort_'.$cardSort)) }}
            </p>
        @endif

        @php
            $columnHeaderClass = $isGroupByActive ? 'groupby-active' : '';
        @endphp
        <div class="kanban-column-headers {{ $columnHeaderClass }}" style="
            display: flex;
            position: sticky;
            top: var(--header-height, 50px);
            justify-content: flex-start;
            z-index: var(--zlayer-3, 10);
            ">
        @foreach ($allKanbanColumns as $key => $statusRow)
            {{-- Ungrouped: the header and the column below it are one hover scope, so pointing at a
                 column shows that column's "+" only. --}}
            <div class="column" @if ($headerAdds) data-lt-add-scope="status-{{ $key }}" @endif>
                <x-global::elements.board-column-header :count="0" :statusClass="$statusRow['class']" :column="(string) $key" focusable>
                    @if ($canEditColumns || $headerAdds)
                        <x-slot:actions>
                            {{-- Both float right, so the ⋮ (first) ends up rightmost and the "+" left of it. --}}
                            @if ($canEditColumns)
                            <x-global::actions.dropdown trigger-class="editHeadline" style="float:right;">
                                @can('projectsettings.labels.manage')
                                <li><a href="#/setting/editBoxLabel?module=ticketlabels&label={{ $key }}" class="editLabelModal">{!! __('headlines.edit_label') !!}</a>
                                </li>
                                @endcan
                                @can('projects.edit')
                                <li><a href="{{ BASE_URL }}/projects/showProject/{{ session('currentProject') }}#todosettings">{!! __('links.add_remove_col') !!}</a></li>
                                @endcan

                            </x-global::actions.dropdown>
                            @endif
                            @if ($headerAdds)
                                <x-global::actions.add-toggle :for="'quickadd-'.$key.'-'.($ungroupedSwimlaneKey ?? 'default')" variant="icon" reveal="hover"
                                                              :expanded="! empty($reopenState) && $reopenState['status'] == $key && ($reopenState['swimlane'] ?? null) == $ungroupedSwimlaneKey" />
                            @endif
                        </x-slot:actions>
                    @endif
                    {{ $statusRow['name'] }}
                </x-global::elements.board-column-header>
            </div>
        @endforeach
        </div>

        @foreach ($allTicketGroups as $laneKey => $group)

            @if ($group['label'] != 'all')
                @php
                // Fold state is saved per grouping (kanbanController.toggleSwimlane), so lanes of
                // different groupings with the same id don't fold together.
                $swimlaneExpanded = app(\Leantime\Core\UI\UiState::class)->get('swimlane_'.$currentGroupBy.'_'.$group['id'], 'open') !== 'closed';
                $groupBy = $searchCriteria['groupBy'] ?? 'status';
                $groupId = $group['id'];
                $groupIdKey = (string) $groupId;
                $swimlaneBreakdown = $statusBreakdown[$groupIdKey] ?? $statusBreakdown[$groupId] ?? [];
                $statusCounts = $swimlaneBreakdown['statusCounts'] ?? [];
                $timeAlert = $swimlaneBreakdown['timeAlert'] ?? null;
                @endphp
                <div class="kanban-swimlane-row" data-expanded="{{ $swimlaneExpanded ? 'true' : 'false' }}" id="swimlane-row-{{ $group['id'] }}">
                    <div class="kanban-swimlane-sentinel" data-swimlane-id="{{ $group['id'] }}" aria-hidden="true"></div>

                    {{-- Render the component directly. It was previously invoked via
                         app('blade.compiler')::render('<x-...>', $data), but a <x-component> string
                         passed to Blade::render from inside an already-compiled view gets its bare
                         variables ($label, $groupId, …) pre-compiled by the outer pass and they are
                         not in the inner render scope — throwing "Undefined variable" for ANY
                         kanban group-by. A plain component tag with inline expressions is correct. --}}
                    <x-global::kanban.swimlane-row-header
                        :groupBy="$groupBy"
                        :groupId="$group['id']"
                        :label="$group['label']"
                        :totalCount="$swimlaneBreakdown['totalCount'] ?? count($group['items'])"
                        :statusCounts="$statusCounts"
                        :statusColumns="$allKanbanColumns"
                        :expanded="$swimlaneExpanded"
                        :moreInfo="$group['more-info'] ?? null"
                        :timeAlert="$timeAlert"
                    />

                    <div class="kanban-swimlane-content{{ !$swimlaneExpanded ? ' collapsed' : '' }}" id="swimlane-content-{{ $group['id'] }}">
            @endif

                    {{-- data-lane-value: what a card dropped into this lane saves; the id is only the lane's key. --}}
                    <div class="sortableTicketList kanbanBoard" id="kanboard-{{ $group['id'] }}" data-lane-value="{{ $group['laneValue'] ?? $group['value'] ?? '' }}" style="margin-top:-5px;">

                        <div class="row-fluid">

                            @foreach ($allKanbanColumns as $key => $statusRow)
                            @php
                                $columnCards = $cardCells[$laneKey][$key];
                                // The lane's value: two lanes can share an id (parent to-dos with the same name).
                                $laneGroupValue = (string) ($group['value'] ?? $group['id']);
                                $cardsShown = max($firstCards, (int) ($cardsShownBefore[$laneGroupValue][$key] ?? 0));
                            @endphp
                            <div class="column" data-lt-add-scope="{{ $isGroupByActive ? '' : 'status-'.$key }}">
                                <div class="contentInner status_{{ $key }} {{ $columnCards === [] ? 'empty-column' : '' }}" data-lt-column="{{ $key }}" data-lt-lane="{{ $laneGroupValue }}" @if (isset($cardsShownBefore[$laneGroupValue][$key])) data-lt-cards-added @endif
                                     data-empty-text="{{ $columnCards === [] ? 'Empty' : '' }}"
                                     aria-label="{{ $columnCards === [] ? __('label.empty_column') : sprintf(__('label.column_items'), $statusRow['name']) }}"
                                     role="list">

                                    @include('tickets::partials.quickadd-form', [
                                        'statusId' => $key,
                                        'swimlaneKey' => $group['value'] ?? $group['id'] ?? null,
                                        'withToggle' => $isGroupByActive,
                                        'currentGroupBy' => $searchCriteria['groupBy'] ?? null,
                                        'programBoard' => $programBoard,
                                        'availableProjects' => $availableProjects ?? null,
                                    ])

                                    @include('tickets::partials.kanbanCards', [
                                        'cards' => array_slice($columnCards, 0, $cardsShown),
                                        'moreCards' => max(0, count($columnCards) - $cardsShown),
                                        'laneKey' => $laneGroupValue,
                                        'columnKey' => (string) $key,
                                    ])
                                </div>

                            </div>
                        @endforeach

                        </div>
                    </div>

            @if ($group['label'] != 'all')
                </div> {{-- .kanban-swimlane-content --}}
                </div> {{-- .kanban-swimlane-row --}}
            @endif

        @endforeach

    </x-global::layout.content-box>

</div>

@once @push('scripts')
<script type="text/javascript">

    jQuery(document).ready(function(){

    @if (can('tickets.edit'))
        leantime.ticketsController.initDueDateTimePickers();



        @if ($programBoard)
            {{-- Program board: columns are status types; drag persists per-project via the plugin. --}}
            var ticketStatusList = [@foreach ($allKanbanColumns as $key => $statusRow)'{{ $key }}',@endforeach];
            if (leantime.pgmProBoard && typeof leantime.pgmProBoard.initProgramKanban === 'function') {
                leantime.pgmProBoard.initProgramKanban(ticketStatusList);
            } else {
                console.warn('PgmPro board JS is not loaded; program kanban drag-and-drop is disabled.');
            }
        @else
            var ticketStatusList = [@foreach ($allTicketStates as $key => $statusRow)'{{ $key }}',@endforeach];
            leantime.ticketsController.initTicketKanban(ticketStatusList, { manualSort: {{ $isManualSort ? 'true' : 'false' }} });
        @endif

    @else
        leantime.authController.makeInputReadonly(".maincontentinner");
    @endif

    leantime.ticketsController.setUpKanbanColumns();


    (function initKanbanHorizontalScrollSync() {
        var header = document.querySelector('.kanban-column-headers');
        var rows = document.querySelectorAll('.sortableTicketList.kanbanBoard .row-fluid');
        var syncTargets = [];
        if (header) { syncTargets.push(header); }
        rows.forEach(function (r) { syncTargets.push(r); });

        // Batch via requestAnimationFrame and skip no-op writes: setting
        // scrollLeft on the other containers fires their own async scroll
        // events, which can arrive after a simple boolean guard has already
        // reset, causing a feedback loop that jitters during momentum
        // scrolling. Comparing against the target's current scrollLeft
        // before writing, and coalescing all pending syncs into a single
        // rAF tick, makes this deterministic regardless of event ordering.
        var pendingScrollLeft = null;
        var pendingSource = null;
        var rafScheduled = false;
        var expected = new Map();

        function flushSync() {
            rafScheduled = false;
            var scrollLeft = pendingScrollLeft;
            var source = pendingSource;
            syncTargets.forEach(function (el) {
                if (el !== source && el.scrollLeft !== scrollLeft) {
                    el.scrollLeft = scrollLeft;
                    expected.set(el, el.scrollLeft);
                }
            });
        }

        syncTargets.forEach(function (el) {
            el.addEventListener('scroll', function () {
                if (!window.matchMedia('(min-width: 1200px)').matches) { return; }
                var wasEcho = expected.has(el) && expected.get(el) === el.scrollLeft;
                expected.delete(el);
                if (wasEcho) { return; }
                pendingScrollLeft = el.scrollLeft;
                pendingSource = el;
                if (!rafScheduled) {
                    rafScheduled = true;
                    window.requestAnimationFrame(flushSync);
                }
            });
        });
    })();

    // Copilot review fix: the desktop-only overflow on .kanban-column-headers
    // (needed for the scroll-sync above) also clips each column's
    // "Edit label / Add column" dropdown menu, since Bootstrap 2's dropdown
    // plugin just toggles an "open" class and positions the menu with
    // ordinary `position: absolute` relative to the header -- which this
    // element now clips. Watch for that class toggle and, only while open,
    // switch the menu to `position: fixed` with live coordinates so it
    // escapes the clipping scrollport; revert on close so normal layout
    // (and the mobile/no-overflow case) is unaffected.
    (function initKanbanHeaderDropdownEscape() {
        var header = document.querySelector('.kanban-column-headers');
        if (!header) return;

        var containers = header.querySelectorAll('.inlineDropDownContainer');
        containers.forEach(function (container) {
            var menu = container.querySelector('.dropdown-menu');
            if (!menu) return;

            // position: fixed escapes the header's clipping scrollport, but
            // its coordinates are only correct at the instant it is applied.
            // If the page or the kanban board scrolls (or the window is
            // resized) while the menu is open, it would otherwise stay
            // frozen at its original spot instead of following the toggle
            // button. Reposition on every scroll (capture: true, so it also
            // catches scrolling on the header/row containers themselves,
            // which don't bubble a window scroll event) and on resize while
            // open, and stop listening as soon as it closes.
            function reposition() {
                var rect = container.getBoundingClientRect();
                menu.style.position = 'fixed';
                menu.style.top = rect.bottom + 'px';
                menu.style.left = 'auto';
                menu.style.right = (window.innerWidth - rect.right) + 'px';
                menu.style.zIndex = '1051';
            }

            function reset() {
                menu.style.position = '';
                menu.style.top = '';
                menu.style.left = '';
                menu.style.right = '';
                menu.style.zIndex = '';
            }

            function syncMenu() {
                if (window.matchMedia('(min-width: 1200px)').matches) {
                    reposition();
                } else {
                    reset();
                }
            }

            var observer = new MutationObserver(function () {
                if (container.classList.contains('open')) {
                    syncMenu();
                    window.addEventListener('scroll', syncMenu, true);
                    window.addEventListener('resize', syncMenu);
                } else {
                    reset();
                    window.removeEventListener('scroll', syncMenu, true);
                    window.removeEventListener('resize', syncMenu);
                }
            });
            observer.observe(container, { attributes: true, attributeFilter: ['class'] });
        });
    })();

        @if (isset($_GET['showTicketModal']))
            @php
                $modalUrl = $_GET['showTicketModal'] == '' ? '' : '/'.(int) $_GET['showTicketModal'];
            @endphp

        leantime.ticketsController.openTicketModalManually("{{ BASE_URL }}/tickets/showTicket{{ $modalUrl }}");
        window.history.pushState({},document.title, '{{ BASE_URL }}/tickets/showKanban');

        @endif


        @php
        foreach ($allTicketGroups as $group) {
            foreach ($group['items'] as $ticket) {
                if ($ticket['dependingTicketId'] > 0) {
        @endphp
            var startElement =  document.getElementById('subtaskLink_{{ $ticket['dependingTicketId'] }}');
            var endElement =  document.getElementById('ticket_{{ $ticket['id'] }}');


            if ( startElement != undefined && endElement != undefined) {

                var startAnchor = LeaderLine.mouseHoverAnchor({
                    element: startElement,
                    showEffectName: 'draw',
                    style: {background: 'none', backgroundColor: 'none'},
                    hoverStyle: {background: 'none', backgroundColor: 'none', cursor: 'pointer'}
                });

                var line{{ $ticket['id'] }} = new LeaderLine(startAnchor, endElement, {
                    startPlugColor: 'var(--accent1)',
                    endPlugColor: 'var(--accent2)',
                    gradient: true,
                    size: 2,
                    path: "grid",
                    startSocket: 'bottom',
                    endSocket: 'auto'
                });

                jQuery("#ticket_{{ $ticket['id'] }}").mousedown(function () {

                })
                    .mousemove(function () {

                    })
                    .mouseup(function () {
                        line{{ $ticket['id'] }}.position();
                    });

                jQuery("#ticket_{{ $ticket['dependingTicketId'] }}").mousedown(function () {

                    })
                    .mousemove(function () {


                    })
                    .mouseup(function () {
                        line{{ $ticket['id'] }}.position();

                    });

            }

        @php
                }
            }
        }
        @endphp




    });
</script>
@endpush @endonce

@endsection
