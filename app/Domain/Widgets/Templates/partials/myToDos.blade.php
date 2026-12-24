@props([
    'includeTitle' => true,
    'tickets' => [],
    'onTheClock' => false,
    'groupBy' => '',
    'allProjects' => [],
    'allAssignedprojects' => [],
    'newTodoProjects' => [],
    'projectFilter' => '',
])

@php
    // Helper function to count tickets recursively
    if (!function_exists('countTicketsRecursive')) {
        function countTicketsRecursive($tickets) {
            $count = count($tickets);

            foreach ($tickets as $ticket) {
                if (!empty($ticket['children'])) {
                    $count += countTicketsRecursive($ticket['children']);
                }
            }

            return $count;
        }
    }
@endphp

{{-- A refresh keeps the to-dos already loaded: the limit (#todoLoadMore) grows with each "load more"
     and when a closed group is opened.
     Forms and filters in here redraw the whole widget and carry hx-sync="#yourToDoContainer:replace":
     they stop a refresh that is still on its way. Otherwise that refresh would replace the widget
     first, and their own answer (the new to-do) would have no place left on the page.
     queue:none belongs to that: a second refresh waiting in line would start the moment the first is
     stopped and still win. hx-disabled-elt keeps a double click on Save from adding the to-do twice. --}}
<div id="yourToDoContainer"
     hx-get="{{BASE_URL}}/widgets/myToDos/get"
     hx-include="#todoLoadMore [name=limit]"
     hx-disinherit="hx-include"
     hx-trigger="{{ \Leantime\Domain\Tickets\Events\TicketCreated::CLIENT_EVENT }} from:body queue:none, {{ \Leantime\Domain\Tickets\Events\TicketUpdated::CLIENT_EVENT }} from:body queue:none, {{ \Leantime\Domain\Tickets\Events\TicketDeleted::CLIENT_EVENT }} from:body queue:none, {{ \Leantime\Domain\Tickets\Events\SubtasksUpdated::CLIENT_EVENT }} from:body queue:none"
     class="clear"
     hx-swap="outerHTML"
     hx-ext="json-enc"
     hx-indicator="#todoWidgetLoader"
     data-group-by="{{ $groupBy }}"
>

    {{-- The loader lives INSIDE the swapped container: #yourToDoContainer swaps with outerHTML and
         the response re-includes this partial, so a sibling loader would accumulate a duplicate
         #todoWidgetLoader on every refresh. Inside the target, the swap replaces it cleanly. --}}
    <div id="todoWidgetLoader" class="htmx-indicator full-width-loader">
        <div class="indeterminate"></div>
    </div>

    <div class="clear" style="position:absolute; top:10px; right:35px;">

        @dispatchEvent("beforeTodoWidgetGroupByDropdown")

        <x-global::actions.dropdown variant="filter" menu-class="pull-right" class="left" :ariaLabel="__('text.group_by')">
            <x-slot:trigger class="btn-link btn-round-icon f-right" data-tippy-content="{{ __('text.group_by') }}"><span class="fa-solid fa-diagram-project" aria-hidden="true"></span></x-slot:trigger>
            <li class="nav-header">{!! __("text.group_by") !!}</li>
            <li>
                <span class="radio">
                    <input type="radio" name="groupBy"
                           @if($groupBy == "time") checked='checked' @endif
                           value="time" id="groupByDate"
                           hx-get="{{BASE_URL}}/widgets/myToDos/get"
                           hx-trigger="click"
                           hx-target="#yourToDoContainer"
                           hx-sync="#yourToDoContainer:replace"
                           hx-swap="outerHTML"
                           hx-indicator="#todoWidgetLoader"
                           style="margin-top:4px;"
                           hx-vals='{"projectFilter": "{{ $projectFilter }}", "groupBy": "time" }'
                    />
                    <label for="groupByDate">{!! __("label.dates") !!}</label>
                </span>
            </li>
            <li>
                <span class="radio">
                    <input type="radio"
                           name="groupBy"
                           @if($groupBy == "project") checked='checked' @endif
                           value="project" id="groupByProject"
                           hx-get="{{BASE_URL}}/widgets/myToDos/get"
                           hx-trigger="click"
                           hx-target="#yourToDoContainer"
                           hx-sync="#yourToDoContainer:replace"
                           hx-swap="outerHTML"
                           hx-indicator="#todoWidgetLoader"
                           style="margin-top:4px;"
                           hx-vals='{"projectFilter": "{{ $projectFilter }}", "groupBy": "project" }'
                    />
                    <label for="groupByProject">{!! __("label.project") !!}</label>
                </span>
            </li>
            <li>
                <span class="radio">
                    <input type="radio"
                           name="groupBy"
                           @if($groupBy == "priority") checked='checked' @endif
                           value="priority" id="groupByPriority"
                           hx-get="{{BASE_URL}}/widgets/myToDos/get"
                           hx-trigger="click"
                           hx-target="#yourToDoContainer"
                           hx-sync="#yourToDoContainer:replace"
                           hx-swap="outerHTML"
                           hx-indicator="#todoWidgetLoader"
                           style="margin-top:4px;"
                           hx-vals='{"projectFilter": "{{ $projectFilter }}", "groupBy": "priority" }'
                    />
                    <label for="groupByPriority">{!! __("label.priority") !!}</label>
                </span>
            </li>

        </x-global::actions.dropdown>
        <x-global::actions.dropdown variant="filter" menu-class="pull-right" class="left" :ariaLabel="__('label.filter')">
            <x-slot:trigger class="btn-link btn-round-icon f-right">
                <i class="fas fa-filter" aria-hidden="true"></i>
                @if($projectFilter != '')
                    <span class='badge badge-primary'>1</span>
                @endif
            </x-slot:trigger>
            <li class="nav-header">{!! __("text.filter") !!}</li>
            <li
                @if($projectFilter == '')
                    class='active'
                @endif
            ><a href=""
                hx-get="{{BASE_URL}}/widgets/myToDos/get"
                hx-trigger="click"
                hx-target="#yourToDoContainer"
                hx-sync="#yourToDoContainer:replace"
                hx-swap="outerHTML"
                hx-indicator="#todoWidgetLoader"
                hx-vals='{"projectFilter": "all", "groupBy": "{{ $groupBy }}" }'

                >{{ __('labels.all_projects') }}

                </a></li>

            @if($allAssignedprojects)
                @foreach($allAssignedprojects as $project)
                    <li
                        @if($projectFilter == $project['id'])
                            class='active'
                        @endif
                    ><a href=""
                        hx-get="{{BASE_URL}}/widgets/myToDos/get"
                        hx-trigger="click"
                        hx-target="#yourToDoContainer"
                        hx-sync="#yourToDoContainer:replace"
                        hx-swap="outerHTML"
                        hx-indicator="#todoWidgetLoader"
                        hx-vals='{"projectFilter": "{{ $project['id'] }}", "groupBy": "{{ $groupBy }}" }'
                        >{{ $project['name'] }}</a></li>
                @endforeach
            @endif


        </x-global::actions.dropdown>

        @dispatchEvent("afterTodoWidgetGroupByDropdown")

    </div>

    <div class="tw-flex tw-flex-col">

        <div class="">
            @if($tickets !== null && count($tickets) == 0)

                <div class='center'>
                    <div style='width:30%' class='svgContainer'>
                        {!! file_get_contents(ROOT . "/dist/images/svg/undraw_a_moment_to_relax_bbpa.svg") !!}
                    </div>
                    <br/>
                    <h4>{{ $newTodoProjects === [] ? __("text.no_tasks_assigned_view_only") : __("text.no_tasks_assigned") }}</h4>
                    @if ($newTodoProjects !== [])
                    <x-global::actions.add-toggle for="quickAddForm-emptyGroup" class="tw-inline-flex" />

                    <x-global::actions.add-panel id="quickAddForm-emptyGroup" class="quickAddForm"
                         style="margin-bottom:15px; padding-bottom:5px; padding-left:5px;">
                        <form method="post"
                              hx-post="{{ BASE_URL }}/widgets/myToDos/addTodo"
                              hx-target="#yourToDoContainer"
                              hx-sync="#yourToDoContainer:replace"
                              hx-disabled-elt="find [type=submit]"
                              hx-swap="outerHTML"
                              hx-indicator="#todoWidgetLoader">
                            <div class="tw-flex tw-flex-row tw-gap-2">
                                <div class="tw-flex-grow">
                                    <x-global::forms.text-input variant="headline" name="headline"
                                           style="font-size:var(--base-font-size)"
                                           placeholder="{{ __('input.placeholders.what_are_you_working_on') }}" />
                                    <input type="hidden" name="quickadd" value="true"/>
                                </div>
                                <div>
                                    {{-- A strategy or program isn't listed (#4015): ask instead of preselecting the first project. --}}
                                    @php $projectPicked = collect($newTodoProjects)->contains('id', session('currentProject')); @endphp
                                    <x-global::forms.select name="projectId" :required="! $projectPicked">
                                        @unless ($projectPicked)
                                            <option value="" selected disabled>{{ __('input.placeholders.choose_project') }}</option>
                                        @endunless
                                        @foreach($newTodoProjects as $project)
                                            <option value="{{ $project['id']  }}"

                                                {{ (session('currentProject') == $project['id'] ) ? 'selected' : '' }}
                                            >{{ $project["name"]  }}</option>
                                        @endforeach
                                    </x-global::forms.select>
                                </div>
                                <div>
                                    <input type="hidden" name="milestone" value=""/>
                                    <input type="hidden" name="status" value="3"/>
                                    <input type="hidden" name="priority"
                                           value=""/>
                                    <input type="hidden" name="dateToFinish"
                                           value="{{ dtHelper()->userNow()->next(\Carbon\CarbonInterface::FRIDAY)->format('Y-m-d') }}"/>
                                    <x-global::forms.textarea name="description" class="description-input" style="display:none;"
                                              placeholder="{{ __('label.description') }}"></x-global::forms.textarea>
                                </div>
                                <div>
                                    <x-global::forms.button tag="input" inputType="submit" :labelText="__('buttons.save')" name="create"
                                           contentRole="primary"/>
                                    <x-global::forms.button inputType="button" data-lt-add-close>{{ __('buttons.cancel') }}</x-global::forms.button>
                                </div>
                            </div>
                        </form>
                    </x-global::actions.add-panel>
                    @endif


                </div>

            @endif

            @foreach ($tickets as $groupKey => $ticketGroup)

                @php
                    //Get first duedate if exist
                    $firstDueDate = null;
                    foreach($ticketGroup['tickets'] as $ticket) {
                        if($ticket['dateToFinish'] != '0000-00-00' && $ticket['dateToFinish'] != '1969-12-31 00:00:00') {
                            if($firstDueDate == null || $ticket['dateToFinish'] < $firstDueDate) {
                                $firstDueDate = $ticket['dateToFinish'];
                            }
                        }
                    }
                @endphp

                {{-- data-lt-add-scope: pointing at the group shows its "+" (as on the kanban columns). --}}
                <x-global::elements.accordion :id="\Leantime\Domain\Tickets\Services\Tickets::todoGroupId($groupKey, $loop->index)" open :count="$ticketGroup['total'] ?? count($ticketGroup['tickets'])" class="todo-group" data-todo-group="{{ $groupKey }}" data-lt-add-scope="">
                    <x-slot:title>{!! __($ticketGroup["labelName"]) !!}</x-slot:title>
                    <x-slot:actions>
                        @if ($newTodoProjects !== [])
                            <x-global::actions.add-toggle :for="'quickAddForm-'.$groupKey" variant="icon" reveal="hover" />
                        @endif
                    </x-slot:actions>
                        @if ($newTodoProjects !== [])
                        <x-global::actions.add-panel :id="'quickAddForm-'.$groupKey" class="quickAddForm"
                             style="margin-bottom:15px; padding-bottom:5px; padding-left:5px;">
                            <form method="post"
                                  hx-post="{{ BASE_URL }}/widgets/myToDos/addTodo"
                                  hx-target="#yourToDoContainer"
                                  hx-sync="#yourToDoContainer:replace"
                                  hx-disabled-elt="find [type=submit]"
                                  hx-swap="outerHTML"
                                  hx-indicator="#todoWidgetLoader">
                                <div class="tw-flex tw-flex-row tw-gap-2">
                                    <div class="tw-flex-grow">
                                        <x-global::forms.text-input variant="headline" name="headline"
                                               style="font-size:var(--base-font-size)"
                                               placeholder="{{ __('input.placeholders.what_are_you_working_on') }}" />
                                        <input type="hidden" name="quickadd" value="true"/>
                                    </div>
                                    <div>
                                        {{-- A strategy or program isn't listed (#4015): ask instead of preselecting the first project. --}}
                                        @php $projectPicked = collect($newTodoProjects)->contains('id', $groupBy === "project" ? $groupKey : session('currentProject')); @endphp
                                        <x-global::forms.select name="projectId" :required="! $projectPicked">
                                            @unless ($projectPicked)
                                                <option value="" selected disabled>{{ __('input.placeholders.choose_project') }}</option>
                                            @endunless
                                            @foreach($newTodoProjects as $project)
                                                <option value="{{ $project['id']  }}"

                                                    {{ (($groupBy === "project" && $project['id'] == $groupKey) || ($groupBy !== "project" && session('currentProject') == $groupKey)) ? 'selected' : '' }}
                                                >{{ $project["name"]  }}</option>
                                            @endforeach
                                        </x-global::forms.select>
                                    </div>
                                    <div>
                                        <input type="hidden" name="milestone" value=""/>
                                        <input type="hidden" name="status" value="3"/>
                                        <input type="hidden" name="priority"
                                               value="{{ $groupBy === "priority" ? $groupKey : '' }}"/>

                                        @php
                                            $dueDate = '';
                                            if($groupKey === 'thisWeek'){
                                                $dueDate = dtHelper()->userNow()->next('Friday')->formatDateForUser();
                                            }else if($groupKey === 'overdue'){
                                                $dueDate = dtHelper()->userNow()->subtract("3 days")->formatDateForUser();
                                            }
                                        @endphp
                                        <input type="hidden" name="dateToFinish"
                                               value="{{ $dueDate }}"/>
                                        <x-global::forms.textarea name="description" class="description-input" style="display:none;"
                                                  placeholder="{{ __('label.description') }}"></x-global::forms.textarea>
                                    </div>
                                    <div>
                                        <x-global::forms.button tag="input" inputType="submit" :labelText="__('buttons.save')" name="create"
                                               contentRole="primary"/>
                                        <x-global::forms.button inputType="button" data-lt-add-close>{{ __('buttons.cancel') }}</x-global::forms.button>
                                    </div>
                                </div>
                            </form>
                        </x-global::actions.add-panel>
                        @endif

                        <div class="sortable-list" data-container-type="section" data-group-key="{{ $groupKey }}" style="padding-left:5px;">
                            @if ($ticketGroup['closed'] ?? false)
                                {{-- A closed group has no to-dos on the page yet. Opening it loads them into this list
                                     only, so an "add" form that opened the group stays as it is. It sends the rows
                                     shown at that moment, one group after another, so the loaded ones stay. --}}
                                <div class="tw-text-center tw-py-4 tw-text-sm tw-text-gray-500"
                                     hx-get="{{ BASE_URL }}/widgets/myToDos/get"
                                     hx-trigger="intersect once"
                                     hx-target="closest .sortable-list"
                                     hx-swap="outerHTML"
                                     hx-select="[data-todo-group='{{ $groupKey }}'] .sortable-list[data-container-type='section']"
                                     hx-select-oob="#todoLoadMore"
                                     hx-include="#todoLoadMore [name=shown]"
                                     hx-sync="#yourToDoContainer:queue all"
                                     hx-vals="{{ json_encode(['openGroup' => (string) $groupKey, 'groupBy' => $groupBy, 'projectFilter' => (string) $projectFilter]) }}">
                                    {{ __('text.loading_more_tasks') }}
                                </div>
                            @endif
                            @foreach ($ticketGroup['tickets'] as $row)
                                @include('widgets::partials.todoItem', ['ticket' => $row, 'statusLabels' => $statusLabels, 'onTheClock' => $onTheClock, 'tpl' => $tpl, 'level' => 0, 'groupKey' => $groupKey])
                            @endforeach
                        </div>

                </x-global::elements.accordion>

            @endforeach

        </div>

        <div id="todoLoadMore">
        <input type="hidden" name="limit" value="{{ (int) ($limit ?? 0) }}" />
        <input type="hidden" name="shown" value="{{ (int) ($shownRows ?? 0) }}" />
        @if(isset($hasMoreTickets) && $hasMoreTickets === true)
            <!-- Global Load more trigger for infinite scroll -->
            <div id="global-load-more"
                 class="load-more-trigger"
                 hx-get="{{ BASE_URL }}/widgets/myToDos/loadMore"
                 hx-trigger="intersect once"
                 hx-target="#yourToDoContainer"
                 hx-swap="outerHTML"
                 hx-vals='{"limit": {{ $limit }}, "groupBy": "{{ $groupBy }}", "projectFilter": "{{ $projectFilter }}"}'>
                <div class="tw-text-center tw-py-4">
                    <div class="htmx-indicator">
                        <div class="indeterminate"></div>
                    </div>
                    <div class="tw-text-sm tw-text-gray-500">
                        {{ __('text.loading_more_tasks') }}
                    </div>
                </div>
            </div>
        @endif
        </div>

    </div>

    @dispatchEvent('afterTodoListWidgetBox')


    <script type="text/javascript">

        @dispatchEvent('scripts.afterOpen')


        jQuery(document).ready(function () {

            console.debugging = true;
            console.debug = function () {
                if (!console.debugging) return;
                console.log.apply(this, arguments);
            };

            var sortableEnabled = {{ $tpl->dispatchFilter('todoWidgetSortableEnabled', 'true') ? 'true' : 'false' }};

            @if(session('userdata.id') != null)
                leantime.ticketsController.initDueDateTimePickers();


                if(sortableEnabled) {

                    // Initialize the sortable lists for hierarchical tasks
                    jQuery('.sortable-list').nestedSortable();

                }

            @else
                if(sortableEnabled) {
                    leantime.authController.makeInputReadonly(".maincontentinner");
                }
            @endif
        });

        // Register once: this script lives inside #yourToDoContainer, which re-swaps on
        // every ticket event, so an unguarded htmx.onLoad stacked a new handler per refresh.
        if (!window.leantime._todoSortableOnLoadRegistered) {
            window.leantime._todoSortableOnLoadRegistered = true;
            htmx.onLoad(function (content) {
                jQuery('.sortable-list').nestedSortable();
                // A closed group that was opened: its to-dos came in without this script.
                if (content && content.matches && content.matches('.sortable-list')) {
                    leantime.ticketsController.initDueDateTimePickers();
                }
            });
        }


    </script>

    <script>

        // Inline title editing on each to-do (the add "+" and its forms are core/addToggle.js).
        jQuery(document).ready(function () {
            initTitleEditing();
        });

        // Register once (see note above — same re-swap handler-leak applies here).
        if (!window.leantime._todoTitleEditingOnLoadRegistered) {
            window.leantime._todoTitleEditingOnLoadRegistered = true;
            htmx.onLoad(function () {
                initTitleEditing();
            });
        }

        function initTitleEditing() {
            jQuery('.ticket-title').each(function(){

                let currentTitle = jQuery(this);
                jQuery(this).hover(function () {
                    jQuery(this).find(".edit-button").show();
                },
                    function(){
                        jQuery(this).find(".edit-button").hide();

                });

                jQuery(this).find(".edit-button").click(function() {
                    currentTitle.find(".edit-button").hide();
                    currentTitle.find('.title-text').hide();
                    currentTitle.find('.edit-form').show();
                });

                jQuery(this).find(".edit-form .cancel-edit-task").click(function() {
                    currentTitle.find('.title-text').show();
                    currentTitle.find('.edit-form').hide();
                });

            });

        }

    </script>

</div>
