{{--
    Cards of one board column (one lane's part of it on a grouped board), and the button that gets
    the next ones. The board renders the first cards; KanbanCards::more() renders this partial again
    and htmx puts it in place of the button.

    cards        array   The to-dos to show.
    moreCards    int     How many more this column has.
    laneKey      string  The lane's value ("" without grouping).
    columnKey    string  The column's status key.
    moreCardsUrl string  Where the next cards come from; without it the board shows every card.
    printMenus   bool    False on the board, which prints the chips' menus itself after the last column.
--}}
@php
    $programBoard = $programBoard ?? false;
    // Which optional fields the cards show (#1859). Boards that don't pass a preference
    // (e.g. the program board) render the default card.
    $cardFields = ($kanbanView ?? \Leantime\Domain\Tickets\Services\KanbanViewSettings::defaults())['fields'];
    $showCardDropdowns = $cardFields['milestone'] || $cardFields['effort'] || $cardFields['priority'] || $cardFields['assignee'];
@endphp
@foreach ($cards as $row)
    <x-global::elements.card compact class="ticketBox moveable container priority-border-{{ $row['priority'] }}" id="ticket_{{ $row['id'] }}" :data-lt-parent="$row['dependingTicketId'] > 0 ? (int) $row['dependingTicketId'] : null">

        <div class="row" >
            <div class="col-md-12">

                @include('tickets::partials.ticketsubmenu', ['ticket' => $row, 'onTheClock' => $onTheClock])

                @if ($row['dependingTicketId'] > 0)
                    <small><a href="#/tickets/showTicket/{{ $row['dependingTicketId'] }}" class="form-modal">{{ $row['parentHeadline'] }}</a></small> //
                @endif
                <small><i class="fa {{ $ticketTypeIcons[strtolower($row['type'])] ?? '' }}"></i> {{ __('label.'.strtolower($row['type'])) }}</small>
                <small>#{{ $row['id'] }}</small>
                <div class="kanbanCardContent">
                    <h4><a href="#/tickets/showTicket/{{ $row['id'] }}" data-hx-get="{{ BASE_URL }}/tickets/showTicket/{{ $row['id'] }}" hx-swap="none" preload="mouseover">{{ $row['headline'] }}</a></h4>

                    {{-- Only render the description block when there IS one. The
                         20px bottom margin was inline and unconditional, so every card
                         without a description carried 20px of dead space above its
                         meta row — which is why cards in the same column sat at
                         visibly different densities. --}}
                    @if ($cardFields['description'] && trim(strip_tags((string) $row['description'])) !== '')
                    <div class="kanbanContent tw-line-clamp-3">
                        {!! $tpl->escapeMinimal($row['description']) !!}
                    </div>
                    @endif

                </div>
                <div class="tw-flex">
                @if ($cardFields['dueDate'] && $row['dateToFinish'] != '0000-00-00 00:00:00' && $row['dateToFinish'] != '1969-12-31 00:00:00')
                    <div>
                        {!! __('label.due_icon') !!}
                        <input type="text" title="{{ __('label.due') }}" value="{{ format($row['dateToFinish'])->date() }}" class="duedates secretInput" style="margin-left:0px;" data-id="{{ $row['id'] }}" name="date" />
                    </div>
                    <div>
                        @dispatchEvent('afterDates', ['ticket' => $row])
                    </div>
                @endif
                </div>
            </div>
        </div>

        <div class="clearfix" style="padding-bottom: 8px;"></div>

        @if ($showCardDropdowns)
        <div class="timerContainer " id="timerContainer-{{ $row['id'] }}" >

                @if ($cardFields['milestone'])
                {{-- The menu of a milestone leaves itself out, so it is printed for that card alone. --}}
                <x-tickets::chip-milestone class="firstDropdown" :shared-menu="strtolower((string) $row['type']) === 'milestone' ? '' : 'milestone'" :ticket-id="$row['id']" :milestone-id="$row['milestoneid']" :headline="$row['milestoneHeadline'] ?? ''" :color="$row['milestoneColor'] ?? ''" :milestones="$milestones" />
                @endif


            @if ($cardFields['effort'] && $row['storypoints'] != '' && $row['storypoints'] > 0)
                <x-tickets::chip-effort shared-menu="effort" :ticket-id="$row['id']" :storypoints="$row['storypoints']" :efforts="$efforts" />
            @endif


            @if ($cardFields['priority'])
            <x-tickets::chip-priority shared-menu="priority" :ticket-id="$row['id']" :priority="$row['priority']" :priorities="$priorities" />
            @endif


            @if ($cardFields['assignee'])
            <x-tickets::chip-user class="right lastDropdown dropRight" shared-menu="user" :float="true" :show-name="false" :compact="true" :ticket-id="$row['id']" :editor-id="$row['editorId']" :editor-name="$row['editorFirstname'] ?? ''" :users="$users" :collaborators="$row['collaboratorPreview'] ?? []" :collaborator-overflow="$row['collaboratorOverflow'] ?? 0" />
            @endif

        </div>
        <div class="clearfix"></div>
        @endif

        @if ($programBoard)
            {{-- Cross-project board: columns are semantic stages, so give each card a
                 dropdown of its OWN project's real statuses (e.g. "Blocked") to set the
                 detailed status directly. patchTicket writes a key valid in that project,
                 so it stays orphan-safe. Also show which project the task belongs to. --}}
            @php $rowProjectStatuses = $statusLabelsByProject[$row['projectId']] ?? []; @endphp
            @php $rowProjectStatus = $rowProjectStatuses[$row['status']] ?? null; @endphp
            <div style="margin-top:4px;">
                <x-tickets::chip-status style="display:inline-block;" :shared-menu="'status-'.$row['projectId']" :ticket-id="$row['id']" :status="$row['status']" :labels="$rowProjectStatuses" />
                <small class="tw-text-[var(--secondary-font-color)]">{{ $tpl->escape($row['projectName'] ?? '') }}</small>
            </div>
        @endif

        @php
            $showComments = $cardFields['comments'] && $row['commentCount'] > 0;
            $showSubtasks = $cardFields['subtasks'] && $row['subtaskCount'] > 0;
            $showTags = $cardFields['tags'] && $row['tags'] != '';
            $showSprint = $cardFields['sprint'] && ! empty($row['sprintName']);
        @endphp
        @if ($showComments || $showSubtasks || $showTags || $showSprint)
        <div class="row">
            <div class="col-md-12 border-top" style="white-space: nowrap;">
                @if ($showSprint)
                    <span title="{{ __('label.sprint') }}"><i class="fa fa-bars-progress" aria-hidden="true"></i> {{ $row['sprintName'] }}</span>&nbsp;
                @endif

                @if ($showComments)
                    <a href="#/tickets/showTicket/{{ $row['id'] }}" aria-label="{{ sprintf(__($row['commentCount'] == 1 ? 'label.comment_count_one' : 'label.comment_count'), $row['commentCount']) }}"><span class="fa-regular fa-comments" aria-hidden="true"></span> {{ $row['commentCount'] }}</a>&nbsp;
                @endif

                @if ($showSubtasks)
                    <a id="subtaskLink_{{ $row['id'] }}" href="#/tickets/showTicket/{{ $row['id'] }}" class="subtaskLineLink" aria-label="{{ sprintf(__($row['subtaskCount'] == 1 ? 'label.subtask_count_one' : 'label.subtask_count'), $row['subtaskCount']) }}"> <span class="fa fa-diagram-successor" aria-hidden="true"></span> {{ $row['subtaskCount'] }}</a>&nbsp;
                @endif
                @if ($showTags)
                    @php $tagsArray = explode(',', $row['tags']); @endphp
                    <x-global::actions.dropdown variant="panel" as="span" class="dropdown" menu-as="ul" :aria-label="sprintf(__(count($tagsArray) === 1 ? 'label.tag_count_one' : 'label.tag_count'), count($tagsArray))">
                        <x-slot:trigger><i class="fa fa-tags" aria-hidden="true"></i> {{ count($tagsArray) }}</x-slot:trigger>
                        <li style="padding:10px"><x-global::elements.tag-list :tags="$tagsArray" /></li>
                    </x-global::actions.dropdown>
                @endif

            </div>

        </div>
        @endif

    </x-global::elements.card>
@endforeach
@if ($moreCards > 0)
    {{-- Without grouping it also loads on its own when it scrolls into view. Not on a grouped board:
         a lane that grows by itself would keep pushing away the lane the person is scrolling to.
         data-lt-more-cards: the counts add these to the cards on the page. --}}
    <x-global::forms.button inputType="button" contentRole="link" class="kanbanMoreCards" data-lt-more-cards="{{ $moreCards }}"
            hx-post="{{ $moreCardsUrl }}"
            hx-vals="{{ json_encode(['projectId' => $kanbanViewProjectId, 'sprint' => (string) ($searchCriteria['sprint'] ?? ''), 'lane' => $laneKey, 'column' => $columnKey]) }}"
            hx-trigger="{{ in_array($searchCriteria['groupBy'] ?? '', ['', 'all'], true) ? 'click, intersect once' : 'click' }}" hx-sync="this:drop" hx-target="this" hx-swap="outerHTML">{{ sprintf(__('links.show_more_cards'), min($moreCards, \Leantime\Domain\Tickets\Support\KanbanCells::NEXT_CARDS)) }}</x-global::forms.button>
@endif
@if ($printMenus ?? true)
    {{-- The chips' menus, printed once for these cards; core/chips.js fills a menu when it opens. --}}
    @stack('chip-menus')
@endif
