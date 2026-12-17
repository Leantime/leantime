@props([
    'current' => '',
    'orientation' => 'horizontal',
    'variant' => '',
])

{{-- Sign-up progress: the account, then the four set-up questions. Uses navigation.steps. --}}
@php
    $onboardingSteps = [
        'account' => __('setup.step.account'),
        'mode' => __('setup.step.mode'),
        'look' => __('setup.step.look'),
        'text' => __('setup.step.text'),
        'background' => __('setup.step.background'),
    ];
    // Past the last step when the flow is finished (current = '').
    $currentPosition = $current === '' ? count($onboardingSteps) + 1 : array_search($current, array_keys($onboardingSteps), true) + 1;
@endphp

<x-global::navigation.steps :steps="array_values($onboardingSteps)" :current="$currentPosition" :orientation="$orientation" :variant="$variant" />
