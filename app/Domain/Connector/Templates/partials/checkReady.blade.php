{{--
    "Ready to import": what Leantime set up from the file, one short line per topic. Each line
    opens on how it will look in Leantime, built from the file's own rows. Customize changes it.
--}}
@php
    $preview = $preview ?? null;
    $structure = $structure ?? [];
    $isReimport = ($importedBefore ?? []) !== [] && ($beforeChoice ?? '') === 'update';
    // A choice that changes nothing (only archived cards or cards in list milestones have the value) isn't listed, skipped or not.
    $skippedFixes = array_values(array_filter($fixChoices['applied'] ?? [], fn ($fix) => ! empty($fix['skipped']) && empty($fix['structural'])));
    $matchedFixes = array_values(array_filter($fixChoices['applied'] ?? [], fn ($fix) => empty($fix['skipped']) && empty($fix['optional']) && empty($fix['structural'])));
    $more = fn (int $shown, int $all) => $all > $shown ? sprintf(__('text.import_ready_more'), number_format($all - $shown)) : '';
    $epics = (int) ($structure['epics'] ?? 0);
    $epicsAsMilestones = ($epicsAndSprints['epics'] ?? '') === 'milestones';
    // A Trello board's lists: statuses, or milestones with their cards inside.
    $lists = $structure['lists'] ?? [];
    $listsAs = $lists !== [] ? ($epicsAndSprints['lists'] ?? '') : '';
    $newSprints = $structure['newSprints'] ?? [];
    $createSprints = ($epicsAndSprints['newSprints'] ?? '') === 'create';
    $newProjects = $preview['projects'] ?? [];
    $unlinkedMilestones = $structure['unlinkedMilestones'] ?? [];
@endphp

<x-global::elements.section-header as="h3" :description="__($isReimport ? 'text.import_ready_reimport' : 'text.import_ready')">{{ $readyTitle }}</x-global::elements.section-header>

@if (($preview['linksLeftOut'] ?? 0) > 0)
    {{-- Milestones and parents never cross projects: say so before the import, not only after. --}}
    <x-global::feedback.alert tone="warning">
        {{ sprintf(__($preview['linksLeftOut'] === 1 ? 'text.import_ready_links_left_out_one' : 'text.import_ready_links_left_out'), number_format($preview['linksLeftOut'])) }}
    </x-global::feedback.alert>
@endif

@if (! empty($structure['clearsParents']))
    {{-- Also undoes nesting made by hand in Leantime: said before the import. --}}
    <x-global::feedback.alert tone="warning">{{ __('text.import_ready_clears_parents') }}</x-global::feedback.alert>
@endif

