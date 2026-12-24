@extends($layout)

@section('content')

@php
    /** @var \Leantime\Domain\CsvImport\Models\ImportTable $table */
    $delimiterNames = [
        ',' => __('label.import_separator_comma'),
        ';' => __('label.import_separator_semicolon'),
        "\t" => __('label.import_separator_tab'),
        '|' => __('label.import_separator_pipe'),
    ];
    $columns = array_values($table->headers);
    $leantimeEntities = $leantimeEntities ?? [];
    $chosenEntity = $chosenEntity ?? '';

    // One line about the file: format, sheet, size and heading row. A Trello board has no sheets
    // or heading row to change: its rows are made from the board.
    $isTrello = $table->format === 'trello';
    $summary = [
        match ($table->format) {
            'xlsx' => __('label.import_format_excel'),
            'trello' => __('label.import_format_trello'),
            default => sprintf(__('label.import_format_csv'), $delimiterNames[$table->delimiter] ?? $table->delimiter),
        },
    ];
    if ($table->sheetName() !== null && count($table->sheetNames) > 1) {
        $summary[] = sprintf(__('text.import_summary_sheet'), $table->sheetName());
    }
    $summary[] = sprintf(__($table->rowCount() === 1 ? 'text.import_summary_row' : 'text.import_summary_rows'), number_format($table->rowCount()));
    $summary[] = sprintf(__(count($columns) === 1 ? 'text.import_summary_column' : 'text.import_summary_columns'), number_format(count($columns)));
    if (! $isTrello) {
        $summary[] = sprintf(__('text.import_summary_heading_row'), $table->headerRow);
    }
    $fileIcon = match ($table->format) {
        'xlsx' => 'fa fa-file-excel',
        'trello' => 'fa-brands fa-trello',
        default => 'fa fa-file-csv',
    };
@endphp

<x-global::layout.page-header icon="fa-solid fa-circle-nodes">
    {{ __('headlines.integrations') }} / {{ $provider->name }}
</x-global::layout.page-header>

