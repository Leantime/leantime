{{--
    The Details box of the to-do window. Rows with a value show; the others wait under "Add Field", and each of them can be taken out again.
    Nothing here is saved before Save (Tickets/Js/todoWindow.js): it reads the chips, [data-todo-save-field]
    and [data-todo-date]. A new to-do sends the same controls as one form.
--}}
@php
    $chipId = $isNew ? 'new' : $ticket->id;
    $chipAdapter = 'todo-draft';
    $isSet = fn ($value) => $value !== null && $value !== '' && $value !== [] && (string) (is_array($value) ? 'x' : $value) !== '0';

    $editor = collect($users)->first(fn ($user) => (string) $user['id'] === (string) $ticket->editorId);
    $editorName = $editor !== null
        ? $editor['firstname'].' '.$editor['lastname']
        : ($isNew ? '' : trim(($ticket->editorFirstname ?? '').' '.($ticket->editorLastname ?? '')));
    $me = (string) (int) session('userdata.id');
    $mayAssignMe = collect($users)->contains(fn ($user) => (string) $user['id'] === $me);
    $currentSprint = collect($sprints ?: [])->first(fn ($row) => (string) $row->id === (string) $ticket->sprint);
    $collaborators = array_map('strval', $ticket->collaborators ?? []);
    $currentType = strtolower((string) ($ticket->type ?? '')) ?: 'task';

    // A due date without a time is stored as the end of that day; show a time only when one was picked.
    $dueTime = format($ticket->dateToFinish)->time24();
    $fromTime = format($ticket->editFrom)->time24();
    $toTime = format($ticket->editTo)->time24();
    $dueTime = $dueTime === '23:59' ? '' : $dueTime;
    $fromTime = $fromTime === '00:00' ? '' : $fromTime;
    $toTime = $toTime === '23:59' ? '' : $toTime;

    $canLogTime = ! $isNew && can('timesheets.create')
        && app(\Leantime\Core\Modules\ProjectModules::class)->isEnabled('timesheets', (int) $ticket->projectId);
    $loggedHours = $canLogTime ? round((float) $timesheetsAllHours, 2) : 0;
    $plannedHours = is_numeric($ticket->planHours) ? (float) $ticket->planHours : 0;
    $hoursLeft = is_numeric($ticket->hourRemaining) && (float) $ticket->hourRemaining > 0 ? $ticket->hourRemaining : '';

    // What each row shows, and whether it has something to show. A new to-do starts with the three
    // people pick most.
    $filled = [
        'priority' => $isSet($ticket->priority),
        'milestone' => $isSet($ticket->milestoneid) && $currentMilestone !== null,
        'effort' => $isSet($ticket->storypoints),
        'people' => $collaborators !== [],
        'tags' => trim((string) $ticket->tags) !== '',
        'planned' => format($ticket->editFrom)->date() !== '' || format($ticket->editTo)->date() !== '',
        'hours' => $plannedHours > 0 || $hoursLeft !== '' || $loggedHours > 0,
        'sprint' => $isSet($ticket->sprint) && $currentSprint !== null,
        'related' => $isSet($ticket->dependingTicketId),
        'type' => $currentType !== 'task',
    ];
    $addLabels = [
        'priority' => __('label.priority'),
        'planned' => __('todo_window.planned_time'),
        'effort' => __('label.effort'),
        'hours' => __('label.hours'),
        'people' => __('todo_window.people'),
        'milestone' => __('label.milestone'),
        'sprint' => __('label.sprint'),
        'tags' => __('label.tags'),
        'related' => __('label.related_to'),
        'type' => __('label.todo_type'),
    ];
@endphp

