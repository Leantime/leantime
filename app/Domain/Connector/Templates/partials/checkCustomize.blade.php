{{--
    Customize: everything Leantime set up from the file, each changeable, plus the optional
    choices (fill in empty cells). Done checks the rows again and goes back to "Ready".
--}}
@php
    $structure = $structure ?? [];
    $applied = array_values(array_filter($fixChoices['applied'] ?? [], fn ($fix) => empty($fix['optional']) && empty($fix['structural'])));
    $fills = array_values(array_filter(array_merge($fixChoices['open'] ?? [], array_filter($fixChoices['applied'] ?? [], fn ($fix) => ! empty($fix['optional']))), fn ($choice) => ! empty($choice['optional'])));
    $beforeOne = count($importedBefore ?? []) === 1 ? '_one' : '';
@endphp

<form method="post" action="{{ $provider->stepUrl('parse', $integrationId) }}">
    @include('connector::partials.checkState', ['except' => ['importedBefore', 'importEpics', 'importLists', 'newSprints', 'completedTasks']])
    <input type="hidden" name="checkView" value="ready" />

    <x-global::elements.section-header as="h3" :description="__('text.import_customize')">{{ __('headlines.import_customize') }}</x-global::elements.section-header>

    <x-global::elements.card>
        <ul class="lt-list">
            @if (($importedBefore ?? []) !== [])
                <x-global::elements.list-item icon="fa-solid fa-clock-rotate-left" :title="__('label.import_customize_before')">
                    {{ sprintf(__($beforeOne !== '' ? 'text.import_count_tickets_one' : 'text.import_count_tickets'), number_format(count($importedBefore))) }}
                    <x-slot:trailing>
                        <x-global::forms.select name="importedBefore" width="lg" aria-label="{{ __('label.import_customize_before') }}">
                            <option value="update" @selected(($matchParams['importedBefore'] ?? '') === 'update')>{{ __('buttons.import_before_update'.$beforeOne) }}</option>
                            <option value="new" @selected(($matchParams['importedBefore'] ?? '') === 'new')>{{ __('buttons.import_before_new'.$beforeOne) }}</option>
                        </x-global::forms.select>
                    </x-slot:trailing>
                </x-global::elements.list-item>
            @else
                <input type="hidden" name="importedBefore" value="{{ $matchParams['importedBefore'] ?? '' }}" />
            @endif

            @if (($structure['epics'] ?? 0) > 0)
                <x-global::elements.list-item icon="fa-solid fa-flag">
                    <x-slot:title>
                        {{ __('label.import_customize_epics') }} <x-global::elements.info-tip :text="__('text.import_milestone_tip')" :label="__('label.import_milestone_tip')" />
                    </x-slot:title>
                    {{ sprintf(__(($structure['epics'] ?? 0) === 1 ? 'text.import_customize_epics_one' : 'text.import_customize_epics'), number_format($structure['epics'])) }}
                    <x-slot:trailing>
                        <x-global::forms.select name="importEpics" width="lg" aria-label="{{ __('label.import_customize_epics') }}">
                            <option value="milestones" @selected(($matchParams['importEpics'] ?? '') === 'milestones')>{{ __('label.import_customize_milestones') }}</option>
                            <option value="todos" @selected(($matchParams['importEpics'] ?? '') === 'todos')>{{ __('label.import_customize_todos') }}</option>
                        </x-global::forms.select>
                    </x-slot:trailing>
                </x-global::elements.list-item>
            @else
                <input type="hidden" name="importEpics" value="{{ $matchParams['importEpics'] ?? '' }}" />
            @endif

            @if (($structure['lists'] ?? []) !== [])
                <x-global::elements.list-item icon="fa-solid fa-table-columns" :title="__('label.import_customize_lists')">
                    {{ implode(', ', $structure['lists']) }}
                    <x-slot:trailing>
                        <x-global::forms.select name="importLists" width="lg" aria-label="{{ __('label.import_customize_lists') }}">
                            <option value="statuses" @selected(($structure['listChoice'] ?? '') === 'statuses')>{{ __('label.import_lists_statuses') }}</option>
                            <option value="milestones" @selected(($structure['listChoice'] ?? '') === 'milestones')>{{ __('label.import_lists_milestones') }}</option>
                        </x-global::forms.select>
                    </x-slot:trailing>
                </x-global::elements.list-item>
            @else
                <input type="hidden" name="importLists" value="{{ $matchParams['importLists'] ?? '' }}" />
            @endif

            @if (($structure['newSprints'] ?? []) !== [])
                <x-global::elements.list-item icon="fa-solid fa-person-running">
                    <x-slot:title>
                        {{ __('label.import_customize_sprints') }} <x-global::elements.info-tip :text="__('text.import_sprints_dates')" :label="__('label.import_sprints_tip')" />
                    </x-slot:title>
                    {{ implode(', ', array_column($structure['newSprints'], 'name')) }}
                    <x-slot:trailing>
                        <x-global::forms.select name="newSprints" width="lg" aria-label="{{ __('label.import_customize_sprints') }}">
                            <option value="create" @selected(($matchParams['newSprints'] ?? '') === 'create')>{{ __('buttons.import_sprints_create') }}</option>
                            <option value="leave" @selected(($matchParams['newSprints'] ?? '') === 'leave')>{{ __('buttons.import_sprints_leave') }}</option>
                        </x-global::forms.select>
                    </x-slot:trailing>
                </x-global::elements.list-item>
            @else
                <input type="hidden" name="newSprints" value="{{ $matchParams['newSprints'] ?? '' }}" />
            @endif

            @if (($structure['completed'] ?? 0) > 0)
                <x-global::elements.list-item icon="fa-solid fa-circle-check" :title="__('label.import_customize_completed')">
                    {{ sprintf(__($structure['completed'] === 1 ? 'text.import_count_tickets_one' : 'text.import_count_tickets'), number_format($structure['completed'])) }}
                    <x-slot:trailing>
                        <x-global::forms.select name="completedTasks" width="lg" aria-label="{{ __('label.import_customize_completed') }}">
                            <option value="done" @selected(($matchParams['completedTasks'] ?? '') === 'done')>{{ __('label.import_customize_completed_done') }}</option>
                            <option value="keep" @selected(($matchParams['completedTasks'] ?? '') === 'keep')>{{ __('label.import_customize_completed_keep') }}</option>
                        </x-global::forms.select>
                    </x-slot:trailing>
                </x-global::elements.list-item>
            @else
                <input type="hidden" name="completedTasks" value="{{ $matchParams['completedTasks'] ?? '' }}" />
            @endif

            @foreach ($applied as $fix)
                <x-global::elements.list-item :icon="$kindIcons[$fix['kind']] ?? 'fa-solid fa-right-left'" :title="sprintf(__('label.import_question_becomes'), $fix['from'])">
                    {{ $fix['fieldName'] }}
                    <x-slot:trailing>
                        <input type="hidden" name="choose[{{ $fix['key'] }}][column]" value="{{ $fix['column'] }}" />
                        <input type="hidden" name="choose[{{ $fix['key'] }}][from]" value="{{ $fix['from'] }}" />
                        {{-- Wide: an option can be a whole name, "New status “Waiting on council” (in progress)". --}}
                        <x-global::forms.select name="choose[{{ $fix['key'] }}][to]" width="lg" aria-label="{{ sprintf(__('label.import_question_becomes'), $fix['from']) }}">
                            <option value="">{{ $fix['toLabel'] }}</option>
                            @foreach (($fix['options'] ?? $fixOptions[$fix['kind']] ?? []) as $value => $label)
                                @continue((string) $value === (string) $fix['to'] && empty($fix['skipped']))
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </x-global::forms.select>
                    </x-slot:trailing>
                </x-global::elements.list-item>
            @endforeach

            @foreach ($fills as $fill)
                {{-- "Due Date for the 2 to-dos without one", and what leaving it empty does. --}}
                {{-- A fill made before carries no count: "Due Date for the to-dos without one". --}}
                @php($fillTitle = match (true) {
                    ! isset($fill['rows']) => sprintf(__('label.import_fill_title_any'), $fill['fieldName'] ?? ''),
                    $fill['rows'] === 1 => sprintf(__('label.import_fill_title_one'), $fill['fieldName'] ?? ''),
                    default => sprintf(__('label.import_fill_title'), $fill['fieldName'] ?? '', number_format($fill['rows'])),
                })
                <x-global::elements.list-item :icon="$kindIcons[$fill['kind']] ?? 'fa-solid fa-pen'" :title="$fillTitle">
                    @if (! isset($fill['toLabel']))
                        {{ __($fill['kind'] === 'date' ? 'text.import_fill_hint_date' : ($fill['kind'] === 'person' ? 'text.import_fill_hint_person' : 'text.import_fill_hint')) }}
                    @endif
                    <x-slot:trailing>
                        <input type="hidden" name="choose[{{ $fill['key'] }}][column]" value="{{ $fill['column'] }}" />
                        <input type="hidden" name="choose[{{ $fill['key'] }}][from]" value="" />
                        @if (isset($fill['toLabel']))
                            {{-- Filled before: says with what, and Clear leaves the cells empty again. --}}
                            <span>{{ $fill['toLabel'] }}</span>
                            <x-global::forms.button inputType="submit" contentRole="tertiary" name="undoFix" value="{{ $fill['key'] }}">{{ __('buttons.import_fill_clear') }}</x-global::forms.button>
                        @elseif ($fill['kind'] === 'date')
                            <x-global::forms.date-picker name="choose[{{ $fill['key'] }}][to]" id="fill-{{ $fill['key'] }}" aria-label="{{ $fill['label'] }}" />
                        @else
                            <x-global::forms.select name="choose[{{ $fill['key'] }}][to]" width="lg" aria-label="{{ $fill['label'] }}">
                                <option value="">{{ __('label.import_fill_leave_empty') }}</option>
                                @foreach (($fill['options'] ?? $fixOptions[$fill['kind']] ?? []) as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </x-global::forms.select>
                        @endif
                    </x-slot:trailing>
                </x-global::elements.list-item>
            @endforeach
        </ul>
    </x-global::elements.card>

    @if (($review['rows'] ?? []) !== [])
        <x-global::elements.accordion card icon="fa-solid fa-table" :title="sprintf(__('label.import_all_rows'), number_format($review['total']))">
            @include('connector::partials.checkTable')
        </x-global::elements.accordion>
    @endif

    <div class="lt-form-actions">
        <x-global::forms.button inputType="submit" contentRole="primary">{{ __('buttons.import_customize_done') }}</x-global::forms.button>
    </div>
</form>
