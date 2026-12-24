@extends($layout)

@section('content')

@php
    $providerFields = $providerFields ?? [];
    $provider = $provider ?? null;
    $leantimeFields = $leantimeFields ?? [];
    $guide = $guide ?? [];
    $examples = $examples ?? [];
    $entity = $entity ?? '';
    $importProjects = $importProjects ?? [];
    $integrationId = isset($integrationId) && is_numeric($integrationId) ? (int) $integrationId : null;

    // A column is matched to a field only when its heading is the field's name (or a former name),
    // ignoring case. Id never is: a matched Id updates existing items, so that is always a choice.
    $matchesField = function (string $heading, string $key, array $field): bool {
        if (in_array($key, ['id', 'itemId'], true)) {
            return false;
        }
        foreach (array_merge([$field['name']], $field['aliases'] ?? []) as $name) {
            if (strcasecmp(trim($heading), $name) === 0) {
                return true;
            }
        }

        return false;
    };

    $preset = $preset ?? null;
    $suggested = $suggested ?? null;
    $restored = $restored ?? null;
    $prefilled = $suggested ?? $restored;
    $leftovers = $leftovers ?? [];

    // Field matched to each column on load, and the columns matched to each field. After "Match the
    // columns for me", the suggestions (preset, usual headings, field names); back from the check
    // step, the matching the person had there; else names only.
    $matchedField = [];
    $columnsOf = [];
    foreach ($providerFields as $heading) {
        if ($prefilled !== null) {
            if (isset($prefilled[$heading])) {
                $matchedField[$heading] = $prefilled[$heading];
                $columnsOf[$prefilled[$heading]][] = $heading;
            }
            continue;
        }
        foreach ($leantimeFields as $key => $field) {
            if ($matchesField((string) $heading, (string) $key, $field)) {
                $matchedField[$heading] = $key;
                $columnsOf[$key][] = $heading;
                break;
            }
        }
    }
    // Columns with no value in any row are listed once under the table, not as rows to match:
    // Jira's "all fields" export has dozens. A matched one stays in the table.
    $emptyColumns = array_values(array_filter($providerFields, fn ($heading) => ($examples[$heading] ?? '') === '' && ! isset($matchedField[$heading])));
    $matchedCount = count($matchedField);
    $columnCount = count($providerFields);
    $countText = match (true) {
        $columnCount > 0 && $matchedCount === $columnCount => sprintf(__('text.import_match_all'), $columnCount),
        $matchedCount > 0 => sprintf(__('text.import_match_some'), $matchedCount, $columnCount),
        default => __('text.import_match_none'),
    };

    $previousStep = $provider->previousStep('fields');
    $backUrl = $previousStep !== null ? $provider->stepUrl($previousStep, $integrationId) : BASE_URL.'/connector/show';
@endphp

<x-global::layout.page-header icon="fa-solid fa-circle-nodes">
    {{ __('headlines.integrations') }} / {{ $provider->name }}
</x-global::layout.page-header>