<div class="maincontent">
    <x-global::layout.content-box>
        @include('connector::submodules.importProgress', ['currentStep' => 'connect'])

        {!! $tpl->displayNotification() !!}

        <x-global::elements.section-header as="h4" :icon="$fileIcon">
            {{ $table->fileName ?? __('headlines.import_file_found') }}
            <x-slot:actions>
                <a href="{{ $provider->stepUrl('connect') }}">{{ __('links.import_different_file') }}</a>
            </x-slot:actions>
        </x-global::elements.section-header>

        @if ($isTrello)
            <p class="lt-cell-note">{{ implode(' · ', $summary) }}</p>
        @else
        {{-- The sheet and heading row were found automatically; "Change" opens them. --}}
        <details class="lt-import-file" @if ($table->rowsAbove > 0) open @endif>
            <summary class="lt-cell-note">{{ implode(' · ', $summary) }} · <span class="lt-import-file-change">{{ __('links.import_change') }}</span></summary>
            <form method="post" action="{{ BASE_URL }}/csvImport/preview?integrationId={{ $integrationId }}" class="lt-import-file-form">
                @if (count($table->sheetNames) > 1)
                    <x-global::forms.field layout="inline" for="sheetIndex" :label="__('label.import_sheet')">
                        <x-global::forms.select name="sheetIndex" id="sheetIndex" width="md">
                            @foreach ($table->sheetNames as $index => $name)
                                <option value="{{ $index }}" @if ($index === $table->sheetIndex) selected @endif>{{ $name }}</option>
                            @endforeach
                        </x-global::forms.select>
                    </x-global::forms.field>
                @endif
                <x-global::forms.field layout="inline" for="headerRow" :label="__('label.import_headings_on_row')">
                    <div class="lt-field-row">
                        {{-- The rows that hold something, by their number in the file, with their first values. --}}
                        <x-global::forms.select name="headerRow" id="headerRow" width="md">
                            @foreach (($table->headerRowChoices ?: [$table->headerRow => '']) as $row => $firstValues)
                                <option value="{{ $row }}" @if ($row === $table->headerRow) selected @endif>{{ $firstValues !== '' ? $row.' · '.$firstValues : $row }}</option>
                            @endforeach
                        </x-global::forms.select>
                        <x-global::forms.button inputType="submit" contentRole="secondary">{{ __('buttons.import_change') }}</x-global::forms.button>
                    </div>
                </x-global::forms.field>
            </form>
        </details>
        @endif

        @if ($table->archived > 0)
            <x-global::feedback.alert tone="info">
                {{ $table->archived === 1
                    ? __('text.import_trello_archived')
                    : sprintf(__('text.import_trello_archived_many'), number_format($table->archived)) }}
            </x-global::feedback.alert>
        @endif

        @if (($missingKeyHint ?? null) !== null)
            <x-global::feedback.alert tone="info">{{ __($missingKeyHint) }}</x-global::feedback.alert>
        @endif

        @if ($table->linkCards > 0)
            <x-global::feedback.alert tone="info">
                {{ $table->linkCards === 1
                    ? __('text.import_trello_link_cards_one')
                    : sprintf(__('text.import_trello_link_cards'), number_format($table->linkCards)) }}
            </x-global::feedback.alert>
        @endif

        @if ($table->rowsAbove > 0)
            <x-global::feedback.alert tone="info">
                {{ $table->rowsAbove === 1
                    ? sprintf(__('text.import_row_above_headings'), $table->headerRow)
                    : sprintf(__('text.import_rows_above_headings'), $table->rowsAbove, $table->headerRow) }}
                {{-- The builder adds the plan's name above the table as the last column (Planner). --}}
                @if (last($table->headers) === \Leantime\Domain\CsvImport\Services\TableBuilder::PLAN_NAME)
                    {{ __('text.import_plan_name_column') }}
                @endif
            </x-global::feedback.alert>
        @endif

        @if ($largeFile)
            <x-global::feedback.alert tone="warning">{{ __('text.import_large_file') }}</x-global::feedback.alert>
        @endif

        <form method="post" action="{{ $provider->stepUrl('fields', (int) $integrationId) }}">
            <input type="hidden" name="providerEntities" value="default" />

            {{-- A recognised tool's export starts on what its rows are, and the hint says so; any other
                 file starts on nothing chosen, with a hint about what most files are. --}}
            @php
                $suggestedEntity = $suggestedEntity ?? null;
                $entityHelp = match (true) {
                    $suggestedEntity !== null => sprintf(__('text.import_what_is_each_row_chosen'), $preset['name'], $leantimeEntities[$suggestedEntity]['name']),
                    ($preset ?? null) !== null => sprintf(__('text.import_what_is_each_row_preset'), $preset['name']),
                    default => __('text.import_what_is_each_row'),
                };
            @endphp
            <div class="lt-import-question">
            <x-global::forms.field for="leantimeEntities" :label="__('label.import_what_is_each_row')" :help="$entityHelp">
                <x-global::forms.select name="leantimeEntities" id="leantimeEntities" width="md" required aria-describedby="leantimeEntities-help">
                    <option value="" @if ($chosenEntity === '') selected @endif disabled>{{ __('label.import_choose') }}</option>
                    @foreach ($leantimeEntities as $key => $entity)
                        <option value="{{ $key }}" @if ($chosenEntity === $key) selected @endif>{{ $entity['name'] }}</option>
                    @endforeach
                </x-global::forms.select>
            </x-global::forms.field>
            </div>

            <x-global::elements.section-header as="h5">{{ __('headlines.import_first_rows') }}</x-global::elements.section-header>
            {{-- Wide files scroll sideways inside the box instead of widening the page. --}}
            <div class="tw-overflow-x-auto">
                <table class="table table-bordered">
                    <thead>
                        <tr>
                            <th>{{ __('label.import_row') }}</th>
                            @foreach ($columns as $heading)
                                <th>{{ $heading }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($preview as $row)
                            <tr>
                                <td>{{ $row[\Leantime\Domain\CsvImport\Models\ImportTable::ROW_KEY] ?? '' }}</td>
                                @foreach ($columns as $heading)
                                    <td>{{ \Illuminate\Support\Str::limit((string) ($row[$heading] ?? ''), 80) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- A move this import can't do well (comments, subtasks, several tools) is what the MCP Server plugin is for. --}}
            <x-global::feedback.alert tone="info" icon="fa fa-wand-magic-sparkles" :title="__('headlines.import_complicated')">
                @if ($mcpServerEnabled ?? false)
                    {{ sprintf(__('text.import_complicated_connected'), BASE_URL.'/mcp') }}
                @else
                    {{ __('text.import_complicated_plugin') }}
                    <x-slot:actions>
                        <x-global::forms.button tag="a" link="{{ BASE_URL }}/plugins/marketplace" contentRole="secondary">{{ __('links.import_complicated_plugin') }}</x-global::forms.button>
                    </x-slot:actions>
                @endif
            </x-global::feedback.alert>

            <div class="lt-form-actions">
                <x-global::forms.button tag="a" link="{{ BASE_URL }}/connector/show" contentRole="tertiary">{{ __('buttons.cancel') }}</x-global::forms.button>
                <x-global::forms.button inputType="submit" contentRole="primary">{{ __('buttons.import_next_match') }}</x-global::forms.button>
            </div>
        </form>
    </x-global::layout.content-box>
</div>

@endsection