<x-global::elements.card class="lt-todo-details" data-todo-section="details">
    <x-slot:title><i class="fa fa-leaf" aria-hidden="true"></i> {{ __('tabs.ticketDetails') }}</x-slot:title>
    <ul class="lt-list">
        {{-- First what someone needs right now: who, when, how important, how much. Then where it belongs. --}}
        <x-global::elements.list-item lead="tile" icon="fa fa-user" tone="accent" data-todo-row="editor">
            <x-slot:title><span id="todo-label-editor">{{ __('label.editor') }}</span></x-slot:title>
            <x-slot:trailing>
                <div role="group" aria-labelledby="todo-label-editor">
                    @if ($isNew)<input type="hidden" name="editorId" value="{{ $ticket->editorId }}" />@endif
                    <x-tickets::chip-user :ticket-id="$chipId" :editor-id="$ticket->editorId" :editor-name="$editorName" :users="$users"
                        :adapter="$chipAdapter" data-lt-dropdown-float="" />
                </div>
            </x-slot:trailing>
            @if ($canEdit && $mayAssignMe)
                <x-global::forms.button inputType="button" contentRole="link" class="lt-todo-link" data-todo-assign-me="{{ $me }}" :hidden="(string) $ticket->editorId === $me">{{ __('label.assign_to_me') }}</x-global::forms.button>
            @endif
        </x-global::elements.list-item>

        <x-global::elements.list-item lead="tile" icon="fa fa-users" tone="accent" data-todo-row="people" :hidden="! $filled['people']">
            <x-slot:title>{{ __('todo_window.people') }}</x-slot:title>
            <x-slot:trailing>
                {{-- An empty multi-select posts nothing; this keeps the field in the request when adding. --}}
                @if ($isNew)<input type="hidden" name="collaborators[]" value="" />@endif
                <x-global::forms.select enhanced width="full" name="collaborators[]" id="collaborators" multiple data-todo-save-field="collaborators"
                    :aria-label="__('label.collaborators')" :data-placeholder="__('todo_window.people')" data-close-on-select="false">
                    @foreach ($users as $userRow)
                        <option value="{{ $userRow['id'] }}" @selected(in_array((string) $userRow['id'], $collaborators, true))>{{ $userRow['firstname'].' '.$userRow['lastname'] }}</option>
                    @endforeach
                </x-global::forms.select>
                @include('tickets::partials.todoWindowRemove', ['row' => 'people'])
            </x-slot:trailing>
        </x-global::elements.list-item>

        <x-global::elements.list-item lead="tile" icon="fa fa-calendar" data-todo-row="due">
            <x-slot:title><x-global::forms.label for="deadline">{{ __('label.due') }}</x-global::forms.label></x-slot:title>
            <x-slot:trailing>
                @include('tickets::partials.todoWindowDate', ['name' => 'dateToFinish', 'id' => 'deadline', 'date' => format($ticket->dateToFinish)->date(), 'timeName' => 'timeToFinish', 'timeId' => 'dueTime', 'time' => $dueTime, 'label' => __('label.due')])
            </x-slot:trailing>
        </x-global::elements.list-item>

        <x-global::elements.list-item lead="tile" icon="fa fa-temperature-high" tone="danger" data-todo-row="priority" :hidden="! $filled['priority']">
            <x-slot:title><span id="todo-label-priority">{{ __('label.priority') }}</span></x-slot:title>
            <x-slot:trailing>
                <div role="group" aria-labelledby="todo-label-priority">
                    @if ($isNew)<input type="hidden" name="priority" value="{{ $ticket->priority }}" />@endif
                    <x-tickets::chip-priority :ticket-id="$chipId" :priority="$ticket->priority" :priorities="$priorities" :float="false"
                        :adapter="$chipAdapter" data-lt-dropdown-float="" />
                </div>
                @include('tickets::partials.todoWindowRemove', ['row' => 'priority', 'value' => '', 'text' => __('label.priority_unkown')])
            </x-slot:trailing>
        </x-global::elements.list-item>

        <x-global::elements.list-item class="lt-todo-planned" lead="tile" icon="fa-regular fa-calendar-check" data-todo-row="planned" :hidden="! $filled['planned']">
            <x-slot:title>{{ __('todo_window.planned_time') }}</x-slot:title>
            <div class="lt-todo-planned-dates lt-detail-fields">
                <x-global::forms.label for="ticket-edit-from">{{ __('label.period_from') }}</x-global::forms.label>
                @include('tickets::partials.todoWindowDate', ['name' => 'editFrom', 'id' => 'ticket-edit-from', 'range' => 'from', 'date' => format($ticket->editFrom)->date(), 'timeName' => 'timeFrom', 'timeId' => 'timeFrom', 'time' => $fromTime, 'label' => __('label.working_date_from')])
                <x-global::forms.label for="ticket-edit-to">{{ __('label.period_to') }}</x-global::forms.label>
                @include('tickets::partials.todoWindowDate', ['name' => 'editTo', 'id' => 'ticket-edit-to', 'range' => 'to', 'date' => format($ticket->editTo)->date(), 'timeName' => 'timeTo', 'timeId' => 'timeTo', 'time' => $toTime, 'label' => __('label.working_date_to')])
            </div>
            @include('tickets::partials.todoWindowRemove', ['row' => 'planned'])
        </x-global::elements.list-item>

        <x-global::elements.list-item lead="tile" icon="fa fa-shirt" tone="success" data-todo-row="effort" :hidden="! $filled['effort']">
            <x-slot:title><span id="todo-label-effort">{{ __('label.effort') }}</span></x-slot:title>
            <x-slot:trailing>
                <div role="group" aria-labelledby="todo-label-effort">
                    @if ($isNew)<input type="hidden" name="storypoints" value="{{ $ticket->storypoints }}" />@endif
                    <x-tickets::chip-effort :ticket-id="$chipId" :storypoints="$ticket->storypoints" :efforts="$efforts" :float="false"
                        :adapter="$chipAdapter" data-lt-dropdown-float="" />
                </div>
                @include('tickets::partials.todoWindowRemove', ['row' => 'effort', 'value' => '', 'text' => __('label.story_points_unkown')])
            </x-slot:trailing>
        </x-global::elements.list-item>

        @include('tickets::submodules.todoWindowTime')

        {{-- An item left in a strategy or program (#4015) says how to move it out. --}}
        @php
            $projectPicked = collect($allAssignedprojects ?: [])->contains(
                fn ($project) => $project['id'] == ($ticket->projectId ?? null) || $project['id'] == session('currentProject')
            );
        @endphp
        <x-global::elements.list-item lead="tile" icon="fa fa-folder" tone="info" data-todo-row="project">
            <x-slot:title><span id="todo-label-project">{{ __('label.project') }}</span></x-slot:title>
            <x-slot:trailing>
                <x-global::forms.select enhanced width="full" name="projectId" id="ticket-project" :aria-label="__('label.project')" data-todo-save-field
                    :aria-describedby="($projectHoldsTodos ?? true) ? null : 'ticket-project-help'">
                    @unless ($projectPicked)
                        <option value="" selected disabled>{{ __('input.placeholders.choose_project') }}</option>
                    @endunless
                    @foreach ($allAssignedprojects ?: [] as $project)
                        <option value="{{ $project['id'] }}" @selected($ticket->projectId == $project['id'] || (empty($ticket->projectId) && session('currentProject') == $project['id']))>{{ $project['name'] }}</option>
                    @endforeach
                </x-global::forms.select>
            </x-slot:trailing>
            @if (! ($projectHoldsTodos ?? true))<span id="ticket-project-help">{{ __('text.move_out_of_strategy_or_program') }}</span>@endif
        </x-global::elements.list-item>

        <x-global::elements.list-item lead="tile" icon="fa fa-flag" tone="info" data-todo-row="milestone" :hidden="! $filled['milestone']">
            <x-slot:title><span id="todo-label-milestone">{{ __('label.milestone') }}</span></x-slot:title>
            <x-slot:trailing>
                <div role="group" aria-labelledby="todo-label-milestone">
                    @if ($isNew)<input type="hidden" name="milestoneid" value="{{ $ticket->milestoneid }}" />@endif
                    <x-tickets::chip-milestone :ticket-id="$chipId" :milestone-id="$filled['milestone'] ? $ticket->milestoneid : ''" :headline="$currentMilestone->headline ?? ''"
                        :color="$currentMilestone->tags ?? ''" :milestones="$milestones ?: []" :float="false" :adapter="$chipAdapter" data-lt-dropdown-float="" />
                </div>
                @include('tickets::partials.todoWindowRemove', ['row' => 'milestone', 'value' => '0', 'text' => __('label.no_milestone')])
            </x-slot:trailing>
        </x-global::elements.list-item>

        <x-global::elements.list-item lead="tile" icon="fa fa-person-running" tone="info" data-todo-row="sprint" :hidden="! $filled['sprint']">
            <x-slot:title><span id="todo-label-sprint">{{ __('label.sprint') }}</span></x-slot:title>
            <x-slot:trailing>
                <div role="group" aria-labelledby="todo-label-sprint">
                    @if ($isNew)<input type="hidden" name="sprint" value="{{ $ticket->sprint }}" />@endif
                    <x-tickets::chip-sprint :ticket-id="$chipId" :sprint-id="$filled['sprint'] ? $ticket->sprint : ''" :sprint-name="$currentSprint->name ?? ''"
                        :sprints="$sprints ?: []" :float="false" :adapter="$chipAdapter" data-lt-dropdown-float="" />
                </div>
                @include('tickets::partials.todoWindowRemove', ['row' => 'sprint', 'value' => '0', 'text' => __('label.not_assigned_to_sprint')])
            </x-slot:trailing>
        </x-global::elements.list-item>

        <x-global::elements.list-item lead="tile" icon="fa fa-tag" tone="warning" data-todo-row="tags" :hidden="! $filled['tags']">
            <x-slot:title>{{ __('label.tags') }}</x-slot:title>
            <x-slot:trailing>
                <x-global::forms.tags :value="$ticket->tags" width="full" />
                @include('tickets::partials.todoWindowRemove', ['row' => 'tags'])
            </x-slot:trailing>
        </x-global::elements.list-item>

        <x-global::elements.list-item lead="tile" icon="fa fa-link" data-todo-row="related" :hidden="! $filled['related']">
            <x-slot:title>{{ __('label.related_to') }}</x-slot:title>
            <x-slot:trailing>
                <x-global::forms.select enhanced width="full" name="dependingTicketId" id="ticket-related" :aria-label="__('label.related_to')" data-todo-save-field
                    :data-lt-search-url="$moreTicketParents ? BASE_URL.'/hx/tickets/parentChoices/get?'.http_build_query(['ticketId' => (int) $ticket->id, 'projectId' => (int) $ticket->projectId]) : null">
                    <option value="">{{ __('label.not_related') }}</option>
                    @include('tickets::partials.parentChoices', ['choices' => $ticketParents, 'more' => $moreTicketParents, 'picked' => $ticket->dependingTicketId])
                </x-global::forms.select>
                @include('tickets::partials.todoWindowRemove', ['row' => 'related'])
            </x-slot:trailing>
        </x-global::elements.list-item>

        <x-global::elements.list-item lead="tile" icon="fa fa-layer-group" data-todo-row="type" :hidden="! $filled['type']">
            <x-slot:title>{{ __('label.todo_type') }}</x-slot:title>
            <x-slot:trailing>
                <x-global::forms.select enhanced width="full" id="type" name="type" :aria-label="__('label.todo_type')" data-todo-save-field>
                    @foreach ($ticketTypes as $types)
                        <option value="{{ strtolower($types) }}" @selected(strtolower($types) === $currentType)>{{ __('label.'.strtolower($types)) }}</option>
                    @endforeach
                </x-global::forms.select>
                @include('tickets::partials.todoWindowRemove', ['row' => 'type'])
            </x-slot:trailing>
        </x-global::elements.list-item>
    </ul>

    @if ($canEdit)
        {{-- Folded out: a button for every row that isn't shown, and what plugins add (repeat). Open on a new to-do. --}}
        <x-global::elements.accordion class="lt-todo-adds" :open="$isNew" data-todo-adds :title="__('todo_window.add_field')">
            <div class="lt-todo-adds-list" id="todo-adds">
                @foreach ($addLabels as $row => $label)
                    <x-global::forms.button inputType="button" contentRole="default" scale="s" data-todo-add="{{ $row }}" :hidden="$filled[$row]">+ {{ $label }}</x-global::forms.button>
                    @if ($row === 'planned')
                        <div class="lt-todo-after-dates">@dispatchEvent('afterDates', ['ticket' => $ticket])</div>
                    @endif
                @endforeach
            </div>
        </x-global::elements.accordion>
    @else
        <div class="lt-todo-adds">
            <div class="lt-todo-after-dates">@dispatchEvent('afterDates', ['ticket' => $ticket])</div>
        </div>
    @endif

    {{-- Plugin tabs: their content becomes part of the page, each under its tab's name (todoWindow.js).
         On a new to-do they are newTicketModal.ticketTabs and .ticketTabsContent: inside the window's form,
         so a plugin's fields are sent with it. --}}
    <div class="lt-todo-plugins" data-todo-plugins>
        <ul hidden data-todo-plugin-labels>@dispatchEvent('ticketTabs', ['ticket' => $ticket])</ul>
        @dispatchEvent('ticketTabsContent', ['ticket' => $ticket])
    </div>
</x-global::elements.card>
