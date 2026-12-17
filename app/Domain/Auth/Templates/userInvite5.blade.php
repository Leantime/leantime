@extends($layout)

@section('content')

    <x-auth::onboardingProgress current="" />

<h2>{{ __('headlines.onboarding_all_set') }}</h2>
<p>{{ __('text.onboarding_where_to_start') }}</p>

<div class="regcontent">

    <form id="resetPassword" action="" method="post">

        <input type="hidden" name="step" value="5"/>
        <input type="hidden" name="complete" value="1"/>

        {!! $tpl->displayInlineNotification() !!}

        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(220px, 1fr)); gap:16px;">
            <x-global::elements.card style="height:100%;">
                <strong>{{ __('label.onboarding_on_the_web') }}</strong><br />
                <span>{{ __('text.onboarding_on_the_web') }}</span><br /><br />
                <x-global::forms.button inputType="submit" contentRole="primary" name="next" value="web" :labelText="__('buttons.onboarding_keep_going_web')" />
            </x-global::elements.card>
            <x-global::elements.card style="height:100%;">
                <strong>{{ __('label.onboarding_on_your_phone') }}</strong><br />
                <span>{{ __('text.onboarding_on_your_phone') }}</span><br /><br />
                <x-global::forms.button inputType="submit" contentRole="secondary" name="next" value="app" onclick="window.open('{{ \Leantime\Domain\Auth\Controllers\UserInvite::MOBILE_APP_GUIDE }}', '_blank', 'noopener');" :labelText="__('buttons.onboarding_get_phone_app')" />
            </x-global::elements.card>
        </div>

    </form>

</div>

@endsection