<x-global::elements.card class="lt-import-ready">
    @if ($isReimport)
        <x-global::elements.accordion icon="fa-solid fa-clock-rotate-left" :title="sprintf(__(count($importedBefore) === 1 ? 'label.import_ready_before_one' : 'label.import_ready_before'), number_format(count($importedBefore)))">
            <p class="lt-import-hint">{{ __('text.import_ready_before') }}</p>
        </x-global::elements.accordion>
    @endif

    @if ($newProjects !== [])
        <x-global::elements.accordion icon="fa-solid fa-briefcase" :title="count($newProjects) === 1 ? sprintf(__('label.import_ready_project_new_one'), $newProjects[0]['name']) : sprintf(__('label.import_ready_projects_new'), number_format(count($newProjects)))">
            <p class="lt-import-hint">{{ __('text.import_ready_preview') }}</p>
            <ul class="lt-list">
                @foreach ($newProjects as $newProject)
                    <x-global::elements.list-item icon="fa-solid fa-briefcase" :title="$newProject['name']">
                        {{ implode(' · ', [
                            sprintf(__($newProject['todoCount'] === 1 ? 'text.import_question_todos_one' : 'text.import_question_todos'), number_format($newProject['todoCount'])),
                            sprintf(__('text.import_ready_project_team'), implode(', ', $newProject['team'])),
                        ]) }}
                    </x-global::elements.list-item>
                @endforeach
            </ul>
            <p class="lt-import-hint">{{ __('text.import_ready_projects_new') }}</p>
        </x-global::elements.accordion>
    @endif

    @if ($listsAs === 'statuses')
        <x-global::elements.accordion icon="fa-solid fa-table-columns" :title="__('label.import_ready_lists_statuses')">
            <p class="lt-import-hint">{{ sprintf(__('text.import_ready_lists_statuses'), implode(', ', $lists)) }}</p>
            @if (($structure['leavingLists'] ?? 0) > 0)
                {{-- A re-import as statuses of a board imported as milestones before. --}}
                <p class="lt-import-hint">{{ sprintf(__(($structure['leavingLists'] === 1) ? 'text.import_ready_lists_leave_one' : 'text.import_ready_lists_leave'), number_format($structure['leavingLists'])) }}</p>
            @endif
        </x-global::elements.accordion>
    @endif

    @if (($epics > 0 || $listsAs === 'milestones') && $preview !== null)
        @if ($epicsAsMilestones || $listsAs === 'milestones')
            @php
                $milestones = $preview['milestones'];
                $milestoneTitle = count($milestones) === 1
                    ? sprintf(__('label.import_ready_milestone_one'), $milestones[0]['title'])
                    : sprintf(__($listsAs === 'milestones' ? 'label.import_ready_lists_milestones' : 'label.import_ready_milestones'), number_format(count($milestones)));
            @endphp
            <x-global::elements.accordion icon="fa-solid fa-flag" :title="$milestoneTitle">
                <p class="lt-import-hint">{{ __('text.import_ready_preview') }}</p>
                @foreach (array_slice($milestones, 0, 3) as $milestone)
                    <x-tickets::milestone-card :title="$milestone['title']" :due="$milestone['due']" :percentDone="$milestone['percentDone'] ?? 0">
                        @if ($milestone['todos'] !== [])
                            <ul class="lt-list">
                                @foreach ($milestone['todos'] as $todo)
                                    @include('connector::partials.checkTodo', ['todo' => $todo])
                                @endforeach
                            </ul>
                            @if ($more(count($milestone['todos']), $milestone['todoCount']) !== '')
                                <p class="lt-import-hint">{{ $more(count($milestone['todos']), $milestone['todoCount']) }}</p>
                            @endif
                        @endif
                    </x-tickets::milestone-card>
                @endforeach
                <p class="lt-import-hint">{{ __('text.import_ready_milestone_note') }}</p>
                @if ($listsAs === 'milestones')
                    <p class="lt-import-hint">{{ __('text.import_ready_lists_done') }}</p>
                @endif
            </x-global::elements.accordion>
        @else
            <x-global::elements.accordion icon="fa-solid fa-flag" :title="sprintf(__($epics === 1 ? 'label.import_ready_epics_todos_one' : 'label.import_ready_epics_todos'), number_format($epics))">
                <p class="lt-import-hint">{{ __('text.import_ready_epics_todos') }}</p>
            </x-global::elements.accordion>
        @endif
    @endif

    @if ($unlinkedMilestones !== [])
        {{-- Names in the Milestone column that no milestone of the row's project has: said before the import. --}}
        <x-global::elements.accordion icon="fa-solid fa-flag" :open="true" :title="count($unlinkedMilestones) === 1 ? sprintf(__('label.import_ready_milestones_unlinked_one'), $unlinkedMilestones[0]['name']) : sprintf(__('label.import_ready_milestones_unlinked'), number_format(count($unlinkedMilestones)))">
            <ul class="lt-list">
                @foreach ($unlinkedMilestones as $milestone)
                    <x-global::elements.list-item icon="fa-solid fa-flag" :title="$milestone['name']">
                        {{ $milestone['project'].' · '.sprintf(__($milestone['rows'] === 1 ? 'text.import_question_todos_one' : 'text.import_question_todos'), number_format($milestone['rows'])) }}
                    </x-global::elements.list-item>
                @endforeach
            </ul>
            <p class="lt-import-hint">{{ __('text.import_ready_milestones_unlinked') }}</p>
        </x-global::elements.accordion>
    @endif

    @if ($newSprints !== [] && $preview !== null)
        @if ($createSprints)
            <x-global::elements.accordion icon="fa-solid fa-person-running" :title="count($newSprints) === 1 ? sprintf(__('label.import_ready_sprint_one'), $newSprints[0]['name']) : sprintf(__('label.import_ready_sprints'), number_format(count($newSprints)))">
                <p class="lt-import-hint">{{ __('text.import_ready_preview') }}</p>
                <ul class="lt-list">
                    @foreach ($preview['sprints'] as $sprint)
                        <x-global::elements.list-item icon="fa-solid fa-person-running" :title="$sprint['name']">
                            {{ implode(' · ', array_filter([
                                ($sprint['startLabel'] ?? '') !== '' ? sprintf(__('text.import_ready_sprint_dates'), $sprint['startLabel'], $sprint['endLabel']) : '',
                                implode(', ', $sprint['todos']).$more(count($sprint['todos']), $sprint['todoCount']),
                            ])) }}
                        </x-global::elements.list-item>
                    @endforeach
                </ul>
                <p class="lt-import-hint">{{ __('text.import_ready_sprints_note') }}</p>
            </x-global::elements.accordion>
        @else
            <x-global::elements.accordion icon="fa-solid fa-person-running" :title="__('label.import_ready_sprints_leave')">
                <p class="lt-import-hint">{{ __('text.import_sprints_chosen_leave') }}</p>
            </x-global::elements.accordion>
        @endif
    @endif

    @if (($structure['withoutParent'] ?? 0) > 0)
        {{-- Subtasks whose parent can't be found: said before the import, not only seen after it. --}}
        <x-global::elements.accordion icon="fa-solid fa-sitemap" :title="sprintf(__($structure['withoutParent'] === 1 ? 'label.import_ready_without_parent_one' : 'label.import_ready_without_parent'), number_format($structure['withoutParent']))">
            <p class="lt-import-hint">{{ __('text.import_ready_without_parent') }}</p>
        </x-global::elements.accordion>
    @endif

    @if (($structure['completed'] ?? 0) > 0)
        {{-- Tasks completed in the tool (Asana's Completed At): done, unless kept under Customize. --}}
        @php($keepCompleted = ($structure['completedChoice'] ?? '') === 'keep')
        <x-global::elements.accordion icon="fa-solid fa-circle-check" :title="sprintf(__('label.import_ready_completed'.($keepCompleted ? '_keep' : '').($structure['completed'] === 1 ? '_one' : '')), number_format($structure['completed']))">
            <p class="lt-import-hint">{{ __($keepCompleted ? 'text.import_ready_completed_keep' : 'text.import_ready_completed') }}</p>
        </x-global::elements.accordion>
    @endif

    @if (($structure['archived'] ?? 0) > 0)
        {{-- Rows archived in the tool (Trello's archived cards): the project's Archived status. --}}
        <x-global::elements.accordion icon="fa-solid fa-box-archive" :title="sprintf(__($structure['archived'] === 1 ? 'label.import_ready_archived_one' : 'label.import_ready_archived'), number_format($structure['archived']))">
            <p class="lt-import-hint">{{ __('text.import_ready_archived') }}</p>
        </x-global::elements.accordion>
    @endif

    @if ($preview !== null && $preview['todoCount'] > 0)
        <x-global::elements.accordion icon="fa-solid fa-list-check" :title="sprintf(__($preview['todoCount'] === 1 ? 'label.import_ready_todos_one' : 'label.import_ready_todos'), number_format($preview['todoCount']))">
            <p class="lt-import-hint">{{ __('text.import_ready_preview') }}</p>
            <ul class="lt-list">
                @foreach ($preview['todos'] as $todo)
                    @include('connector::partials.checkTodo', ['todo' => $todo])
                @endforeach
            </ul>
            @if ($more(count($preview['todos']), $preview['todoCount']) !== '')
                <p class="lt-import-hint">{{ $more(count($preview['todos']), $preview['todoCount']) }}</p>
            @endif
        </x-global::elements.accordion>
    @endif

    @if ($matchedFixes !== [])
        <x-global::elements.accordion icon="fa-solid fa-right-left" :title="__('label.import_ready_matched')">
            <p class="lt-import-hint">{{ __('text.import_ready_matched') }}</p>
            <ul class="lt-list">
                @foreach ($matchedFixes as $fix)
                    <x-global::elements.list-item :icon="$kindIcons[$fix['kind']] ?? 'fa-solid fa-right-left'" :title="sprintf(__('label.import_ready_becomes'), $fix['from'], $fix['toLabel'])" />
                @endforeach
            </ul>
        </x-global::elements.accordion>
    @endif

    @if ($skippedFixes !== [])
        <x-global::elements.accordion icon="fa-solid fa-forward" :title="sprintf(__(count($skippedFixes) === 1 ? 'label.import_ready_skipped_one' : 'label.import_ready_skipped'), number_format(count($skippedFixes)))">
            <ul class="lt-list">
                @foreach ($skippedFixes as $fix)
                    <x-global::elements.list-item :icon="$kindIcons[$fix['kind']] ?? 'fa-solid fa-forward'" :title="$fix['from']">
                        {{ __('text.import_skip_result_'.$fix['kind']) }}
                    </x-global::elements.list-item>
                @endforeach
            </ul>
            <p class="lt-import-hint">{{ __('text.import_ready_skipped') }}</p>
        </x-global::elements.accordion>
    @endif
</x-global::elements.card>

<div class="lt-form-actions">
    @if (! empty($asked) || ($listsAsked ?? false))
        {{-- Back asks the last question again, keeping the answers before it. --}}
        <x-global::forms.button inputType="submit" contentRole="tertiary" form="import-back">{{ __('buttons.back') }}</x-global::forms.button>
    @else
        <x-global::forms.button inputType="submit" contentRole="tertiary" form="import-back-to-matching">{{ __('buttons.back') }}</x-global::forms.button>
    @endif
    <span class="lt-import-actions-end">
        <x-global::forms.button inputType="submit" contentRole="secondary" form="import-customize">{{ __('buttons.import_customize') }}</x-global::forms.button>
        <form method="post" action="{{ $provider->stepUrl('import', $integrationId) }}" class="lt-import-inline-form">
            {{-- Ties Import to this review: an Import from an older review imports nothing. --}}
            <input type="hidden" name="importToken" value="{{ $importToken ?? '' }}" />
            <x-global::forms.button inputType="submit" contentRole="primary">{{ $importLabel }}</x-global::forms.button>
        </form>
    </span>
</div>

<form method="post" action="{{ $provider->stepUrl('parse', $integrationId) }}" id="import-customize" hidden>
    @include('connector::partials.checkState')
    <input type="hidden" name="checkView" value="customize" />
</form>

@if (! empty($asked) || ($listsAsked ?? false))
    <form method="post" action="{{ $provider->stepUrl('parse', $integrationId) }}" id="import-back" hidden>
        @include('connector::partials.checkState')
        <input type="hidden" name="backTo" value="{{ array_key_last($asked ?? []) ?? 'lists' }}" />
    </form>
@endif
