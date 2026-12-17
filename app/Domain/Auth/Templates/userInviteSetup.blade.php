@extends($layout)

{{--
    Sign-up set-up screens (steps 2 to 5): one question each, with a live preview. Built from the
    existing components as they are: selectable for the choices, forms.button for the buttons.
--}}
@php
    $setupKey = $setup['key'];
    $choiceName = $setup['choice'];
    $isLast = $setupStep >= \Leantime\Domain\Auth\Controllers\UserInvite::STEP_LAST;

    $choices = match ($setupKey) {
        'mode' => [
            ['value' => 'light', 'title' => __('setup.mode.light'), 'sub' => '', 'icon' => 'fa-solid fa-sun', 'selected' => $userColorMode === 'light', 'onclick' => "leantime.snippets.toggleTheme('light')"],
            ['value' => 'dark', 'title' => __('setup.mode.dark'), 'sub' => '', 'icon' => 'fa-solid fa-moon', 'selected' => $userColorMode === 'dark', 'onclick' => "leantime.snippets.toggleTheme('dark')"],
        ],
        'look' => collect($availableThemes)->map(fn ($theme, $key) => [
            'value' => $key,
            'title' => match ($key) { 'default' => __('setup.look.full'), 'minimal' => __('setup.look.calm'), default => $theme['name'] },
            'sub' => match ($key) { 'default' => __('setup.look.full_sub'), 'minimal' => __('setup.look.calm_sub'), default => '' },
            'icon' => $key === 'minimal' ? 'fa-regular fa-square' : 'fa-solid fa-palette',
            'selected' => $userTheme === $key,
            'onclick' => "leantime.snippets.toggleBg('".e($key)."')",
        ])->values()->all(),
        'text' => collect($availableFonts)->map(fn ($font, $key) => [
            'value' => $font,
            'title' => match ($key) { 'roboto' => __('setup.text.standard'), 'atkinson' => __('setup.text.easier'), 'shantell' => __('setup.text.handwritten'), default => $font },
            'sub' => $key === 'atkinson' ? __('setup.text.easier_sub') : '',
            'icon' => '',
            'font' => $font,
            'selected' => $themeFont === $font,
            'onclick' => "leantime.snippets.toggleFont('".e($font)."')",
        ])->values()->all(),
        'background' => collect($setupBackgrounds)->map(fn ($scheme, $key) => [
            'value' => $key,
            'title' => __($scheme['name']),
            'sub' => '',
            'icon' => '',
            'swatch' => 'linear-gradient(45deg, '.$scheme['primaryColor'].' 20%, '.$scheme['secondaryColor'].' 100%)',
            'selected' => $userColorScheme === $key || ($key === 'themeDefault' && ! isset($setupBackgrounds[$userColorScheme])),
            'onclick' => "leantime.snippets.toggleColors('".e($scheme['primaryColor'])."','".e($scheme['secondaryColor'])."')",
        ])->values()->all(),
    };

    $lead = $setupKey === 'mode' && ! $hasColorModeChoice ? __('setup.mode.lead_matched') : __('setup.'.$setupKey.'.lead');
@endphp

@section('entryLeft')
    <div class="welcomeContent"><h1 class="mainWelcome">{{ __('setup.welcome') }}</h1></div>
@endsection

@section('content')

<x-auth::setupScreen :step="$setupKey" :number="$setupStep" :title="__('setup.'.$setupKey.'.title')" :lead="$lead" :name="$user['firstname'] ?? ''" :mode="$userColorMode" :look="$userTheme">

    <form action="" method="post" data-setup-choice="{{ $setupKey }}">
        {!! $tpl->displayInlineNotification() !!}
        <input type="hidden" name="setupStep" value="{{ $setupStep }}" />

        <div class="tw-flex tw-flex-wrap">
            @foreach ($choices as $choice)
                <x-global::selectable :selected="$choice['selected'] ? 'true' : ''" :id="$setupKey.'-'.$loop->index" :name="$choiceName" :value="$choice['value']" :label="$choice['title']" onclick="{{ $choice['onclick'] }}">
                    @if (! empty($choice['swatch']))
                        <label for="selectable-{{ $setupKey }}-{{ $loop->index }}" class="tw-block tw-m-0"
                               style="width:96px; height:60px; border-radius:10px; background: {{ $choice['swatch'] }};"></label>
                    @elseif (! empty($choice['font']))
                        <x-global::forms.label for="selectable-{{ $setupKey }}-{{ $loop->index }}" class="font tw-w-[150px]" style="font-family:'{{ $choice['font'] }}'; font-size:16px;">
                            {{ __('text.font_preview_sentence') }}
                            @if ($choice['sub'] !== '')
                                <small class="tw-block tw-mt-1" style="font-family: var(--primary-font-family); font-size: 12px;">{{ $choice['sub'] }}</small>
                            @endif
                        </x-global::forms.label>
                    @else
                        <label for="selectable-{{ $setupKey }}-{{ $loop->index }}" class="tw-w-[150px]">
                            <i class="{{ $choice['icon'] }} tw-font-xxl" aria-hidden="true"></i>
                            @if ($choice['sub'] !== '')
                                <small class="tw-block tw-mt-1">{{ $choice['sub'] }}</small>
                            @endif
                        </label>
                    @endif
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
            @unless ($isLast)
                <x-global::forms.button inputType="submit" contentRole="link" name="skip" value="1" :labelText="__('setup.skip')" />
            @endunless
        </div>
    </form>

</x-auth::setupScreen>

<script>
    // The small My Work follows the light or dark and how-much-on-screen choices.
    jQuery(function () {
        var preview = document.querySelector('.lt-setup-preview');
        jQuery('.selectable-colorMode').on('click', function () {
            if (preview) { preview.dataset.mode = jQuery(this).find('input').val(); }
        });
        jQuery('.selectable-theme').on('click', function () {
            if (preview) { preview.dataset.look = jQuery(this).find('input').val(); }
        });
    });
</script>

@if ($setupKey === 'mode' && ! $hasColorModeChoice)
    <script>
        // First visit: start on the computer's own light or dark setting.
        (function () {
            if (!window.matchMedia || !window.matchMedia('(prefers-color-scheme: dark)').matches) {
                return;
            }
            // After the selectable component has set up its click handlers.
            jQuery(function () {
                setTimeout(function () {
                    var dark = document.getElementById('selectableWrapper-mode-1');
                    if (dark && !dark.classList.contains('active')) {
                        dark.click();
                    }
                }, 0);
            });
        })();
    </script>
@endif

@endsection
