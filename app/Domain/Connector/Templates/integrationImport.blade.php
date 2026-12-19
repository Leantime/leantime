@extends($layout)

@section('content')

@php
    $provider = $provider ?? null;
    $review = $review ?? ['columns' => [], 'rows' => [], 'total' => 0, 'problemRows' => 0, 'hiddenRows' => 0, 'hiddenProblemRows' => 0, 'counts' => [], 'projects' => [], 'resolved' => false];
    $generalProblems = $generalProblems ?? [];
    $flags = $flags ?? [];
    $integrationId = isset($integrationId) && is_numeric($integrationId) ? (int) $integrationId : null;
    $fixChoices = $fixChoices ?? ['open' => [], 'applied' => []];
    $matchParams = $matchParams ?? [];
    $questions = $questions ?? [];
    $asked = $asked ?? [];
    $checkView = $checkView ?? 'ready';
    $importedBefore = $importedBefore ?? [];
    $beforeChoice = $beforeChoice ?? '';
    $structure = ($structure ?? []) + ['epics' => 0, 'epicChoice' => '', 'inMilestones' => 0, 'subtasks' => 0, 'withoutParent' => 0, 'lists' => [], 'listChoice' => '', 'inLists' => 0, 'newSprints' => [], 'sprintChoice' => ''];
    // Problems no question can answer (a column missing, a due date that isn't a date): fix those
    // first, so nobody answers questions and then finds out the file can't be imported as it is.
    $needsFix = $flags !== [] && ($questions === [] || $generalProblems !== [] || ($cellsNeedFix ?? false));

    // One icon per topic, on the questions, "Ready" and Customize.
    $kindIcons = [
        'person' => 'fa-solid fa-user',
        'status' => 'fa-solid fa-circle-half-stroke',
        'effort' => 'fa-solid fa-gauge',
        'priority' => 'fa-solid fa-arrow-up-wide-short',
        'type' => 'fa-solid fa-shapes',
        'project' => 'fa-solid fa-briefcase',
        'date' => 'fa-regular fa-calendar',
    ];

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
    $readyTitle = $importedBefore !== [] && $beforeChoice === 'update' && count($review['projects']) === 1
        ? sprintf(__('headlines.import_ready_update'), $review['projects'][0])
        : sprintf(__($review['total'] === 1 ? 'headlines.import_ready_one' : 'headlines.import_ready'), number_format($review['total']));
@endphp

<x-global::layout.page-header icon="fa-solid fa-circle-nodes">
    {{ __('headlines.integrations') }} / {{ $provider->name }}
</x-global::layout.page-header>

<div class="maincontent">
    <x-global::layout.content-box>
        @include('connector::submodules.importProgress', ['currentStep' => 'parse'])

        {!! $tpl->displayNotification() !!}

        @if ($needsFix && ($projectMissing ?? false))
            {{-- No project for the rows: people and statuses are checked in a project, so this comes first. --}}
            <x-global::elements.section-header as="h3">{{ __('headlines.integration_review') }}</x-global::elements.section-header>
            <x-global::feedback.alert tone="warning" :title="__('headlines.import_choose_project_first')">
                {{ __('text.import_choose_project_first') }}
            </x-global::feedback.alert>
            <div class="lt-form-actions">
                <x-global::forms.button inputType="submit" contentRole="primary" form="import-back-to-matching">{{ __('buttons.import_back_to_matching') }}</x-global::forms.button>
            </div>
        @elseif ($checkView === 'lists')
            {{-- What a board's lists are comes first: the other questions depend on it. --}}
            @include('connector::partials.checkLists')
        @elseif ($needsFix)
            {{-- Problems only a changed file can fix: what they are, the rows they're in, and how to go on. --}}
            <x-global::elements.section-header as="h3">{{ __('headlines.integration_review') }}</x-global::elements.section-header>
            <x-global::feedback.alert tone="danger" :title="$review['problemRows'] > 0
                ? sprintf(__($review['problemRows'] === 1 ? 'text.import_check_row_needs_fix' : 'text.import_check_rows_need_fix'), $review['problemRows'], $review['total'])
                : __('text.import_check_file_needs_fix')">
                {{ __('text.integration_resolve_errors') }}
                @if ($generalProblems !== [])
                    <ul>
                        @foreach ($generalProblems as $problem)
                            <li>{{ $problem }}</li>
                        @endforeach
                    </ul>
                @endif
            </x-global::feedback.alert>
            @include('connector::partials.checkTable')
            <div class="lt-form-actions">
                <x-global::forms.button inputType="submit" contentRole="tertiary" form="import-back-to-matching">{{ __('buttons.import_back_to_matching') }}</x-global::forms.button>
                <x-global::forms.button tag="a" :link="$provider->stepUrl('connect')" contentRole="secondary">{{ __('buttons.import_upload_fixed') }}</x-global::forms.button>
            </div>
        @elseif ($checkView === 'question')
            @include('connector::partials.checkQuestion')
        @elseif ($checkView === 'customize')
            @include('connector::partials.checkCustomize')
        @elseif (($preview ?? null) !== null && in_array($entity ?? '', ['tickets'], true))
            @include('connector::partials.checkReady')
        @else
            {{-- Projects, people, ideas, goals and milestones on their own: the rows as they will be saved. --}}
            <x-global::elements.section-header as="h3" :description="__('text.import_ready_rows')">{{ $readyTitle }}</x-global::elements.section-header>
            @include('connector::partials.checkTable')
            <div class="lt-form-actions">
                <x-global::forms.button inputType="submit" contentRole="tertiary" form="import-back-to-matching">{{ __('buttons.back') }}</x-global::forms.button>
                <span class="lt-import-actions-end">
                    {{-- Filling empty cells and changing earlier answers happen under Customize. --}}
                    @if (($fixChoices['open'] ?? []) !== [] || ($fixChoices['applied'] ?? []) !== [])
                        <x-global::forms.button inputType="submit" contentRole="secondary" form="import-customize">{{ __('buttons.import_customize') }}</x-global::forms.button>
                    @endif
                    <form method="post" action="{{ $provider->stepUrl('import', $integrationId) }}" class="lt-import-inline-form">
                        <input type="hidden" name="importToken" value="{{ $importToken ?? '' }}" />
                        <x-global::forms.button inputType="submit" contentRole="primary">{{ $importLabel }}</x-global::forms.button>
                    </form>
                </span>
            </div>
            <form method="post" action="{{ $provider->stepUrl('parse', $integrationId) }}" id="import-customize" hidden>
                @include('connector::partials.checkState')
                <input type="hidden" name="checkView" value="customize" />
            </form>
        @endif

        {{-- Back to matching shows the matching, project and tool the person had, not a new matching. --}}
        <form method="post" action="{{ $provider->stepUrl('fields', $integrationId) }}" id="import-back-to-matching" hidden>
            @include('connector::partials.checkState', ['except' => ['fixes']])
            <input type="hidden" name="backToMatching" value="1" />
        </form>
    </x-global::layout.content-box>
</div>

@endsection
