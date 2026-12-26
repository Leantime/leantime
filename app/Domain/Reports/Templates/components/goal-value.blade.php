{{--
    One goal metric value using the goal board's units: currency prefix, percent suffix,
    no visible label for plain/legacy numbers. Unknown metric labels are appended only when
    showMetricType is true (report formats show the label once, after the target value).
    A goal without a value reads "–", not 0.
--}}
@props([
    'value' => 0,
    'metricType' => '',
    'showMetricType' => false,
])
@php
    $metricType = (string) ($metricType ?? '');
    $formattedValue = \Leantime\Core\Support\Format::number((float) $value, 1);
    $unitPrefix = $metricType === 'currency' ? __('language.currency') : '';
    $unitSuffix = $metricType === 'percent' ? '%' : '';
    $metricLabel = $showMetricType && ! in_array($metricType, ['', 'number', 'percent', 'currency'], true)
        ? ' '.$metricType
        : '';
@endphp
{{ $value === null ? '–' : $unitPrefix.$formattedValue.$unitSuffix.$metricLabel }}