@extends($layout)

@section('content')

@php
    $provider = $provider ?? null;
    $review = $review ?? ['columns' => [], 'rows' => [], 'total' => 0, 'problemRows' => 0, 'hiddenRows' => 0, 'hiddenProblemRows' => 0, 'counts' => [], 'projects' => [], 'resolved' => false];
    $generalProblems = $generalProblems ?? [];
    $flags = $flags ?? [];
    $integrationId = isset($integrationId) && is_numeric($integrationId) ? (int) $integrationId : null;
    $needsFix = $flags !== [];
    $counts = $review['counts'];
    // One choice changes every row with the same value; set here, before the first use.
    $fixChoices = $fixChoices ?? ['open' => [], 'applied' => []];
    $matchParams = $matchParams ?? [];
@endphp

<x-global::layout.page-header icon="fa-solid fa-circle-nodes">
    {{ __('headlines.integrations') }} / {{ $provider->name }}
</x-global::layout.page-header>

<div class="maincontent">
    <x-global::layout.content-box>
        @include('connector::submodules.importProgress', ['currentStep' => 'parse'])

        {!! $tpl->displayNotification() !!}

        <x-global::elements.section-header as="h4">{{ __('headlines.integration_review') }}</x-global::elements.section-header>

        @if ($needsFix)
            {{-- How many rows need a fix; problems about the whole file are listed here, the others sit in their cells. --}}
            <x-global::feedback.alert tone="danger" :title="$review['problemRows'] > 0
                ? sprintf(__($review['problemRows'] === 1 ? 'text.import_check_row_needs_fix' : 'text.import_check_rows_need_fix'), $review['problemRows'], $review['total'])
                : __('text.import_check_file_needs_fix')">
                {{-- With choices below, they are the quickest way to fix the rows. --}}
                {{ __($fixChoices['open'] !== [] ? 'text.integration_resolve_errors_choices' : 'text.integration_resolve_errors') }}
                @if ($generalProblems !== [])
                    <ul>
                        @foreach ($generalProblems as $problem)
                            <li>{{ $problem }}</li>
                        @endforeach
                    </ul>
                @endif
            </x-global::feedback.alert>
        @else
            @php
                // "3 new to-dos for Website Redesign. No problems found."
                $kind = in_array($entity ?? '', ['tickets', 'milestones'], true) ? $entity : 'rows';
                $parts = [];
                foreach (['new', 'updates'] as $count) {
                    if (($counts[$count] ?? 0) > 0) {
                        $parts[] = sprintf(__('text.import_check_'.$count.'_'.$kind.($counts[$count] === 1 ? '_one' : '')), number_format($counts[$count]));
                    }
                }
                // Jira epics imported as milestones: "4 new to-dos and 1 new milestone".
                foreach (['newMilestones' => 'new', 'milestoneUpdates' => 'updates'] as $count => $verb) {
                    if (($counts[$count] ?? 0) > 0) {
                        $parts[] = sprintf(__('text.import_check_'.$verb.'_milestones'.($counts[$count] === 1 ? '_one' : '')), number_format($counts[$count]));
                    }
                }
                $last = array_pop($parts);
                $summary = $parts !== [] ? sprintf(__('text.import_check_and'), implode(', ', $parts), $last) : ($last ?? '');
                if (count($review['projects']) === 1) {
                    $summary = sprintf(__('text.import_check_for'), $summary, $review['projects'][0]);
                } elseif (count($review['projects']) > 1) {
                    $summary = sprintf(__('text.import_check_for_projects'), $summary, count($review['projects']));
                }
            @endphp
            <div class="lt-lead">
                <strong>{{ sprintf(__('text.import_check_no_problems'), $summary) }}</strong>
                @if ($review['resolved'])
                    <br />{{ __('text.integration_importing') }}
                @endif
            </div>
            @if ($review['hiddenRows'] > 0)
                {{-- A long file: the table shows the first rows, the counts cover all of them. --}}
                <div class="lt-import-summary">
                    @if (($counts['assigned'] ?? 0) > 0)
                        <x-global::elements.badge>{{ sprintf(__('text.import_badge_assigned'), number_format($counts['assigned'])) }}</x-global::elements.badge>
                    @endif
                    @if (($counts['unassigned'] ?? 0) > 0)
                        <x-global::elements.badge tone="muted">{{ sprintf(__('text.import_badge_unassigned'), number_format($counts['unassigned'])) }}</x-global::elements.badge>
                    @endif
                </div>
            @endif
        @endif

        {{-- Rows an earlier import of this tool's file made to-dos or milestones from: update those, or add them again. Nothing is chosen for the person. --}}
        @php
            $importedBefore = $importedBefore ?? [];
            $beforeChoice = $beforeChoice ?? '';
            $beforeOne = count($importedBefore) === 1 ? '_one' : '';
            // What they are: "4 to-dos and 1 milestone".
            $beforeMilestones = (int) ($importedBeforeMilestones ?? 0);
            $beforeTodos = count($importedBefore) - $beforeMilestones;
            $beforeWhat = implode(__('text.import_done_also_and'), array_filter([
                $beforeTodos > 0 ? sprintf(__($beforeTodos === 1 ? 'text.import_count_tickets_one' : 'text.import_count_tickets'), $beforeTodos) : '',
                $beforeMilestones > 0 ? sprintf(__($beforeMilestones === 1 ? 'text.import_done_also_milestones_one' : 'text.import_done_also_milestones'), $beforeMilestones) : '',
            ]));
        @endphp
        @if ($importedBefore !== [])
            <form method="post" action="{{ $provider->stepUrl('parse', $integrationId) }}" class="lt-import-before">
                @foreach (($matchParams ?? []) as $name => $value)
                    @continue($name === 'importedBefore')
                    <input type="hidden" name="{{ $name }}" value="{{ $value }}" />
                @endforeach
                @foreach (($fixChoices['applied'] ?? []) as $fix)
                    <input type="hidden" name="fixes[{{ $fix['key'] }}][column]" value="{{ $fix['column'] }}" />
                    <input type="hidden" name="fixes[{{ $fix['key'] }}][from]" value="{{ $fix['from'] }}" />
                    <input type="hidden" name="fixes[{{ $fix['key'] }}][to]" value="{{ $fix['to'] }}" />
                @endforeach
                @php
                    $shownKeys = implode(', ', array_slice($importedBefore, 0, 5)).(count($importedBefore) > 5 ? ', …' : '');
                @endphp
                <x-global::elements.section-header as="h5" :description="sprintf(__('text.import_before_help'.$beforeOne), count($importedBefore), $shownKeys, $beforeWhat)">{{ __('headlines.import_before') }}</x-global::elements.section-header>
                @if ($beforeChoice !== '')
                    <p>
                        <i class="fa fa-circle-check" aria-hidden="true"></i>
                        {{ sprintf(__('text.import_before_chosen_'.$beforeChoice.$beforeOne), $beforeWhat) }}
                        <x-global::forms.button inputType="submit" contentRole="link" name="importedBefore" value="{{ $beforeChoice === 'update' ? 'new' : 'update' }}">{{ __('buttons.import_before_switch_'.$beforeChoice.$beforeOne) }}</x-global::forms.button>
                    </p>
                @else
                    <div class="lt-import-before-actions">
                        <x-global::forms.button inputType="submit" contentRole="secondary" name="importedBefore" value="update">{{ __('buttons.import_before_update'.$beforeOne) }}</x-global::forms.button>
                        <x-global::forms.button inputType="submit" contentRole="secondary" name="importedBefore" value="new">{{ __('buttons.import_before_new'.$beforeOne) }}</x-global::forms.button>
                    </div>
                @endif
            </form>
        @endif

        {{-- A tool's structure: what Jira's epics become, sub-tasks, and sprints Leantime doesn't have yet. Nothing is chosen for the person. --}}
        @php
            $structure = ($structure ?? []) + ['epics' => 0, 'epicChoice' => '', 'inMilestones' => 0, 'subtasks' => 0, 'withoutParent' => 0, 'newSprints' => [], 'sprintChoice' => ''];
        @endphp
        @if ($structure['epics'] > 0)
            <form method="post" action="{{ $provider->stepUrl('parse', $integrationId) }}" class="lt-import-before">
                @foreach (($matchParams ?? []) as $name => $value)
                    @continue($name === 'importEpics')
                    <input type="hidden" name="{{ $name }}" value="{{ $value }}" />
                @endforeach
                @foreach (($fixChoices['applied'] ?? []) as $fix)
                    <input type="hidden" name="fixes[{{ $fix['key'] }}][column]" value="{{ $fix['column'] }}" />
                    <input type="hidden" name="fixes[{{ $fix['key'] }}][from]" value="{{ $fix['from'] }}" />
                    <input type="hidden" name="fixes[{{ $fix['key'] }}][to]" value="{{ $fix['to'] }}" />
                @endforeach
                <x-global::elements.section-header as="h5" :description="sprintf(__($structure['epics'] === 1 ? 'text.import_epics_help_one' : 'text.import_epics_help'), $structure['epics'])">{{ __('headlines.import_epics') }}</x-global::elements.section-header>
                @if ($structure['epicChoice'] !== '')
                    <p>
                        <i class="fa fa-circle-check" aria-hidden="true"></i>
                        {{ $structure['epicChoice'] === 'milestones'
                            ? sprintf(__($structure['inMilestones'] === 1 ? 'text.import_epics_chosen_milestones_one' : 'text.import_epics_chosen_milestones'), $structure['inMilestones'])
                            : __('text.import_epics_chosen_todos') }}
                        <x-global::forms.button inputType="submit" contentRole="link" name="importEpics" value="{{ $structure['epicChoice'] === 'milestones' ? 'todos' : 'milestones' }}">{{ __('buttons.import_epics_switch_'.$structure['epicChoice']) }}</x-global::forms.button>
                    </p>
                @else
                    <div class="lt-import-before-actions">
                        <x-global::forms.button inputType="submit" contentRole="secondary" name="importEpics" value="milestones">{{ __('buttons.import_epics_milestones') }}</x-global::forms.button>
                        <x-global::forms.button inputType="submit" contentRole="secondary" name="importEpics" value="todos">{{ __('buttons.import_epics_todos') }}</x-global::forms.button>
                    </div>
                @endif
            </form>
        @endif

        @if ($structure['subtasks'] > 0 || $structure['withoutParent'] > 0)
            <x-global::feedback.alert tone="info">
                @if ($structure['subtasks'] > 0)
                    <p>{{ sprintf(__($structure['subtasks'] === 1 ? 'text.import_subtasks_linked_one' : 'text.import_subtasks_linked'), $structure['subtasks']) }}</p>
                @endif
                @if ($structure['withoutParent'] > 0)
                    <p>{{ sprintf(__($structure['withoutParent'] === 1 ? 'text.import_subtasks_without_parent_one' : 'text.import_subtasks_without_parent'), $structure['withoutParent']) }}</p>
                @endif
            </x-global::feedback.alert>
        @endif

        @if ($structure['newSprints'] !== [])
            <form method="post" action="{{ $provider->stepUrl('parse', $integrationId) }}" class="lt-import-before">
                @foreach (($matchParams ?? []) as $name => $value)
                    @continue($name === 'newSprints')
                    <input type="hidden" name="{{ $name }}" value="{{ $value }}" />
                @endforeach
                @foreach (($fixChoices['applied'] ?? []) as $fix)
                    <input type="hidden" name="fixes[{{ $fix['key'] }}][column]" value="{{ $fix['column'] }}" />
                    <input type="hidden" name="fixes[{{ $fix['key'] }}][from]" value="{{ $fix['from'] }}" />
                    <input type="hidden" name="fixes[{{ $fix['key'] }}][to]" value="{{ $fix['to'] }}" />
                @endforeach
                @php $sprintCount = count($structure['newSprints']); @endphp
                <x-global::elements.section-header as="h5" :description="sprintf(__($sprintCount === 1 ? 'text.import_sprints_help_one' : 'text.import_sprints_help'), $sprintCount)">{{ __('headlines.import_new_sprints') }}</x-global::elements.section-header>
                <ul>
                    @foreach ($structure['newSprints'] as $sprint)
                        <li>{{ sprintf(__($sprint['rows'] === 1 ? 'text.import_sprint_line_one' : 'text.import_sprint_line'), $sprint['name'], $sprint['project'], $sprint['rows'], \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', $sprint['start'], dtHelper()->userNow()->getTimezone())->formatDateForUser(), \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', $sprint['end'], dtHelper()->userNow()->getTimezone())->formatDateForUser()) }}</li>
                    @endforeach
                </ul>
                <p class="lt-cell-note">{{ __('text.import_sprints_dates') }}</p>
                @if ($structure['sprintChoice'] !== '')
                    <p>
                        <i class="fa fa-circle-check" aria-hidden="true"></i>
                        {{ __('text.import_sprints_chosen_'.$structure['sprintChoice']) }}
                        <x-global::forms.button inputType="submit" contentRole="link" name="newSprints" value="{{ $structure['sprintChoice'] === 'create' ? 'leave' : 'create' }}">{{ __('buttons.import_sprints_switch_'.$structure['sprintChoice']) }}</x-global::forms.button>
                    </p>
                @else
                    <div class="lt-import-before-actions">
                        <x-global::forms.button inputType="submit" contentRole="secondary" name="newSprints" value="create">{{ __('buttons.import_sprints_create') }}</x-global::forms.button>
                        <x-global::forms.button inputType="submit" contentRole="secondary" name="newSprints" value="leave">{{ __('buttons.import_sprints_leave') }}</x-global::forms.button>
                    </div>
                @endif
            </form>
        @endif

        {{-- One choice changes every row with the same value (a person, a priority, a project, an empty due date). --}}
        @php
            // "Import 4 to-dos and 1 milestone" when Jira epics come in as milestones.
            $milestoneCount = ($review['counts']['newMilestones'] ?? 0) + ($review['counts']['milestoneUpdates'] ?? 0);
            $toDoCount = $review['total'] - $milestoneCount;
            $importLabel = match (true) {
                $milestoneCount > 0 && $toDoCount > 0 => sprintf(__('buttons.import_n_mixed'),
                    sprintf(__($toDoCount === 1 ? 'text.import_count_tickets_one' : 'text.import_count_tickets'), number_format($toDoCount)),
                    sprintf(__($milestoneCount === 1 ? 'text.import_done_also_milestones_one' : 'text.import_done_also_milestones'), number_format($milestoneCount))),
                $milestoneCount > 0 => sprintf(__($milestoneCount === 1 ? 'buttons.import_n_milestones_one' : 'buttons.import_n_milestones'), number_format($milestoneCount)),
                default => sprintf(__('buttons.import_n_'.(in_array($entity ?? '', ['tickets', 'milestones'], true) ? $entity : 'rows').($review['total'] === 1 ? '_one' : '')), number_format($review['total'])),
            };
        @endphp
        @if ($fixChoices['open'] !== [] || $fixChoices['applied'] !== [])
            <form method="post" action="{{ $provider->stepUrl('parse', $integrationId) }}" class="lt-import-fixes">
                @foreach ($matchParams as $name => $value)
                    <input type="hidden" name="{{ $name }}" value="{{ $value }}" />
                @endforeach

                <x-global::elements.section-header as="h5" :description="__('text.import_fix')">{{ __('headlines.import_fix') }}</x-global::elements.section-header>

                {{-- Every choice made is sent again. One being chosen again below isn't listed; it stays until a new choice is made. --}}
                @foreach ($fixChoices['applied'] as $fix)
                    <input type="hidden" name="fixes[{{ $fix['key'] }}][column]" value="{{ $fix['column'] }}" />
                    <input type="hidden" name="fixes[{{ $fix['key'] }}][from]" value="{{ $fix['from'] }}" />
                    <input type="hidden" name="fixes[{{ $fix['key'] }}][to]" value="{{ $fix['to'] }}" />
                @endforeach
                @php($listedFixes = array_filter($fixChoices['applied'], fn ($fix) => ! $fix['replaced']))
                @if ($listedFixes !== [])
                    <ul class="lt-import-fixes-applied">
                        @foreach ($listedFixes as $fix)
                            <li>
                                <i class="fa fa-circle-check" aria-hidden="true"></i>
                                {{ sprintf(__('text.import_fix_applied'), $fix['label'], $fix['toLabel']) }}
                                <x-global::forms.button inputType="submit" contentRole="link" name="undoFix" value="{{ $fix['key'] }}">{{ __('buttons.import_fix_undo') }}</x-global::forms.button>
                            </li>
                        @endforeach
                    </ul>
                @endif

                @foreach ($fixChoices['open'] as $choice)
                    <input type="hidden" name="choose[{{ $choice['key'] }}][column]" value="{{ $choice['column'] }}" />
                    <input type="hidden" name="choose[{{ $choice['key'] }}][from]" value="{{ $choice['from'] }}" />
                    <x-global::forms.field layout="inline" :labelWidth="300" for="fix-{{ $choice['key'] }}" :label="$choice['label']"
                        :help="sprintf(__($choice['rows'] === 1 ? 'text.import_fix_rows_one' : 'text.import_fix_rows'), number_format($choice['rows'])).($choice['chosen'] !== null ? ' · '.sprintf(__('text.import_fix_chosen'), $choice['chosen']) : '')">
                        @if ($choice['kind'] === 'date')
                            <x-global::forms.date-picker name="choose[{{ $choice['key'] }}][to]" id="fix-{{ $choice['key'] }}" />
                        @else
                            <x-global::forms.select name="choose[{{ $choice['key'] }}][to]" id="fix-{{ $choice['key'] }}" width="md">
                                <option value="">{{ __('label.import_choose') }}</option>
                                @foreach ($choice['options'] as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </x-global::forms.select>
                        @endif
                    </x-global::forms.field>
                @endforeach

                @if ($fixChoices['open'] !== [])
                    <x-global::forms.button inputType="submit" contentRole="secondary">{{ __('buttons.import_fix_apply') }}</x-global::forms.button>
                @endif
            </form>
        @endif

        {{-- One column per matched column of the file, under its Leantime field. The row number is the spreadsheet's. --}}
        @if ($review['rows'] !== [])
            <div class="tw-overflow-x-auto">
            <table class="table table-bordered lt-import-check">
                <thead>
                <tr>
                    <th>{{ __('label.import_row') }}</th>
                    @foreach ($review['columns'] as $column)
                        <th>
                            {{ $column['name'] }}
                            @if ($column['notInFile'] !== null)
                                <span class="lt-cell-note">{{ __('text.import_column_not_in_file') }} <x-global::elements.info-tip :text="$column['notInFile']" /></span>
                            @elseif ($column['source'] === \Leantime\Domain\Connector\Services\Connector::IMPORTED_ID)
                                <span class="lt-cell-note">{{ __('text.import_column_imported_before') }}</span>
                            @elseif (strcasecmp($column['name'], $column['source']) !== 0)
                                <span class="lt-cell-note">{{ sprintf(__('text.import_column_from'), $column['source']) }}</span>
                            @endif
                        </th>
                    @endforeach
                </tr>
                </thead>
                <tbody>
                @foreach ($review['rows'] as $row)
                    <tr>
                        <td>{{ $row['row'] }}</td>
                        @foreach ($row['cells'] as $cell)
                            <td @class(['lt-cell--problem' => $cell['problems'] !== []])>
                                @if ($cell['userId'])
                                    <span class="lt-import-person">
                                        <x-global::elements.avatar :userId="$cell['userId']" :name="$cell['value']" size="sm" />
                                        {{ $cell['value'] }}
                                    </span>
                                @elseif ($cell['muted'])
                                    <span class="lt-cell-note">{{ $cell['value'] }}</span>
                                @elseif ($cell['value'] === '' && $cell['problems'] !== [])
                                    <span class="lt-cell-note">{{ __('text.import_value_empty') }}</span>
                                @else
                                    {{ $cell['value'] }}
                                @endif
                                @if ($cell['note'])
                                    <span class="lt-cell-note">{{ $cell['note'] }}</span>
                                @endif
                                @foreach ($cell['problems'] as $problem)
                                    <span class="lt-cell-problem"><i class="fa fa-circle-exclamation" aria-hidden="true"></i> {{ $problem }}</span>
                                @endforeach
                            </td>
                        @endforeach
                    </tr>
                @endforeach
                </tbody>
            </table>
            </div>
        @endif

        @if ($review['hiddenRows'] > 0)
            <p class="lt-cell-note">
                @php($hiddenProblems = $review['hiddenProblemRows'] ?? 0)
                @php($hiddenFine = $review['hiddenRows'] - $hiddenProblems)
                @if (! $needsFix)
                    {{ sprintf(__('text.import_check_hidden_more'), count($review['rows']), $review['total']) }}
                @else
                    @if ($hiddenProblems > 0)
                        {{ sprintf(__($hiddenProblems === 1 ? 'text.import_check_hidden_problems_one' : 'text.import_check_hidden_problems'), number_format($hiddenProblems)) }}
                    @endif
                    @if ($hiddenFine > 0)
                        {{ sprintf(__($hiddenFine === 1 ? 'text.import_check_hidden_fine_one' : 'text.import_check_hidden_fine'), number_format($hiddenFine)) }}
                    @endif
                @endif
            </p>
        @endif

        {{-- Back to the matching, and Import only when nothing needs a fix. --}}
        <form method="post" action="{{ $provider->stepUrl('import', $integrationId) }}" class="lt-form-actions">
            <x-global::forms.button tag="a" :link="$provider->stepUrl('fields', $integrationId)" contentRole="tertiary">{{ __($needsFix ? 'buttons.import_back_to_matching' : 'buttons.back') }}</x-global::forms.button>
            @if ($needsFix)
                <x-global::forms.button tag="a" :link="$provider->stepUrl('connect')" contentRole="secondary">{{ __('buttons.import_upload_fixed') }}</x-global::forms.button>
            @else
                {{-- Ties Import to this review: an Import from an older review imports nothing. --}}
                <input type="hidden" name="importToken" value="{{ $importToken ?? '' }}" />
                <x-global::forms.button inputType="submit" contentRole="primary">{{ $importLabel }}</x-global::forms.button>
            @endif
        </form>
    </x-global::layout.content-box>
</div>

@endsection
