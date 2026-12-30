{{--
    One question of the check step: the values of one kind (people, statuses, effort, …) Leantime
    can't import without an answer. Continue saves the answers, Skip for now imports the to-dos
    without the value and lists them on the Done page, Back asks the question before again.
--}}
@php
    $kind = (string) array_key_first($questions);
    $choices = $questions[$kind];
    $one = count($choices) === 1;
    $number = $questionNumber ?? count($asked) + 1;
    $total = count($asked) + count($questions) + (($listsQuestion ?? false) ? 1 : 0);
    $previous = $previousQuestion ?? null;
    $canSkip = collect($choices)->every(fn ($choice) => $choice['skip'] !== null);
    $rowsWord = in_array($entity ?? '', ['tickets', 'milestones'], true) ? 'todos' : 'rows';
    $title = match (true) {
        $one && $choices[0]['from'] === '' => __('headlines.import_question_'.$kind.'_empty'),
        $one => sprintf(__('headlines.import_question_'.$kind.'_one'), $choices[0]['from']),
        default => __('headlines.import_question_'.$kind),
    };
    // Why a value needs an answer, from the problem the review found.
    $reasons = [
        'notification.import_row_unknown_person' => 'text.import_reason_unknown_person',
        'notification.import_row_unknown_email' => 'text.import_reason_unknown_email',
        'notification.import_row_person_ambiguous' => 'text.import_reason_person_ambiguous',
        'notification.import_row_assignee_not_on_team' => 'text.import_reason_assignee_not_on_team',
        'notification.import_row_unknown_project' => 'text.import_reason_unknown_project',
        'notification.import_row_project_is_container' => 'text.import_reason_project_is_container',
        'notification.import_row_project_empty' => 'text.import_reason_project_empty',
        'notification.import_row_invalid_priority' => 'text.import_reason_invalid_priority',
        'notification.import_row_invalid_type' => 'text.import_reason_invalid_type',
        'notification.import_row_invalid_effort' => 'text.import_reason_invalid_effort',
        \Leantime\Domain\Connector\Services\Connector::UNKNOWN_STATUS => 'text.import_reason_status_unknown',
    ];
    $reason = fn (array $choice): string => isset($reasons[$choice['problem'] ?? '']) ? __($reasons[$choice['problem']]) : '';
    // "…, or create it as a new project" when the person may create the projects the file names.
    $canCreate = $kind === 'project' && collect($choices)->contains(fn ($choice) => isset($choice['options'][\Leantime\Domain\Connector\Services\Connector::NEW_PROJECT.$choice['from']]));
    // "…, or add them as new statuses" when the person may add statuses to the project.
    $canAdd = $kind === 'status' && collect($choices)->contains(fn ($choice) => collect(array_keys($choice['options']))->contains(fn ($value) => str_starts_with((string) $value, \Leantime\Domain\Connector\Services\Connector::NEW_STATUS)));
    $description = __('text.import_question_'.$kind.($one ? '_one' : '').($canCreate ? '_create' : '').($canAdd ? '_add' : ''));
    // Several statuses: one answer can go to all of them (a board's many lists), each still changeable.
    $allOptions = [];
    if ($kind === 'status' && ! $one) {
        foreach ($choices[0]['options'] as $value => $label) {
            if (str_starts_with((string) $value, 'kind:')) {
                $allOptions[$value] = $label;
            }
        }
        foreach ($canAdd ? \Leantime\Domain\Connector\Services\Connector::NEW_STATUS_KINDS : [] as $statusKind) {
            $allOptions[\Leantime\Domain\Connector\Services\ReviewFixes::EACH_NEW_STATUS.$statusKind] = __('label.import_status_add_each_'.$statusKind);
        }
    }
@endphp

