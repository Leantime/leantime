@extends($layout)
@section('content')

@php
    // The password form is hidden only while another way to sign in is on the page. Plugins print
    // their buttons at the end of the page, so that part is rendered first and placed below.
    ob_start();
@endphp
@dispatchEvent('beforeRegcontentClose')
@php
    $pluginSignIn = (string) ob_get_clean();
    $noLoginForm = $noLoginForm && ($oidcEnabled || \Leantime\Domain\Auth\Services\Auth::offersSignIn($pluginSignIn));
@endphp

<x-global::layout.page-header>
    {!! __('headlines.login') !!}
</x-global::layout.page-header>

<div class="regcontent">
    @dispatchEvent('afterRegcontentOpen')
    {!! $tpl->displayInlineNotification() !!}

    @if ($noLoginForm === false)
        <form id="login" action="{{ BASE_URL }}/auth/login" method="post">
            @csrf
            @dispatchEvent('afterFormOpen')
        <input type="hidden" name="redirectUrl" value="{{ $redirectUrl }}" />

        <div class="">
            <x-global::forms.label for="username">{{ __('label.email') }}</x-global::forms.label>
            <x-global::forms.text-input name="username" id="username" placeholder="{{ __($inputPlaceholder) }}" value="" />
        </div>
        <div class="">
            <x-global::forms.label for="password">{{ __('label.password') }}</x-global::forms.label>
            <x-global::forms.text-input type="password" name="password" id="password" autocomplete="off" placeholder="{{ __('input.placeholders.enter_password') }}" value="" />
            <div class="forgotPwContainer">
                <a href="{{ BASE_URL }}/auth/resetPw" class="forgotPw">{!! __('links.forgot_password') !!}</a>
            </div>
        </div>
            @dispatchEvent('beforeSubmitButton')
        <div class="">
            <x-global::forms.button tag="input" inputType="submit" name="login" contentRole="primary" :labelText="__('buttons.login')" />
        </div>
        <div>
        </div>
            @dispatchEvent('beforeFormClose')

    </form>
    @else
        {!! __('text.no_login_form') !!}<br /><br />
    @endif

    @if ($oidcEnabled)

        @dispatchEvent('beforeOidcButton')

        <div class="">
            @if ($noLoginForm === false)
                <div style="margin-top:20px; border-bottom:1px solid #ccc; with:100%; height:10px; overflow:show; text-align:center; margin-bottom:40px;">
                    <p style="text-align:center; display:inline-block; background:var(--secondary-background); padding:0px 5px;">{!! __('label.or_login_with') !!}</p>
                </div>
            @endif
            <x-global::forms.button tag="a" :link="BASE_URL . '/oidc/login'" contentRole="primary" style="width:100%;">{!! __('buttons.oidclogin') !!}</x-global::forms.button>
        </div>
    @endif

    {!! $pluginSignIn !!}
</div>

@endsection