<div class="maincontent">
    <x-global::layout.content-box id="import-fields">
        @include('connector::submodules.importProgress', ['currentStep' => 'fields'])

        {!! $tpl->displayNotification() !!}

        <x-global::elements.section-header as="h4">
            {{ __('headlines.integration_match_fields') }}
            @if ($suggested === null)
                <x-slot:actions>
                    <x-global::forms.button tag="a" :link="$provider->stepUrl('fields', $integrationId).'&suggest=1'" contentRole="secondary" leadingVisual="fa fa-wand-magic-sparkles">{{ __('buttons.import_match_for_me') }}</x-global::forms.button>
                </x-slot:actions>
            @endif
        </x-global::elements.section-header>

        @if ($suggested !== null)
            {{-- Matched after the person asked for it; every match can still be changed. --}}
            <x-global::feedback.alert tone="info" :title="$preset !== null ? sprintf(__('text.import_matched_preset'), $preset['name']) : __('text.import_matched_for_you')">
                {{ sprintf(__(count($suggested) === 1 ? 'text.import_matched_count_one' : 'text.import_matched_count'), count($suggested)) }}
                @if ($preset !== null && ! empty($preset['values']))
                    {{ sprintf(__('text.import_matched_values'), $preset['name']) }}
                @endif
            </x-global::feedback.alert>
        @elseif ($preset !== null)
            <x-global::feedback.alert tone="info" :title="sprintf(__('text.import_looks_like'), $preset['name'])">
                {{ sprintf(__('text.import_looks_like_help'), $preset['name']) }}
            </x-global::feedback.alert>
        @endif

        <p class="lt-lead">{{ __('text.integration_match_fields') }} @if ($suggested === null){{ $countText }}@endif</p>

        <form id="import-fields-form" method="post" action="{{ $provider->stepUrl('parse', $integrationId) }}">
            {{-- The upload, entity and table this page is for: if another tab changes them, nothing is checked. --}}
            @foreach (($importContext ?? []) as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}" />
            @endforeach
            {{-- The check step starts with the choices Leantime makes, each one can be undone. --}}
            <input type="hidden" name="fromMatching" value="1" />
            @if (($presetId ?? null) !== null)
                {{-- With this tool's value translations among them. --}}
                <input type="hidden" name="presetId" value="{{ $presetId }}" />
            @endif

            @if (!empty($importProjects))
                <div class="lt-import-question">
                {{-- Nothing is pre-selected, except the project chosen before going to the check step. The help says why the question is asked; it changes when a column is matched to Project. --}}
                <x-global::forms.field for="importProjectId" :label="__('label.import_project_for_'.$entity)">
                    <x-global::forms.select name="importProjectId" id="importProjectId" width="lg" enhanced aria-describedby="importProjectId-help">
                        <option value="">{{ __('label.import_choose_project') }}</option>
                        @foreach ($importProjects as $project)
                            <option value="{{ $project['id'] }}" @if ((int) $project['id'] === ($chosenProjectId ?? null)) selected @endif>{{ $project['name'] }}</option>
                        @endforeach
                    </x-global::forms.select>
                    <x-slot:help>
                        <span data-project-help="none" @if (isset($columnsOf['projectName'])) hidden @endif>{{ __('text.import_project_help_none') }}</span>
                        <span data-project-help="column" @if (! isset($columnsOf['projectName'])) hidden @endif>{{ __('text.import_project_help_column') }}</span>
                    </x-slot:help>
                </x-global::forms.field>
                </div>
            @endif

            {{-- On a narrow screen the table scrolls sideways inside the box. --}}
            <div class="tw-overflow-x-auto">
            <table class="table table-bordered">
                <thead>
                <tr>
                    <th>{{ __('label.source_field') }}</th>
                    <th>{{ __('label.import_first_value') }}</th>
                    <th>{{ __('label.leantime_field') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach ($providerFields as $heading)
                    @continue(in_array($heading, $emptyColumns, true))
                    @php
                        // Key and structure columns (Jira's Issue key, Issue id, Parent) are used for
                        // links and re-imports whether or not they're matched to a field, so their
                        // empty choice says that instead of "Don't import".
                        $baseHeading = mb_strtolower(\Leantime\Domain\CsvImport\Services\Presets::baseHeading((string) $heading));
                        $keptForLinks = in_array($heading, [$keyColumn ?? null, $refColumn ?? null], true) || in_array($baseHeading, $structureColumns ?? [], true);
                        // Trello's Archived column is read whether or not it's matched to a field.
                        $usedForArchived = $heading === ($archivedColumn ?? null);
                    @endphp
                    <tr>
                        <td>
                            <strong>{{ $heading }}</strong>
                            @if ($usedForArchived)
                                <span class="lt-cell-note">{{ __('text.import_column_archived') }}</span>
                            @elseif (in_array($heading, [$keyColumn ?? null, $refColumn ?? null], true))
                                <span class="lt-cell-note">{{ __('text.import_column_key') }}</span>
                            @elseif (in_array($baseHeading, $structureColumns ?? [], true))
                                <span class="lt-cell-note">{{ __('text.import_column_structure') }}</span>
                            @elseif (in_array($baseHeading, $leftovers, true))
                                <span class="lt-cell-note">{{ __('text.import_column_leftover') }}</span>
                            @endif
                        </td>
                        <td class="lt-cell-note">
                            @if (($examples[$heading] ?? '') !== '')
                                {{ \Illuminate\Support\Str::limit($examples[$heading], 60) }}
                            @else
                                {{ __('text.import_column_empty') }}
                            @endif
                        </td>
                        <td>
                            {{-- "Don't import" comes first, so a column that matches no field stays out of the import. --}}
                            <x-global::forms.select name="field_{{ md5($heading) }}" width="md" :aria-label="$heading" data-import-column>
                                <option value="">{{ __($usedForArchived ? 'label.import_used_automatically' : ($keptForLinks ? 'label.import_kept_for_links' : 'label.dont_map')) }}</option>
                                @foreach ($leantimeFields as $key => $field)
                                    <option value="{{ $heading }}|{{ $key }}" @if (($matchedField[$heading] ?? null) === $key) selected @endif>{{ $field['name'] }}</option>
                                @endforeach
                                {{-- Not a field: the column's values go to the end of the description, so nothing is lost. --}}
                                @if ($canKeepInDescription ?? false)
                                    <option value="{{ $heading }}|{{ \Leantime\Domain\Connector\Services\Connector::KEEP_IN_DESCRIPTION }}" @if (($matchedField[$heading] ?? null) === \Leantime\Domain\Connector\Services\Connector::KEEP_IN_DESCRIPTION) selected @endif>{{ __('label.import_keep_in_description') }}</option>
                                @endif
                            </x-global::forms.select>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            </div>

            @if ($emptyColumns !== [])
                <details class="lt-import-empty-columns">
                    <summary class="lt-cell-note">{{ sprintf(__(count($emptyColumns) === 1 ? 'text.import_empty_columns_one' : 'text.import_empty_columns'), count($emptyColumns)) }}</summary>
                    <p class="lt-cell-note">{{ sprintf(__('text.import_empty_columns_help'), implode(', ', $emptyColumns)) }}</p>
                </details>
            @endif

            <div class="lt-form-actions">
                <x-global::forms.button tag="a" :link="$backUrl" contentRole="tertiary">{{ __('buttons.back') }}</x-global::forms.button>
                <x-global::forms.button inputType="submit" contentRole="primary">{{ __('buttons.import_next_check') }}</x-global::forms.button>
            </div>
        </form>

        <x-slot:right>
            <x-global::elements.section-header as="h5">{{ __('headlines.import_what_leantime_needs') }}</x-global::elements.section-header>
            {{-- Each item says where its value comes from: a column of the file, the project chosen above, or nothing yet. --}}
            <ul class="lt-checklist" id="import-checklist"
                data-text-column="{{ __('text.import_guide_from_column') }}"
                data-text-columns="{{ __('text.import_guide_from_columns') }}"
                data-text-picker="{{ __('text.import_guide_from_picker') }}"
                data-text-missing="{{ __('text.import_guide_missing') }}">
                @foreach ($guide as $item)
                    @php
                        $columns = array_merge(...array_map(fn (string $field) => $columnsOf[$field] ?? [], $item['fields']));
                        $state = $columns !== [] ? 'done' : ($item['required'] ? 'missing' : 'optional');
                        $source = match (true) {
                            count($columns) === 1 => sprintf(__('text.import_guide_from_column'), $columns[0]),
                            count($columns) > 1 => sprintf(__('text.import_guide_from_columns'), implode(', ', $columns)),
                            $item['required'] => __('text.import_guide_missing'),
                            default => '',
                        };
                    @endphp
                    <li data-fields="{{ implode(',', $item['fields']) }}" data-state="{{ $state }}"
                        @if ($item['required']) data-required @endif
                        @if ($item['picker']) data-picker @endif>
                        <i class="lt-checklist-icon" aria-hidden="true"></i>
                        <div>
                            <span class="lt-checklist-label">
                                {{ $item['label'] }}
                                @unless ($item['required'])<span class="lt-checklist-optional">{{ __('label.import_optional') }}</span>@endunless
                            </span>
                            <span class="lt-checklist-source">{{ $source }}</span>
                            <span class="lt-checklist-hint">{{ $item['hint'] }}</span>
                        </div>
                    </li>
                @endforeach
            </ul>
        </x-slot:right>
    </x-global::layout.content-box>
</div>

<script>
    // Keeps the checklist and the project help in step with the matching as the person changes it.
    (function () {
        const form = document.getElementById('import-fields-form');
        const list = document.getElementById('import-checklist');
        if (!form || !list) {
            return;
        }
        const picker = document.getElementById('importProjectId');

        function update() {
            const columnsOf = {};
            form.querySelectorAll('select[data-import-column]').forEach(function (select) {
                const split = select.value.lastIndexOf('|');
                if (split > -1) {
                    const field = select.value.slice(split + 1);
                    (columnsOf[field] = columnsOf[field] || []).push(select.value.slice(0, split));
                }
            });
            const chosenProject = picker && picker.value ? picker.options[picker.selectedIndex].text : '';

            list.querySelectorAll('li[data-fields]').forEach(function (item) {
                const columns = item.dataset.fields.split(',').flatMap(function (field) { return columnsOf[field] || []; });
                let state = item.hasAttribute('data-required') ? 'missing' : 'optional';
                let source = item.hasAttribute('data-required') ? list.dataset.textMissing : '';
                if (columns.length) {
                    state = 'done';
                    source = (columns.length === 1 ? list.dataset.textColumn : list.dataset.textColumns).replace(/%(?:1\$)?s/, columns.join(', '));
                } else if (item.hasAttribute('data-picker') && chosenProject) {
                    state = 'done';
                    source = list.dataset.textPicker.replace(/%(?:1\$)?s/, chosenProject);
                }
                item.dataset.state = state;
                item.querySelector('.lt-checklist-source').textContent = source;
            });

            const hasProjectColumn = !!columnsOf.projectName;
            document.querySelectorAll('[data-project-help]').forEach(function (help) {
                help.hidden = (help.dataset.projectHelp === 'column') !== hasProjectColumn;
            });
        }

        form.addEventListener('change', update);
        update();
    })();
</script>

@endsection