<form method="post" action="{{ $provider->stepUrl('parse', $integrationId) }}" id="import-question">
    @include('connector::partials.checkState')
    <input type="hidden" name="questionKind" value="{{ $kind }}" />

    <x-global::elements.section-header as="h3" :eyebrow="sprintf(__('label.import_question_n'), $number, $total)" :description="$description">{{ $title }}</x-global::elements.section-header>

    @if ($allOptions !== [])
        <x-global::forms.field for="chooseAll" :label="__('label.import_question_all_status')" :help="__('text.import_question_all_status')">
            <x-global::forms.select name="chooseAll" id="chooseAll" width="lg" aria-describedby="chooseAll-help">
                <option value="">{{ __('label.import_question_choose_status') }}</option>
                @foreach ($allOptions as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </x-global::forms.select>
        </x-global::forms.field>
    @endif

    <x-global::elements.card>
        <ul class="lt-list">
            @foreach ($choices as $choice)
                <x-global::elements.list-item :icon="$kindIcons[$kind] ?? 'fa-solid fa-circle-question'" :title="$choice['from'] !== '' ? $choice['from'] : $choice['label']">
                    {{ implode(' · ', array_filter([
                        // Rows that become milestones (a board's lists) are counted as milestones, not to-dos.
                        ($choice['rows'] - ($choice['milestones'] ?? 0)) > 0 ? sprintf(__('text.import_question_'.$rowsWord.(($choice['rows'] - ($choice['milestones'] ?? 0)) === 1 ? '_one' : '')), number_format($choice['rows'] - ($choice['milestones'] ?? 0))) : '',
                        ($choice['milestones'] ?? 0) > 0 ? sprintf(__('text.import_question_milestones'.($choice['milestones'] === 1 ? '_one' : '')), number_format($choice['milestones'])) : '',
                        $choice['chosen'] !== null ? sprintf(__('text.import_question_rejected'), $choice['chosen'], $reason($choice)) : $reason($choice),
                    ])) }}
                    <x-slot:trailing>
                        <input type="hidden" name="choose[{{ $choice['key'] }}][column]" value="{{ $choice['column'] }}" />
                        <input type="hidden" name="choose[{{ $choice['key'] }}][from]" value="{{ $choice['from'] }}" />
                        {{-- With "Use one for all", a value can be left for it to answer. --}}
                        <x-global::forms.select name="choose[{{ $choice['key'] }}][to]" id="fix-{{ $choice['key'] }}" width="lg" :required="$allOptions === []"
                            aria-label="{{ sprintf(__('label.import_question_becomes'), $choice['from']) }}">
                            <option value="">{{ __('label.import_question_choose_'.$kind) }}</option>
                            @foreach ($choice['options'] as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </x-global::forms.select>
                    </x-slot:trailing>
                </x-global::elements.list-item>
            @endforeach
        </ul>
    </x-global::elements.card>

    @if ($kind === 'person' && collect($choices)->contains(fn ($choice) => ! empty($choice['teamOnly'])))
        {{-- People who aren't on the project's team are left out for someone who can't add them. --}}
        <p class="lt-import-hint">{{ __('text.import_question_person_team_only') }}</p>
    @endif

    @if ($canSkip)
        <p class="lt-import-hint">{{ __('text.import_question_skip_'.$kind.(($entity ?? '') === 'milestones' ? '_milestones' : ($one ? '_one' : ''))) }}</p>
    @endif

    <div class="lt-form-actions">
        @if ($previous !== null)
            <x-global::forms.button inputType="submit" contentRole="tertiary" name="backTo" value="{{ $previous }}" formnovalidate>{{ __('buttons.back') }}</x-global::forms.button>
        @else
            <x-global::forms.button inputType="submit" contentRole="tertiary" form="import-back-to-matching">{{ __('buttons.back') }}</x-global::forms.button>
        @endif
        <span class="lt-import-actions-end">
            @if ($canSkip)
                <x-global::forms.button inputType="submit" contentRole="secondary" form="import-skip">{{ __('buttons.import_skip') }}</x-global::forms.button>
            @endif
            <x-global::forms.button inputType="submit" contentRole="primary">{{ __('buttons.import_continue') }}</x-global::forms.button>
        </span>
    </div>
</form>

@if ($canSkip)
    {{-- Skip for now: every value of this question gets its skip value, marked as skipped. --}}
    <form method="post" action="{{ $provider->stepUrl('parse', $integrationId) }}" id="import-skip" hidden>
        @include('connector::partials.checkState')
        <input type="hidden" name="questionKind" value="{{ $kind }}" />
        @foreach ($choices as $choice)
            <input type="hidden" name="choose[{{ $choice['key'] }}][column]" value="{{ $choice['column'] }}" />
            <input type="hidden" name="choose[{{ $choice['key'] }}][from]" value="{{ $choice['from'] }}" />
            <input type="hidden" name="choose[{{ $choice['key'] }}][to]" value="{{ $choice['skip'] }}" />
            <input type="hidden" name="choose[{{ $choice['key'] }}][skipped]" value="1" />
        @endforeach
    </form>
@endif
