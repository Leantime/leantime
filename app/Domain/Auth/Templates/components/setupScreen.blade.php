@props([
    'step' => 'account',
    'number' => 1,
    'title' => '',
    'lead' => '',
    'name' => '',
    'mode' => 'light',
    'look' => 'default',
])

{{--
    Sign-up: one screen. The step list, then the question, then a small My Work. Built from the
    existing components (navigation.steps via onboardingProgress, selectable, forms.*); setup.css
    only lays out the columns and draws the preview.
--}}
<div class="lt-setup">
    <div class="lt-setup__steps">
        <x-auth::onboardingProgress :current="$step" orientation="vertical" />
    </div>
    <div class="lt-setup__ask">
        <p class="tw-mb-2 tw-text-sm tw-opacity-75">{{ sprintf(__('setup.count'), $number, \Leantime\Domain\Auth\Controllers\UserInvite::STEP_LAST) }}</p>
        <h1 class="tw-m-0 tw-mb-2 tw-text-3xl tw-font-semibold">{{ $title }}</h1>
        <p class="tw-mb-6 tw-text-lg tw-opacity-75">{{ $lead }}</p>
        {{ $slot }}
    </div>
    <x-auth::setupPreview :name="$name" :mode="$mode" :look="$look" />
</div>
