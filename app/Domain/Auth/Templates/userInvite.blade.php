@extends($layout)

@section('entryLeft')
    <div class="lt-setup-rail">
        <p class="lt-setup-rail__welcome">{{ __('setup.welcome') }}</p>
        <x-auth::onboardingProgress current="account" orientation="vertical" variant="on-color" />
    </div>
@endsection

@section('content')

<x-auth::setupScreen :number="1" :title="__('setup.account.title')" :lead="__('setup.account.lead')" :name="$user['firstname'] ?? ''" :mode="($hasColorModeChoice ?? false) ? $userColorMode : $themeCore->getColorMode()" :look="$userTheme ?? $themeCore->getActive()">

    <?php $tpl->dispatchTplEvent('afterPageHeaderClose'); ?>
    <div class="regcontent">
        <?php $tpl->dispatchTplEvent('afterRegcontentOpen'); ?>

        <form id="resetPassword" action="" method="post">
            <?php $tpl->dispatchTplEvent('afterFormOpen'); ?>

            <?php echo $tpl->displayInlineNotification(); ?>

            <input type="hidden" name="step" value="1"/>

            <div class="tw-mb-4">
                <x-global::forms.label for="name">{{ __('label.name') }}</x-global::forms.label>
                <input type="text" name="name" id="name" autocomplete="name" placeholder="{{ __('input.placeholders.name') }}" value="{{ $user['firstname'] }}" data-setup-name-input />
            </div>
            <div class="tw-mb-4">
                <x-global::forms.label for="jobTitle">{{ __('label.role_or_title') }}</x-global::forms.label>
                <input type="text" name="jobTitle" id="jobTitle" autocomplete="organization-title" placeholder="{{ __('input.placeholders.jobtitle') }}" value="{{ $user['jobTitle'] }}" />
            </div>
            <div class="tw-mb-4">
                <x-global::forms.label for="password">{{ __('label.password') }}</x-global::forms.label>
                <input type="password" name="password" autocomplete="new-password" id="password" placeholder="{{ __('input.placeholders.enter_new_password') }}" aria-describedby="passwordRules" />
                <span id="pwStrength"></span>
                <small id="passwordRules">{{ __('label.passwordRequirements') }}</small>
            </div>

            <input type="hidden" name="saveAccount" value="1" />
            <?php $tpl->dispatchTplEvent('beforeSubmitButton'); ?>
            <div class="tw-mt-6">
                <x-global::forms.button inputType="submit" contentRole="primary" name="createAccount" :labelText="__('setup.continue')" />
            </div>
            <?php $tpl->dispatchTplEvent('beforeFormClose'); ?>
        </form>
        <?php $tpl->dispatchTplEvent('beforeRegcontentClose'); ?>
    </div>

</x-auth::setupScreen>

<script>
    leantime.usersController.checkPWStrength('password');

    // The preview's "Hi <name>" follows what is typed.
    (function () {
        var input = document.querySelector('[data-setup-name-input]');
        var target = document.querySelector('[data-setup-name]');
        if (!input || !target) {
            return;
        }
        input.addEventListener('input', function () {
            target.textContent = input.value.split(' ')[0];
        });
    })();
</script>

@endsection
