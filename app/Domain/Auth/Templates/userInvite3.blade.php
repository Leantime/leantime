@extends($layout)

@section('content')

<x-auth::onboardingProgress current="personalization" />

<h2>{{ __('headlines.onboarding_make_it_yours') }}</h2>
<p>{{ __('text.onboarding_make_it_yours') }}</p>

<div class="regcontent">

    <form id="resetPassword" action="" method="post">
        <input type="hidden" name="step" value="3" />

        {!! $tpl->displayInlineNotification() !!}

        <div class="form-group">
            <x-global::forms.label>{{ __('label.colormode') }}</x-global::forms.label>
            <div class="tw-flex tw-flex-wrap">
                <x-global::selectable :selected="($userColorMode == 'light') ? 'true' : ''" :id="'light'" :name="'colormode'" :value="'light'" :label="__('label.light')" onclick="leantime.snippets.toggleTheme('light')">
                    <label for="colormode-light" style="width:120px;">
                        <i class="fa-solid fa-sun tw-font-xxl" aria-hidden="true"></i>
                    </label>
                </x-global::selectable>
                <x-global::selectable :selected="($userColorMode == 'dark') ? 'true' : ''" :id="'dark'" :name="'colormode'" :value="'dark'" :label="__('label.dark')" onclick="leantime.snippets.toggleTheme('dark')">
                    <label for="colormode-dark" style="width:120px;">
                        <i class="fa-solid fa-moon tw-font-xxl" aria-hidden="true"></i>
                    </label>
                </x-global::selectable>
            </div>
        </div>

        <div class="form-group">
            <x-global::forms.label>{{ __('label.onboarding_background') }}</x-global::forms.label>
            <div class="tw-flex tw-flex-wrap">
                @foreach($availableColorSchemes as $key => $scheme)
                    <x-global::selectable :selected="($userColorScheme == $key) ? 'true' : ''" :id="$key" :name="'colorscheme'" :value="$key" :label="__($scheme['name'])" onclick="leantime.snippets.toggleColors('{{ $scheme['primaryColor'] }}','{{ $scheme['secondaryColor'] }}');">
                        <label for="colorscheme-{{ $key }}" class="tw-block"
                               style="width:96px; height:60px; margin:0; border-radius:10px; background:linear-gradient(135deg, {{ $scheme['primaryColor'] }} 20%, {{ $scheme['secondaryColor'] }} 100%);">
                        </label>
                    </x-global::selectable>
                @endforeach
            </div>
        </div>

        <div class="form-group">
            <x-global::forms.label>{{ __('label.readability') }}</x-global::forms.label>
            <div class="tw-flex tw-flex-wrap">
                @foreach($availableFonts as $key => $font)
                    <x-global::selectable data-tippy-content="{{ $fontTooltips[$key] }}" :selected="($themeFont == $font) ? 'true' : ''" :id="$key" :name="'themeFont'" :value="$font" :label="$font" onclick="leantime.snippets.toggleFont('{{ $font }}')">
                        <x-global::forms.label for="selectable-{{ $key }}" class="font tw-w-[150px]" style="font-family:'{{ $font }}'; font-size:16px;">
                            {{ __('text.font_preview_sentence') }}
                        </x-global::forms.label>
                    </x-global::selectable>
                @endforeach
            </div>
        </div>

        <div class="tw-text-right">
            <x-global::forms.button tag="a" link="{{ BASE_URL }}/auth/userInvite/{{ $inviteId }}" contentRole="tertiary" style="width:auto; margin-right:10px">{{ __('buttons.back') }}</x-global::forms.button>
            <input type="submit" name="createAccount" class="tw-w-auto" style="width:auto" value="{{ __('buttons.next') }}" />
        </div>

    </form>

</div>

@endsection
