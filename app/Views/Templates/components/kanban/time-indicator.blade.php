@props([
    'type' => null
])

@php
if (!$type) {
    return;
}

$configs = [
    'dueSoon' => ['icon' => '⏳', 'label' => __('label.time_alert_due_soon')],
    'overdue' => ['icon' => '⏰', 'label' => __('label.time_alert_overdue')],
    'stale' => ['icon' => '💤', 'label' => __('label.time_alert_stale')]
];

$config = $configs[$type] ?? null;
if (!$config) {
    return;
}
@endphp

<span {{ $attributes->merge(['class' => 'time-indicator']) }}
      role="img"
      style="font-size: 18px; width: 18px; height: 18px; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0;"
      data-tippy-content="{{ $config['label'] }}"
      aria-label="{{ $config['label'] }}">{{ $config['icon'] }}</span>
