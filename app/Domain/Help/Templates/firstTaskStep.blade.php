<div style="max-width:700px;">
    <form class="onboardingModal" method="post" id="firstTaskOnboarding" action="{{ BASE_URL }}/help/firstLogin?step={{ $nextStep }}">
        <input type="hidden" name="currentStep" value="{{ $currentStep }}" />
        <div class="row">
            <div class="col-md-8">
                <h1>{{ __('headlines.first_task_one_todo') }}</h1>
                <br />
                <x-global::forms.field for="firstTask" :label="__('label.first_task_question')" :help="__('text.first_task_where')">
                    <x-global::forms.text-input width="full" id="firstTask" name="headline" value="" placeholder="{{ __('input.placeholder.first_task_example') }}" aria-describedby="firstTask-help" required />
                </x-global::forms.field>
                <br />
                <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.add_my_todo')" />
                <x-global::forms.button contentRole="link" inputType="submit" name="skip" value="skip" formnovalidate :labelText="__('links.not_now')" />
            </div>
            <div class="col-md-4">
                <div class='svgContainer' style="width:300px; margin-top:40px;">
                    {!! file_get_contents(ROOT . "/dist/images/svg/undraw_happy_news_re_tsbd.svg") !!}
                </div>
            </div>
        </div>
    </form>
</div>
