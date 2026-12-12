{{--
    tickets::milestone-progress — a milestone's due date, percent done and progress bar.

    Props:
      due          mixed        Due date (database date string or Carbon). Empty shows "no date".
      percentDone  float        0–100.
      color        string|null  Bar colour as hex, with or without '#' ('1b75bb'), or 'default'/null for the theme.
      noText       bool         Only the bar, without the due date and percent line.
--}}
@props([
    'due' => null,
    'percentDone' => 0,
    'color' => null,
    'noText' => false,
])

@php
    // Whole percents, like feedback.progress: "33% Complete", not "33.33%" or "0.00%".
    $percentLabel = sprintf(__('text.percent_complete'), (int) round((float) $percentDone));
    $hex = is_string($color) ? ltrim($color, '#') : '';
    $barColor = preg_match('/^(?:[0-9a-fA-F]{3,4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/', $hex) ? '#'.$hex : null;
@endphp

@if (! $noText)
    <div class="row progress-wrapper">
        <div class="col-md-7 percent-label">
            {{ __('label.due') }}
            {{ format($due)->date(__('text.no_date_defined')) }}
        </div>
        <div class="col-md-5 percent-label" style="text-align:right">
            {{ $percentLabel }}
        </div>
    </div>
@endif
<div class="row">
    <div class="col-md-12">
        <x-global::feedback.progress :value="$percentDone" :color="$barColor" :label="$percentLabel" :data-tippy-content="$percentLabel" />
    </div>
</div>
