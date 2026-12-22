@extends($layout)

@section('content')

<x-global::layout.page-header icon="fa fa-user" :eyebrow="__('label.overview')">
    {!! __('headlines.accountSettings') !!}
</x-global::layout.page-header>

<div class="maincontent">

    {!! $tpl->displayNotification() !!}

    <div class="row">
        <div class="col-md-12">
            <x-global::layout.content-box>
                <x-global::navigation.section-tabs class="accountTabs" :label="__('headlines.accountSettings')" remember="hash">
                    <x-slot:tabs>
                        <x-global::navigation.section-tabs.tab for="myProfile">{!! __('tabs.myProfile') !!}</x-global::navigation.section-tabs.tab>
                        <x-global::navigation.section-tabs.tab for="security">{!! __('tabs.security') !!}</x-global::navigation.section-tabs.tab>
                        <x-global::navigation.section-tabs.tab for="settings">{!! __('tabs.settings') !!}</x-global::navigation.section-tabs.tab>
                        <x-global::navigation.section-tabs.tab for="notifications">{!! __('tabs.notifications') !!}</x-global::navigation.section-tabs.tab>
                        <x-global::navigation.section-tabs.tab for="webhooks">{!! __('tabs.webhooks') !!}</x-global::navigation.section-tabs.tab>
                        <x-global::navigation.section-tabs.tab for="theme">{!! __('tabs.theme') !!}</x-global::navigation.section-tabs.tab>
                        <x-global::navigation.section-tabs.tab for="background">{!! __('tabs.background') !!}</x-global::navigation.section-tabs.tab>
                        @dispatchEvent('tabs')
                        <x-global::navigation.section-tabs.tab for="personalTokens" icon="fa-solid fa-key">{{ __('tabs.personal_access_tokens') }}</x-global::navigation.section-tabs.tab>
                    </x-slot:tabs>

                    <div id="myProfile">
                        <div class="row">
                            <div class="col-md-8">
                                <form action="" method="post">
                                    <x-global::elements.section-header><?php echo $tpl->__('label.profile_information'); ?></x-global::elements.section-header>
                                    <input type="hidden" name="{{ session("formTokenName") }}" value="{{ session("formTokenValue") }}" />
                                    <div class="row-fluid">
                                        <x-global::forms.field for="firstname" :label="__('label.firstname')">
                                            <input type="text" class="input" name="firstname" id="firstname" {{ session("userdata.isExternalAuth") ? "disabled='disabled'" : '' }}
                                            value="{{ $values['firstname'] }}"/>
                                        </x-global::forms.field>

                                        <x-global::forms.field for="lastname" :label="__('label.lastname')">
                                            <input type="text" name="lastname" class="input" id="lastname" {{ session("userdata.isExternalAuth") ? "disabled='disabled'" : '' }}
                                            value="{{ $values['lastname']  }}"/>
                                        </x-global::forms.field>

                                        <x-global::forms.field for="user" :label="__('label.email')">
                                            <input type="text" name="user" class="input" id="user" {{ session("userdata.isExternalAuth") ? "disabled='disabled'" : '' }}
                                            value="{{ $values['user']  }}"/>
                                        </x-global::forms.field>

                                        <x-global::forms.field for="phone" :label="__('label.phone')">
                                            <input type="text" name="phone" class="input" id="phone" {{ session("userdata.isExternalAuth") ? "disabled='disabled'" : '' }}
                                            value="{{ $values['phone']  }}"/>
                                        </x-global::forms.field>
                                        <p class='stdformbutton'>
                                            <input type="hidden" name="profileInfo" value="1" />

                                            <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" name="save" id="save" />
                                        </p>
                                        <br />
                                        <x-global::elements.section-header>{{ __('label.employee_information') }}</x-global::elements.section-header>
                                        <em>{{ __('text.only_admins_can_change_user_info') }}</em><br /><br />
                                        <x-global::forms.field for="jobTitle" :label="__('label.jobTitle')">
                                            <input type="text" name="jobTitle" readonly class="input" id="jobTitle"
                                            value="{{ $values['jobTitle']  }}"/>
                                        </x-global::forms.field>

                                        <x-global::forms.field for="jobLevel" :label="__('label.jobLevel')">
                                            <input type="text" name="jobLevel" readonly class="input" id="jobLevel"
                                                   value="{{ $values['jobLevel']  }}"/>
                                        </x-global::forms.field>

                                        <x-global::forms.field for="department" :label="__('label.department')">
                                            <input type="text" name="department" readonly class="input" id="department"
                                                   value="{{ $values['department']  }}"/>
                                        </x-global::forms.field>

                                    </div>


                                </form>
                            </div>
                            <div class="col-md-4">
                                <div class="center">
                                    <img src='{{ BASE_URL }}/api/users?profileImage={{ $user['id'] }}&v={{ format($user['modified'])->timestamp() }}'  class='profileImg tw-rounded-full' alt='{{ __('headlines.profile_picture') }}' id="previousImage"/>
                                    <div id="profileImg">
                                    </div>

                                    <div class="par">

                                        <x-global::forms.label>{{ __('label.upload') }}</x-global::forms.label>

                                        <div class='fileupload fileupload-new' data-provides='fileupload'>
                                            <input type="hidden"/>
                                            <div class="input-append">
                                                <div class="uneditable-input span3">
                                                    <i class="fa-file fileupload-exists"></i>
                                                    <span class="fileupload-preview"></span>
                                                </div>
                                                <span class="btn btn-file">
                                        <span class="fileupload-new">{{ __('buttons.select_file') }}</span>
                                        <span class='fileupload-exists'>{{ __('buttons.change') }}</span>
                                        <input type='file' name='file' onchange="leantime.usersController.readURL(this)" accept=".jpg,.png,.gif,.webp"/>
                                    </span>

                                                <a href='#' class='btn fileupload-exists' data-dismiss='fileupload' onclick="leantime.usersController.clearCroppie()">{{ __('buttons.remove') }}</a>
                                            </div>
                                            <p class='stdformbutton'>
                                    <span id="save-picture" class="btn btn-primary fileupload-exists ld-ext-right">
                                        <span onclick="leantime.usersController.saveCroppie()">{{ __('buttons.save') }}</span>
                                        <span class="ld ld-ring ld-spin"></span>
                                    </span>
                                                <input type="hidden" name="profileImage" value="1" />
                                                <input id="picSubmit" type="submit" name="savePic" class="hidden"
                                                       value="{{ __('buttons.upload') }}"/>
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                    </div>

                    <div id="security">
                        <x-global::elements.section-header>{!! __('headlines.change_password') !!}</x-global::elements.section-header>
                        @if (session("userdata.isExternalAuth") )
                            <strong> {{  __("text.account_managed_external_auth") }}</strong><br /><br />
                        @endif
                        <form method="post">
                            <input type="hidden" name="{{ session("formTokenName") }}" value="{{ session("formTokenValue") }}" />
                            <div class="row-fluid">
                                <x-global::forms.field for="currentPassword" :label="__('label.old_password')">
                                    <input type='password' value="" name="currentPassword" class="input" {{ session("userdata.isExternalAuth") ? "disabled='disabled'" : '' }}
                                           id="currentPassword"/>
                                </x-global::forms.field>

                                <x-global::forms.field for="newPassword" :label="__('label.new_password')">
                                    <input type='password' value="" name="newPassword" class="input" {{ session("userdata.isExternalAuth") ? "disabled='disabled'" : '' }}
                                           id="newPassword"/>
                                    <span id="pwStrength"></span>
                                </x-global::forms.field>

                                <x-global::forms.field for="confirmPassword" :label="__('label.password_repeat')" :help="session('userdata.isExternalAuth') ? null : __('label.passwordRequirements')">
                                    <input type="password" value="" name="confirmPassword" class="input" {{ session("userdata.isExternalAuth") ? "disabled='disabled'" : '' }}
                                           id="confirmPassword" aria-describedby="confirmPassword-help"/>
                                </x-global::forms.field>
                            </div>
                            @if (!session("userdata.isExternalAuth") )
                                <input type="hidden" name="savepw" value="1" />
                                <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" name="save" id="savePw" />
                            @endif
                        </form>
                        <br /><br />
                        <x-global::elements.section-header icon="fa-solid fa-shield-halved">{{ __('headlines.twoFA') }}</x-global::elements.section-header>
                        @if ($values['twoFAEnabled'] )
                            <p>{!!   __('text.twoFA_enabled') !!}</p>
                        @else
                            <p>{!! __('text.twoFA_disabled')  !!}</p>
                        @endif
                        <p><a href="{{ BASE_URL }}/twoFA/edit">{!! __('text.twoFA_manage') !!}</a></p>
                    </div>

                    <div id="settings">
                        <form action="" method="post">
                            <input type="hidden" name="{{ session("formTokenName") }}" value="{{ session("formTokenValue") }}" />
                            <div class="row-fluid">
                                <x-global::forms.field for="language" :label="__('label.language')">
                                    <x-global::forms.select enhanced name="language" id="language">
                                        @foreach ($languageList as $languagKey => $languageValue )
                                            <option value="{{ $languagKey }}"
                                                    @if ($userLang == $languagKey )
                                                        selected='selected'
                                                     @endif >{{ $languageValue }}</option>
                                         @endforeach
                                    </x-global::forms.select>
                                </x-global::forms.field>
                                <x-global::forms.field for="date_format" :label="__('label.date_format')">
                                    <x-global::forms.select name="date_format" id="date_format">
                                       @php
                                        $dateFormats = $dateTimeValues['dates'];
                                        $dateTimeNow = dtHelper()->userNow();
                                       @endphp
                                        @foreach ($dateFormats as $format)
                                            <option value="{{ $format }}"
                                                    @if ($dateFormat == $format)
                                                        selected='selected'
                                                    @endif >{{ date_format($dateTimeNow, $format) }}</option>
                                        @endforeach
                                    </x-global::forms.select>
                                </x-global::forms.field>
                                <x-global::forms.field for="time_format" :label="__('label.time_format')">
                                    <x-global::forms.select name="time_format" id="time_format">
                                        @php
                                            $timeFormats = $dateTimeValues['times'];
                                            $dateTimeNow = dtHelper()->userNow();
                                        @endphp
                                        @foreach ($timeFormats as $format)
                                            <option value="{{ $format }}"
                                                    @if ($timeFormat == $format)
                                                        selected='selected'
                                                    @endif>{{ date_format($dateTimeNow, $format) }}</option>
                                        @endforeach
                                    </x-global::forms.select>
                                </x-global::forms.field>
                                <x-global::forms.field for="timezone" :label="__('label.timezone')">
                                    <x-global::forms.select name="timezone" id="timezone">
                                        @foreach ($timezoneOptions as $tz)
                                            <option value="{{ $tz }}"
                                                    @if ($timezone === $tz )
                                                        selected='selected'
                                                    @endif
                                                    >{{ $tz }}</option>
                                        @endforeach
                                    </x-global::forms.select>
                                </x-global::forms.field>
                                <x-global::forms.field for="workStart" :label="__('label.work_day_start')">
                                    <x-global::forms.select name="workStart" id="workStart" width="sm">
                                        @foreach (range(0, 23) as $hour)
                                            <option value="{{ $hour }}" @selected($workStart === $hour)>{{ format($hour.':00', null, \Leantime\Core\Support\FromFormat::User24hTime)->time() }}</option>
                                        @endforeach
                                    </x-global::forms.select>
                                </x-global::forms.field>
                                <x-global::forms.field for="workEnd" :label="__('label.work_day_end')" :help="__('text.work_hours_help')">
                                    <x-global::forms.select name="workEnd" id="workEnd" width="sm" aria-describedby="workEnd-help">
                                        @foreach (range(0, 23) as $hour)
                                            <option value="{{ $hour }}" @selected($workEnd === $hour)>{{ format($hour.':00', null, \Leantime\Core\Support\FromFormat::User24hTime)->time() }}</option>
                                        @endforeach
                                    </x-global::forms.select>
                                </x-global::forms.field>
                            </div>
                            <input type="hidden" name="saveSettings" value="1" />
                            <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" name="save" id="saveSettings" />
                        </form>
                    </div>

                    <div id="theme">
                        <form action="" method="post">
                            <input type="hidden" name="{{ session("formTokenName") }}" value="{{ session("formTokenValue") }}" />
                            <div class="row-fluid">
                                <div class="form-group">
                                    <x-global::forms.label for="themeSelect">{{ __('label.optimal_stimulation') }}</x-global::forms.label>
                                    <span class='field tw-flex tw-w-80'>

                                         <?php
                                         foreach ($availableThemes as $key => $theme) { ?>
                                             <x-global::selectable selected="{{ ($userTheme == $key ? 'true' : 'false') }}" :id="''" :name="'theme'" :value="$key" :label="''" class="tw-w-1/2" onclick="leantime.snippets.toggleBg('{{ $key }}')">
                                                <img src="{{ BASE_URL }}/dist/images/background-{{$key}}.png" style="margin:0; border-radius:10px;" />
                                                     <br /><?= $tpl->__($theme['name']) ?>
                                             </x-global::selectable>

                                        <?php } ?>
                                    </span>
                                </div>

                                <div class="row">
                                    <div class="col-md-12">

                                        <hr />
                                        <x-global::forms.label for="colormode" >{{ __('label.colormode') }}</x-global::forms.label>

                                        <x-global::selectable :selected="($userColorMode == 'light') ? 'true' : ''" :id="'light'" :name="'colormode'" :value="'light'" :label="'Light'" onclick="leantime.snippets.toggleTheme('light')">
                                            <label for="colormode-light" class="tw-w-[100px]">
                                                <i class="fa-solid fa-sun tw-font-xxl"></i>
                                            </label>
                                        </x-global::selectable>

                                        <x-global::selectable :selected="($userColorMode == 'dark') ? 'true' : ''" :id="'dark'" :name="'colormode'" :value="'dark'" :label="'Dark'" onclick="leantime.snippets.toggleTheme('dark')">
                                            <label for="colormode-light" class="tw-w-[100px]">
                                                <i class="fa-solid fa-moon tw-font-xxl"></i>
                                            </label>
                                        </x-global::selectable>

                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-12">
                                        <hr />
                                        <x-global::forms.label>{{ __('label.font') }}</x-global::forms.label>
                                        @foreach($availableFonts as $key => $font)

                                            <x-global::selectable  :selected="($themeFont == $font) ? 'true' : ''" :id="$key" :name="'themeFont'" :value="$font" :label="$font" onclick="leantime.snippets.toggleFont('{{ $font }}')">
                                                <x-global::forms.label for="selectable-{{ $key }}" class="font tw-w-[200px]"
                                                       style="font-family:'{{ $font }}'; font-size:16px;">
                                                    {{ __('text.font_preview_sentence') }}
                                                </x-global::forms.label>
                                            </x-global::selectable>

                                        @endforeach

                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-12">
                                        <hr />
                                        <x-global::forms.label>{{ __('label.color_scheme') }}</x-global::forms.label>
                                        @foreach($availableColorSchemes as $key => $scheme )
                                            <x-global::selectable class="circle" :selected="($userColorScheme == $key) ? 'true' : ''" :id="$key" :name="'colorscheme'" :value="$key" :label="__($scheme['name'])"  onclick="leantime.snippets.toggleColors('{{ $scheme['primaryColor'] }}','{{ $scheme['secondaryColor'] }}');">
                                                <label for="color-{{ $key }}" class="colorCircle"
                                                       style="background:linear-gradient(135deg, {{ $scheme["primaryColor"] }} 20%, {{ $scheme["secondaryColor"] }} 100%);">
                                                </label>
                                            </x-global::selectable>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                            <br /><br />
                            <input type="hidden" name="saveTheme" value="1" />
                            <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" name="save" id="saveTheme" />
                        </form>

                        @dispatchEvent('themecontent')
                    </div>

                    <div id="background">
                        {{-- Loads when the tab is shown, so Unsplash is only queried by users who open it. --}}
                        <x-global::hx endpoint="users/background" trigger="intersect once" wrapperId="backgroundSettings" />
                    </div>

                    <div id="notifications">
                        <form action="" method="post">
                            <input type="hidden" name="{{ session("formTokenName") }}" value="{{ session("formTokenValue") }}" />
                            <div class="row-fluid">
                                <div class="form-group">
                                    <x-global::forms.checkbox variant="toggle" name="notifications" value="on" id="notifications" :checked="$values['notifications'] == '1'">{{ __('label.receive_notifications') }}</x-global::forms.checkbox>
                                </div>
                                <div class="form-group">
                                    {{-- The hidden 0 makes "off" an explicit value: the service leaves the switch alone when the key is missing. --}}
                                    <input type="hidden" name="pushNotifications" value="0" />
                                    <x-global::forms.checkbox variant="toggle" name="pushNotifications" value="1" id="pushNotifications" :checked="! empty($pushEnabled)" :description="__('label.receive_push_notifications_description')">{{ __('label.receive_push_notifications') }}</x-global::forms.checkbox>
                                </div>
                                <x-global::forms.field for="messagesfrequency" :label="__('label.messages_frequency')">
                                    <x-global::forms.select enhanced name="messagesfrequency" class="input" id="messagesfrequency">
                                        <option value="">--{{ __('label.choose_option') }}--</option>
                                         <option value="60"
                                                 @if ($values['messagesfrequency'] == "60" )
                                             selected="selected"
                                         @endif>{{ __('label.1min') }}</option>
                                        <option value="300" @if ($values['messagesfrequency'] == "300" )
                                            selected="selected"
                                                            @endif>{{ __('label.5min') }}</option>
                                        <option value="900" @if ($values['messagesfrequency'] == "900" )
                                            selected="selected"
                                                            @endif>{{ __('label.15min') }}</option>
                                        <option value="1800" @if ($values['messagesfrequency'] == "1800" )
                                            selected="selected"
                                                             @endif>{{ __('label.30min') }}</option>
                                        <option value="3600" @if ($values['messagesfrequency'] == "3600" )
                                            selected="selected"
                                                             @endif>{{ __('label.1h') }}</option>
                                        <option value="10800" @if ($values['messagesfrequency'] == "10800" )
                                            selected="selected"
                                                              @endif>{{ __('label.3h') }}</option>
                                        <option value="36000" @if ($values['messagesfrequency'] == "36000" )
                                            selected="selected"
                                                              @endif>{{ __('label.6h') }}</option>
                                        <option value="43200" @if ($values['messagesfrequency'] == "43200" )
                                            selected="selected"
                                                              @endif>{{ __('label.12h') }}</option>
                                        <option value="86400" @if ($values['messagesfrequency'] == "86400" )
                                            selected="selected"
                                                              @endif>{{ __('label.24h') }}</option>
                                        <option value="172800" @if ($values['messagesfrequency'] == "172800" )
                                            selected="selected"
                                                               @endif>{{ __('label.48h') }}</option>
                                        <option value="604800" @if ($values['messagesfrequency'] == "604800" )
                                            selected="selected"
                                                               @endif>{{ __('label.1w') }}</option>
                                    </x-global::forms.select>
                                </x-global::forms.field>
                            </div>

                            <hr />

                            <x-global::elements.section-header>{{ __('label.notification_event_types') }}</x-global::elements.section-header>
                            <p><small>{{ __('label.notification_event_types_description') }}</small></p>
                            <div class="tw-mb-4">
                                @php
                                    $categoryLabels = [
                                        'tasks' => 'label.notification_category_tasks',
                                        'comments' => 'label.notification_category_comments',
                                        'goals' => 'label.notification_category_goals',
                                        'ideas' => 'label.notification_category_ideas',
                                        'projects' => 'label.notification_category_projects',
                                        'boards' => 'label.notification_category_boards',
                                    ];
                                @endphp
                                @foreach ($notificationCategories as $categoryKey => $config)
                                    <div>
                                        <x-global::forms.checkbox variant="toggle" name="enabledEventTypes[]" :value="$categoryKey"
                                            :checked="in_array($categoryKey, $enabledEventTypes)"
                                            :description="__($config['description'] ?? '')">{{ __($categoryLabels[$categoryKey] ?? $categoryKey) }}</x-global::forms.checkbox>
                                    </div>
                                @endforeach
                            </div>

                            <hr />

                            <x-global::elements.section-header>{{ __('label.project_notifications') }}</x-global::elements.section-header>
                            <p><small>{{ __('label.project_notifications_description') }}</small></p>
                            <div class="tw-max-w-lg tw-max-h-[350px] tw-overflow-y-auto tw-mb-5">
                                @if (count($userProjects) > 0)
                                    @foreach ($userProjects as $project)
                                        @php
                                            $currentLevel = $projectNotificationLevels[$project['id']] ?? $companyDefaultRelevance;
                                        @endphp
                                        <div class="tw-flex tw-items-center tw-justify-between tw-py-1.5 tw-border-b tw-border-gray-100">
                                            <span class="tw-truncate tw-mr-3">
                                                {{ $project['name'] }}
                                                @if (!empty($project['clientName']))
                                                    <span class="tw-text-gray-400 tw-text-xs">({{ $project['clientName'] }})</span>
                                                @endif
                                            </span>
                                            <x-global::forms.select name="projectNotificationLevel[{{ $project['id'] }}]"
                                                    class="tw-text-sm tw-border tw-border-gray-300 tw-rounded tw-px-2 tw-py-1 tw-min-w-[140px]">
                                                @foreach ($relevanceLevels as $level => $labelKey)
                                                    <option value="{{ $level }}"
                                                            @if ($currentLevel === $level) selected @endif
                                                    >{{ __($labelKey) }}</option>
                                                @endforeach
                                            </x-global::forms.select>
                                        </div>
                                    @endforeach
                                @else
                                    <p class="tw-text-gray-400 tw-p-2">{{ __('label.no_projects') }}</p>
                                @endif
                            </div>

                            <input type="hidden" name="savenotifications" value="1" />
                            <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" name="save" />
                        </form>

                        <br />
                        {{-- Morning summary and to-do reminders; saves on its own. --}}
                        <x-global::hx endpoint="notifications/summarySettings/get" trigger="intersect once" wrapperId="reminderSettingsMount" />
                    </div>

                    <div id="webhooks">
                        <form action="" method="post">
                            <input type="hidden" name="{{ session("formTokenName") }}" value="{{ session("formTokenValue") }}" />
                            <p>{{ __('label.webhook_notifications_description') }}</p>
                            <br />
                            <div class="form-group">
                                <x-global::forms.checkbox variant="toggle" name="webhookEnabled" id="webhookEnabled" :checked="! empty($webhookEnabled)">{{ __('label.enable_webhook_notifications') }}</x-global::forms.checkbox>
                            </div>
                            <x-global::forms.field for="webhookUrl" :label="__('label.webhook_url')" :help="__('label.webhook_url_hint')">
                                <x-global::forms.text-input type="url" name="webhookUrl" id="webhookUrl" aria-describedby="webhookUrl-help" class="input"
                                                            placeholder="https://example.com/webhook"
                                                            value="{{ $webhookUrl ?? '' }}" />
                            </x-global::forms.field>

                            <input type="hidden" name="savewebhooks" value="1" />
                            <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" name="save" />
                        </form>
                    </div>

                    @dispatchEvent('tabsContent')

                    <div id="personalTokens">
                        <div id="personalTokensList">
                            <x-global::hx endpoint="auth/personalTokens" trigger="load" />
                        </div>
                        @if (\Leantime\Core\Auth\OAuth\OAuthServiceProvider::enabled())
                            <div id="connectedApps">
                                <x-global::hx endpoint="oauth/connectedApps" trigger="load" />
                            </div>
                        @endif
                    </div>
                </x-global::navigation.section-tabs>
            </x-global::layout.content-box>
        </div>
    </div>
</div>


<script type="text/javascript">

    jQuery(document).ready(function(){

        leantime.usersController.checkPWStrength('newPassword');

    });
</script>

@endsection
