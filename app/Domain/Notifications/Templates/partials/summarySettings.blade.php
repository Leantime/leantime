{{--
    "Morning summary", "Weekly summary", "Quick plan for tomorrow" and "To-do reminders" sections of the Notifications tab
    (Hxcontrollers\SummarySettings). They sit below the notifications form and its Save button, so
    they have no Save of their own: each section saves as soon as something in it changes and says
    "Saved." next to itself.

    Every section posts the whole form, so they share one queue on the form (hx-sync
    "queue last"): a quick second change waits, and the last save carries the latest choices.

    The fields stay as they are while saving (hx-swap="none"): only the status lines and the weekly
    "with your morning summary" note come back (fragment "saved", out-of-band), so focus and a
    half-typed time are never replaced. A switch that is off hides its fields with CSS (:has), so
    nothing waits on the server to show or hide.
--}}
@fragment('form')
<div id="reminderSettings" class="lt-summary-settings">
    @include('notifications::partials.schedulerWarning', ['show' => $showSchedulerWarning])

    @if (! $settings['workspaceEnabled'])
        <x-global::feedback.alert tone="info">{{ __('reminders.settings_workspace_off') }}</x-global::feedback.alert>
    @endif

    <form id="reminderSettingsForm" onsubmit="return false;">
        <hr />
        <section class="lt-summary-section"
            hx-post="{{ BASE_URL }}/hx/notifications/summarySettings/save" hx-trigger="change" hx-swap="none" hx-sync="#reminderSettingsForm:queue last"
            hx-vals='{"section": "morning"}'>
            <x-global::elements.section-header :description="__('reminders.settings_description')">
                {{ __('reminders.settings_heading') }}
                <x-slot:actions>
                    <input type="hidden" name="summary" value="0" />
                    <x-global::forms.checkbox variant="toggle" name="summary" value="1" id="reminderSummary" :checked="$settings['summary']"
                        aria-label="{{ __('reminders.settings_summary') }}" />
                </x-slot:actions>
            </x-global::elements.section-header>

            <div class="lt-summary-when lt-summary-when--morning">
                <x-global::forms.label for="reminderSummaryTime">{{ __('reminders.settings_send_at') }}</x-global::forms.label>
                <x-global::forms.text-input type="time" name="summaryTime" id="reminderSummaryTime" value="{{ $settings['summaryTime'] }}" step="60" required />
            </div>
            <p class="lt-summary-status" id="reminderStatusMorning" role="status"></p>
        </section>

        <hr />
        <section class="lt-summary-section"
            hx-post="{{ BASE_URL }}/hx/notifications/summarySettings/save" hx-trigger="change" hx-swap="none" hx-sync="#reminderSettingsForm:queue last"
            hx-vals='{"section": "weekly"}'>
            <x-global::elements.section-header :description="__('reminders.weekly_settings_description')">
                {{ __('reminders.weekly_settings_heading') }}
                <x-slot:actions>
                    <input type="hidden" name="weekly" value="0" />
                    <x-global::forms.checkbox variant="toggle" name="weekly" value="1" id="reminderWeekly" :checked="$settings['weekly']"
                        aria-label="{{ __('reminders.weekly_settings_on') }}" />
                </x-slot:actions>
            </x-global::elements.section-header>

            <div class="lt-summary-weekly-fields">
                <div class="lt-summary-when">
                    <x-global::forms.label for="reminderWeeklyDay">{{ __('reminders.weekly_settings_send_on') }}</x-global::forms.label>
                    <x-global::forms.select name="weeklyDay" id="reminderWeeklyDay">
                        @foreach ($weekDays as $isoDay => $dayName)
                            <option value="{{ $isoDay }}" @selected($settings['weeklyDay'] === $isoDay)>{{ $dayName }}</option>
                        @endforeach
                    </x-global::forms.select>
                    {{-- Its own time only counts while the morning summary is off (ReminderSettings::weeklySendTime). --}}
                    <span class="lt-summary-weekly-own-time">
                        <x-global::forms.label for="reminderWeeklyTime">{{ __('reminders.weekly_settings_at') }}</x-global::forms.label>
                        <x-global::forms.text-input type="time" name="weeklyTime" id="reminderWeeklyTime" value="{{ $settings['weeklyTime'] }}" step="60" required />
                    </span>
                </div>
                <p class="lt-summary-note lt-summary-weekly-with-morning" id="reminderWeeklyWithMorning">@include('notifications::partials.summarySettingsWithMorning')</p>

                <div class="lt-summary-lookback">
                    <input type="hidden" name="weeklyLookBack" value="0" />
                    <x-global::forms.checkbox variant="toggle" name="weeklyLookBack" value="1" id="reminderWeeklyLookBack" :checked="$settings['weeklyLookBack']">{{ __('reminders.weekly_settings_lookback') }}</x-global::forms.checkbox>
                </div>
            </div>
            <p class="lt-summary-status" id="reminderStatusWeekly" role="status"></p>
        </section>

        <p class="lt-summary-note">{{ __('reminders.settings_delivery') }} {{ sprintf(__('reminders.settings_times_timezone'), $settings['timezone']) }}</p>

        <hr />
        <section class="lt-summary-section"
            hx-post="{{ BASE_URL }}/hx/notifications/summarySettings/save" hx-trigger="change" hx-swap="none" hx-sync="#reminderSettingsForm:queue last"
            hx-vals='{"section": "quickPlan"}'>
            <x-global::elements.section-header :description="__('quickplan.settings_description')">
                {{ __('quickplan.settings_heading') }}
                <x-slot:actions>
                    <input type="hidden" name="quickPlan" value="0" />
                    <x-global::forms.checkbox variant="toggle" name="quickPlan" value="1" id="reminderQuickPlan" :checked="$quickPlanOn"
                        aria-label="{{ __('quickplan.settings_on') }}" />
                </x-slot:actions>
            </x-global::elements.section-header>
            <p class="lt-summary-status" id="reminderStatusQuickPlan" role="status"></p>
        </section>

        <hr />
        <section class="lt-summary-section"
            hx-post="{{ BASE_URL }}/hx/notifications/summarySettings/save" hx-trigger="change" hx-swap="none" hx-sync="#reminderSettingsForm:queue last"
            hx-vals='{"section": "reminders"}'>
            <x-global::elements.section-header :description="__('reminders.task_reminders_description')">
                {{ __('reminders.task_reminders_heading') }}
            </x-global::elements.section-header>

            <x-global::forms.field for="reminderTaskPreset" :label="__('reminders.settings_task_preset')" :help="__('reminders.settings_task_preset_description')">
                <x-global::forms.select name="taskPreset" id="reminderTaskPreset" class="lt-summary-preset" aria-describedby="reminderTaskPreset-help">
                    @foreach ($presets as $preset)
                        <option value="{{ $preset }}" @selected($settings['taskPreset'] === $preset)>{{ __('reminders.preset_'.$preset) }}</option>
                    @endforeach
                </x-global::forms.select>
            </x-global::forms.field>
            <p class="lt-summary-status" id="reminderStatusReminders" role="status"></p>
        </section>
    </form>
</div>
@endfragment

{{-- After a save: the section's status line, the others cleared, and the weekly note, out of band. --}}
@fragment('saved')
@foreach (['morning' => 'reminderStatusMorning', 'weekly' => 'reminderStatusWeekly', 'quickPlan' => 'reminderStatusQuickPlan', 'reminders' => 'reminderStatusReminders'] as $statusSection => $statusId)
    <p id="{{ $statusId }}" hx-swap-oob="innerHTML">@if ($statusSection === ($section ?? null))@isset($errorMessage)<span class="lt-summary-status-error">{{ $errorMessage }}</span>@else{{ $savedMessage ?? '' }}@endisset @endif</p>
@endforeach
<p id="reminderWeeklyWithMorning" hx-swap-oob="innerHTML">@include('notifications::partials.summarySettingsWithMorning')</p>
@endfragment
