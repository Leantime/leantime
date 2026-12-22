@extends($layout)

{{--
    Sign-up set-up screens (steps 2 to 5): one question each, with a live preview. Built from the
    existing components: selectable (its row variant) for the choices, forms.button for the buttons.
--}}
@php
    $setupKey = $setup['key'];
    $choiceName = $setup['choice'];
    $isLast = $setupStep >= \Leantime\Domain\Auth\Controllers\UserInvite::STEP_LAST;

    $choices = match ($setupKey) {
        'mode' => [
            ['value' => 'light', 'title' => __('setup.mode.light'), 'sub' => '', 'icon' => 'fa-solid fa-sun', 'selected' => $userColorMode === 'light'],
            ['value' => 'dark', 'title' => __('setup.mode.dark'), 'sub' => '', 'icon' => 'fa-solid fa-moon', 'selected' => $userColorMode === 'dark'],
        ],
        'look' => collect($availableThemes)->map(fn ($theme, $key) => [
            'value' => $key,
            'title' => match ($key) { 'default' => __('setup.look.full'), 'minimal' => __('setup.look.calm'), default => $theme['name'] },
            'sub' => match ($key) { 'default' => __('setup.look.full_sub'), 'minimal' => __('setup.look.calm_sub'), default => '' },
            'icon' => $key === 'minimal' ? 'fa-regular fa-square' : 'fa-solid fa-palette',
            'selected' => $userTheme === $key,
        ])->values()->all(),
        'text' => collect($availableFonts)->map(fn ($font, $key) => [
            'value' => $font,
            'title' => match ($key) { 'roboto' => __('setup.text.standard'), 'atkinson' => __('setup.text.easier'), 'shantell' => __('setup.text.handwritten'), default => $font },
            'sub' => $key === 'atkinson' ? __('setup.text.easier_sub') : '',
            'icon' => '',
            'font' => $font,
            'selected' => $themeFont === $font,
        ])->values()->all(),
        // Only plain hex colours, checked in UserInvite::setupBackgrounds().
        'background' => collect($setupBackgrounds)->map(fn ($scheme, $key) => [
            'value' => $key,
            'title' => __($scheme['name']),
            'sub' => '',
            'icon' => '',
            'swatch' => 'linear-gradient(45deg, '.$scheme['primaryColor'].' 20%, '.$scheme['secondaryColor'].' 100%)',
            'selected' => $userColorScheme === $key || ($key === 'themeDefault' && ! isset($setupBackgrounds[$userColorScheme])),
            'accents' => [$scheme['primaryColor'], $scheme['secondaryColor']],
        ])->values()->all(),
    };

    $lead = $setupKey === 'mode' && ! $hasColorModeChoice ? __('setup.mode.lead_matched') : __('setup.'.$setupKey.'.lead');
@endphp

@section('entryLeft')
    <div class="lt-setup-rail">
        <p class="lt-setup-rail__welcome">{{ __('setup.welcome') }}</p>
        <x-auth::onboardingProgress :current="$setupKey" orientation="vertical" variant="on-color" />
    </div>
@endsection

@section('content')

<x-auth::setupScreen :number="$setupStep" :title="__('setup.'.$setupKey.'.title')" :lead="$lead" :name="$user['firstname'] ?? ''" :mode="($hasColorModeChoice ?? false) ? $userColorMode : $themeCore->getColorMode()" :look="$userTheme ?? $themeCore->getActive()">

    {{-- Js/signupSetup.js shows each choice in the preview as it is picked. --}}
    <form action="" method="post" data-setup-choice="{{ $setupKey }}" @if ($setupKey === 'mode' && ! $hasColorModeChoice) data-setup-match-computer @endif>
        {!! $tpl->displayInlineNotification() !!}
        <input type="hidden" name="setupStep" value="{{ $setupStep }}" />

        <div role="radiogroup" aria-label="{{ __('setup.'.$setupKey.'.title') }}">
            @foreach ($choices as $choice)
                <x-global::selectable class="selectable--row" :selected="$choice['selected'] ? 'true' : ''" :id="$setupKey.'-'.$loop->index" :name="$choiceName" :value="$choice['value']" :label="$choice['title']" :data-accent1="$choice['accents'][0] ?? null" :data-accent2="$choice['accents'][1] ?? null">
                    @if (! empty($choice['swatch']))
                        <span class="tw-block tw-flex-none tw-w-[30px] tw-h-[30px] tw-rounded-lg" style="background: {{ $choice['swatch'] }};" aria-hidden="true"></span>
                    @elseif ($choice['icon'] !== '')
                        <i class="{{ $choice['icon'] }} tw-w-[22px] tw-text-center tw-text-lg" style="color: var(--accent1);" aria-hidden="true"></i>
                    @endif
                    <span>
                        <span class="selectable-title" @if (! empty($choice['font'])) style="font-family: '{{ $choice['font'] }}';" @endif>{{ $choice['title'] }}</span>
                        @if ($choice['sub'] !== '')
                            <span class="selectable-desc">{{ $choice['sub'] }}</span>
                        @endif
                    </span>
                </x-global::selectable>
            @endforeach
        </div>

        @if ($setupKey === 'background')
            <p class="tw-mt-1 tw-mb-0">{{ __('setup.background.more') }}</p>
        @endif

        {{-- What this changes: a tinted plate, always visible (not a tooltip). --}}
        <p class="lt-setup__note">
            <i class="fa fa-circle-info" aria-hidden="true"></i>
            <span><strong>{{ __('setup.changes') }}</strong> {{ __('setup.'.$setupKey.'.note') }}</span>
        </p>

        <div class="tw-mt-6">
            <x-global::forms.button inputType="submit" contentRole="primary" :labelText="$isLast ? __('setup.go') : __('setup.continue')" />
            {{-- On every screen, the last too: finish without saving this one. --}}
            <x-global::forms.button inputType="submit" contentRole="link" name="skip" value="1" :labelText="__('setup.skip')" />
        </div>
    </form>

</x-auth::setupScreen>

@endsection
