{{-- The check table: one column per matched column, the rows as Leantime will save them. --}}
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
    {{-- With problems, at most 200 rows that need a fix are shown (ReviewTable::PROBLEM_ROWS_SHOWN). --}}
    @php($hiddenProblems = $review['hiddenProblemRows'] ?? 0)
    @php($hiddenFine = $review['hiddenRows'] - $hiddenProblems)
    <p class="lt-cell-note">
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
