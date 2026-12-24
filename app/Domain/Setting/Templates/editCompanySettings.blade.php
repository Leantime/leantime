@extends($layout)
@section('content')

<x-global::layout.page-header icon="fa fa-cogs" :eyebrow="__('label.administration')">
    {!! __('headlines.company_settings') !!}
</x-global::layout.page-header>

<div class="maincontent">
    {!! $tpl->displayNotification() !!}
    <x-global::layout.content-box>
        <div class="row">
            <div class="col-md-12">

                <x-global::navigation.section-tabs class="companyTabs" :label="__('headlines.company_settings')" remember="hash">
                    <x-slot:tabs>
                        <x-global::navigation.section-tabs.tab for="details" icon="fa-building">{!! __('tabs.details') !!}</x-global::navigation.section-tabs.tab>
                        <x-global::navigation.section-tabs.tab for="apiKeys" icon="fa-solid fa-key">{!! __('tabs.apiKeys') !!}</x-global::navigation.section-tabs.tab>
                        @if ($pluginSettings !== null)
                            <x-global::navigation.section-tabs.tab for="plugins" icon="fa-puzzle-piece">{{ __('headlines.plugins') }}</x-global::navigation.section-tabs.tab>
                        @endif
                        @dispatchEvent('tabs')
                    </x-slot:tabs>


                    <div id="details">


                        <div class="row">
                            <div class="col-md-8">
                                <form class="" method="post" id="" action="{{ BASE_URL }}/setting/editCompanySettings#details" >
                                    <p>{!! __('text.these_are_system_wide_settings') !!}</p>
                                    <br />
                                    <input type="hidden" value="1" name="saveSettings" />

                                    <x-global::elements.section-header icon="fa fa-building">{!! __('subtitles.companydetails') !!}</x-global::elements.section-header>
                                    <x-global::forms.field layout="inline" for="language" :label="__('label.language')">
                                        <x-global::forms.select name="language" id="language">
                                            @foreach ($languageList as $languagKey => $languageValue)
                                                <option
                                                    value="{{ $languagKey }}"
                                                    @if ($companySettings['language'] == $languagKey) selected='selected' @endif>{{ $languageValue }}</option>
                                            @endforeach
                                        </x-global::forms.select>
                                    </x-global::forms.field>

                                    <x-global::forms.field layout="inline" for="companyName" :label="__('label.company_name')" :help="__('text.company_name_helper')">
                                        {{-- The name is stored escaped (htmlspecialchars + addslashes): undo that here, or every save escapes it once more. --}}
                                        <x-global::forms.text-input name="name" id="companyName" value="{{ stripslashes(html_entity_decode((string) $companySettings['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8')) }}" aria-describedby="companyName-help" />
                                    </x-global::forms.field>

                                    @dispatchEvent('beforeTelemetrySettings')

                                    @if ($companySettings['telemetryAllowedByConfig'])
                                        <x-global::forms.field layout="inline" id="telemetryContainer" for="telemetryActive" :label="__('label.send_telemetry')">
                                            <input type="hidden" name="telemetryToggleShown" value="1" />
                                            <x-global::forms.checkbox variant="toggle" name="telemetryActive" id="telemetryActive" :checked="(bool) $companySettings['telemetryActive']" aria-describedby="telemetryActive-help" />
                                            <x-slot:help>{!! __('label.telemetry_background') !!}</x-slot:help>
                                        </x-global::forms.field>
                                    @endif
                                    <br />
                                    <x-global::elements.section-header icon="fa fa-cog">{!! __('subtitles.defaults') !!}</x-global::elements.section-header>
                                    <x-global::forms.field layout="inline" for="messageFrequency" :label="__('label.messages_frequency')" :help="__('label.messages_frequency_company_description')">
                                        <x-global::forms.select name="messageFrequency" class="input" id="messageFrequency" aria-describedby="messageFrequency-help">
                                            <option value="">--{!! __('label.choose_option') !!}--</option>
                                            <option value="300" @if ($companySettings['messageFrequency'] == '300') selected @endif>{!! __('label.5min') !!}</option>
                                            <option value="900" @if ($companySettings['messageFrequency'] == '900') selected @endif>{!! __('label.15min') !!}</option>
                                            <option value="1800" @if ($companySettings['messageFrequency'] == '1800') selected @endif>{!! __('label.30min') !!}</option>
                                            <option value="3600" @if ($companySettings['messageFrequency'] == '3600') selected @endif>{!! __('label.1h') !!}</option>
                                            <option value="10800" @if ($companySettings['messageFrequency'] == '10800') selected @endif>{!! __('label.3h') !!}</option>
                                            <option value="36000" @if ($companySettings['messageFrequency'] == '36000') selected @endif>{!! __('label.6h') !!}</option>
                                            <option value="43200" @if ($companySettings['messageFrequency'] == '43200') selected @endif>{!! __('label.12h') !!}</option>
                                            <option value="86400" @if ($companySettings['messageFrequency'] == '86400') selected @endif>{!! __('label.24h') !!}</option>
                                            <option value="172800" @if ($companySettings['messageFrequency'] == '172800') selected @endif>{!! __('label.48h') !!}</option>
                                            <option value="604800" @if ($companySettings['messageFrequency'] == '604800') selected @endif>{!! __('label.1w') !!}</option>
                                        </x-global::forms.select>
                                    </x-global::forms.field>
                                    @if ($companySettings['helpGuideAllowedByConfig'])
                                        <x-global::forms.field layout="inline" for="helpGuide" :label="__('label.help_guide')" :help="__('text.help_guide_helper')">
                                            <input type="hidden" name="helpGuide" value="0" />
                                            <x-global::forms.checkbox variant="toggle" name="helpGuide" id="helpGuide" value="1" :checked="(bool) $companySettings['helpGuide']" aria-describedby="helpGuide-help" />
                                        </x-global::forms.field>
                                    @endif
                                    {{-- Only shown when the client list could be loaded: an empty list would save "None". --}}
                                    @if ($clients !== null)
                                        <x-global::forms.field layout="inline" for="defaultClientId" :label="__('label.default_client')" :help="__('text.default_client_helper')">
                                            <x-global::forms.select name="defaultClientId" id="defaultClientId" aria-describedby="defaultClientId-help">
                                                <option value="0">{{ __('label.none') }}</option>
                                                @foreach ($clients as $client)
                                                    <option value="{{ (int) $client['id'] }}" @selected((int) $companySettings['defaultClientId'] === (int) $client['id'])>{{ $client['name'] }}</option>
                                                @endforeach
                                            </x-global::forms.select>
                                        </x-global::forms.field>
                                    @endif
                                    <br />
                                    <x-global::elements.section-header icon="fa fa-lock">{{ __('subtitles.security') }}</x-global::elements.section-header>
                                    <x-global::forms.field layout="inline" for="idleTimeoutMinutes" :label="__('label.idle_timeout')" :help="__('text.idle_timeout_helper')">
                                        <x-global::forms.select name="idleTimeoutMinutes" id="idleTimeoutMinutes" aria-describedby="idleTimeoutMinutes-help">
                                            <option value="0">{{ __('label.idle_timeout_off') }}</option>
                                            @foreach ($idleTimeoutOptions as $minutes)
                                                <option value="{{ $minutes }}" @selected($companySettings['idleTimeoutMinutes'] === $minutes)>{{ $minutes < 60 ? sprintf(__('label.idle_timeout_minutes'), $minutes) : ($minutes === 60 ? __('label.1h') : sprintf(__('label.idle_timeout_hours'), $minutes / 60)) }}</option>
                                            @endforeach
                                        </x-global::forms.select>
                                    </x-global::forms.field>
                                    <br />
                                    <x-global::elements.section-header icon="fa fa-bell">{!! __('label.default_notification_types') !!}</x-global::elements.section-header>
                                    <p>{!! __('label.default_notification_types_description') !!}</p>
                                    <div class="row">
                                        <div class="col-md-8">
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
                                                <div class="form-group">
                                                    <x-global::forms.checkbox variant="toggle" name="defaultNotificationEventTypes[]" :value="$categoryKey"
                                                        :checked="in_array($categoryKey, $defaultNotificationTypes)"
                                                        :description="__($config['description'] ?? '')">{{ __($categoryLabels[$categoryKey] ?? $categoryKey) }}</x-global::forms.checkbox>
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>

                                    <br />
                                    <x-global::elements.section-header icon="fa fa-sliders">{!! __('label.default_notification_relevance') !!}</x-global::elements.section-header>
                                    <p>{!! __('label.default_notification_relevance_description') !!}</p>
                                    <div class="row">
                                        <div class="col-md-8">
                                            <div class="form-group">
                                                <x-global::forms.select name="defaultNotificationRelevance" class="form-control">
                                                    @foreach ($relevanceLevels as $level => $labelKey)
                                                        <option value="{{ $level }}" @if ($defaultRelevance === $level) selected @endif>
                                                            {!! __($labelKey) !!}
                                                        </option>
                                                    @endforeach
                                                </x-global::forms.select>
                                            </div>
                                        </div>
                                    </div>
                                    <br />
                                    <x-global::elements.section-header icon="fa fa-mobile">{!! __('label.push_relay') !!}</x-global::elements.section-header>
                                    <div class="row">
                                        <div class="col-md-8">
                                            {{-- The relay is only for servers that can't send to phones themselves (self-hosted). --}}
                                            @if (! $pushDirectConfigured)
                                                <p>{!! __('label.push_relay_description') !!}</p>
                                                @if (! $pushRelayAvailable)
                                                    <p>
                                                        <i class="fa fa-lock"></i> {{ __('label.push_relay_needs_plugin') }}
                                                        <a href="{{ BASE_URL }}/plugins/marketplace">{{ __('label.push_relay_find_plugin') }}</a>
                                                    </p>
                                                @endif
                                                <div class="form-group">
                                                    <x-global::forms.checkbox variant="toggle" name="pushRelayEnabled" value="1"
                                                        :checked="(bool) $pushRelayEnabled"
                                                        :disabled="! $pushRelayAvailable"
                                                        :description="__('label.push_relay_enable_description')">{{ __('label.push_relay_enable') }}</x-global::forms.checkbox>
                                                </div>
                                            @endif
                                            {{-- What phone notifications show: every push, direct or through the relay. Grayed
                                                 out only where nothing can send to phones (self-hosted without AdvancedAuth). --}}
                                            <x-global::forms.field for="pushRelayContent" :label="__('label.push_relay_content')" :help="__('label.push_relay_content_description')">
                                                <x-global::forms.select name="pushRelayContent" id="pushRelayContent" class="form-control" :disabled="! $pushDirectConfigured && ! $pushRelayAvailable" aria-describedby="pushRelayContent-help">
                                                    <option value="full" @if ($pushRelayContent === 'full') selected @endif>{!! __('label.push_relay_content_full') !!}</option>
                                                    <option value="names" @if ($pushRelayContent === 'names') selected @endif>{!! __('label.push_relay_content_names') !!}</option>
                                                    <option value="minimal" @if ($pushRelayContent === 'minimal') selected @endif>{!! __('label.push_relay_content_minimal') !!}</option>
                                                </x-global::forms.select>
                                            </x-global::forms.field>
                                        </div>
                                    </div>
                                    <br />
                                    <x-global::elements.section-header icon="fa fa-pen">{!! __('label.text_editor') !!}</x-global::elements.section-header>
                                    <div class="row">
                                        <div class="col-md-8">
                                            <div class="form-group">
                                                <input type="hidden" name="emojiSuggestions" value="0" />
                                                <x-global::forms.checkbox variant="toggle" name="emojiSuggestions" value="1"
                                                    :checked="(bool) $companySettings['emojiSuggestions']"
                                                    :description="__('label.emoji_suggestions_description')">{{ __('label.emoji_suggestions') }}</x-global::forms.checkbox>
                                            </div>
                                        </div>
                                    </div>
                                    <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" id="saveBtn" />
                                </form>

                                <br />
                                {{-- Morning summaries for the workspace; saves on its own. --}}
                                <x-global::hx endpoint="notifications/workspaceReminders/get" trigger="load" wrapperId="workspaceRemindersMount" />
                            </div>
                            <div class="col-md-4">

                                <form class="" method="post" id="" action="{{ BASE_URL }}/setting/editCompanySettings" >
                                    <input type="hidden" value="1" name="saveLogo" />
                                    <x-global::elements.section-header as="h5">{!! __('headlines.logo') !!}</x-global::elements.section-header>
                                    <br />

                                    <div class="row">

                                        <div class="col-md-12">
                                            @if ($companySettings['logo'] != '')
                                            <img src='{{ $companySettings['logo'] }}'  class='logoImg' alt='{{ __('label.logo') }}' id="previousImage" width="260"/>
                                            @else
                                                {!! __('text.no_logo') !!}
                                            @endif
                                            <div id="logoImg" style="height:auto;">
                                            </div>
                                            <br />
                                            <div class="par">

                                                <x-global::forms.label>{!! __('label.upload_new_logo') !!}</x-global::forms.label>

                                                <div class='fileupload fileupload-new' data-provides='fileupload'>
                                                    <input type="hidden"/>
                                                    <div class="input-append">
                                                        <div class="uneditable-input span3">
                                                            <i class="fa-file fileupload-exists"></i>
                                                            <span class="fileupload-preview"></span>
                                                        </div>
                                                        <span class="btn btn-default btn-file">
                                                            <span class="fileupload-new">{!! __('buttons.select_file') !!}</span>
                                                            <span class='fileupload-exists'>{!! __('buttons.change') !!}</span>
                                                            <input type='file' name='file' onchange="leantime.settingController.readURL(this)" />
                                                        </span>

                                                        <a href='#' class='btn btn-default fileupload-exists' data-dismiss='fileupload' onclick="leantime.usersController.clearCroppie()">{!! __('buttons.remove') !!}</a>
                                                    </div>
                                                    <p class='stdformbutton'>
                                                        <span id="save-logo" class="btn btn-primary fileupload-exists ld-ext-right">
                                                            <span onclick="leantime.settingController.saveCroppie()">{!! __('buttons.save') !!}</span>
                                                            <span class="ld ld-ring ld-spin"> </span>
                                                        </span>

                                                        <input id="picSubmit" type="submit" name="savePic" class="hidden" value="{{ __('buttons.upload') }}" />
                                                    </p>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </form>
                                <hr />
                                {!! __('text.logo_reset') !!}<br /><br />
                                <x-global::forms.button tag="a" link="{{ BASE_URL }}/setting/editCompanySettings?resetLogo=1" contentRole="default">{!! __('buttons.reset_logo') !!}</x-global::forms.button>
                            </div>
                        </div>
                </div>

                    <div id="apiKeys">
                        <x-global::forms.button tag="a" link="#/api/newApiKey" contentRole="primary">{{ __('buttons.generate_api_key') }}</x-global::forms.button>
                        <br /> <br />
                        <ul class="sortableTicketList">


                        @foreach ($apiKeys as $apiKey)
                            <li>
                                <x-global::elements.card compact class="apiKeyCard" style="margin-bottom:10px;">
                                      <x-global::actions.dropdown>
                                          <li><a href="#/api/apiKey/{{ $apiKey['id'] }}"><i class="fa fa-edit"></i> {{ __('links.edit_api_key') }}</a></li>
                                          <li><a href="{{ BASE_URL }}/api/delAPIKey/{{ $apiKey['id'] }}" class="delete"><i class="fa fa-trash"></i> {{ __('links.delete_api_key') }}</a></li>

                                      </x-global::actions.dropdown>
                                    <a href="#/api/apiKey/{{ $apiKey['id'] }}"><strong>{{ $apiKey['firstname'] }}</strong></a><br />
                                    lt_{{ $apiKey['username'] }}***
                                    | {!! __('labels.created_on') !!}: {{ format($apiKey['createdOn'])->date() }} | {!! __('labels.last_used') !!}: {{ format($apiKey['lastlogin'])->date() }}

                                </x-global::elements.card>
                            </li>
                        @endforeach
                        </ul>

                    </div>

                    @if ($pluginSettings !== null)
                        <div id="plugins">
                            <div class="row">
                                <div class="col-md-8">
                                    <form method="post" action="{{ BASE_URL }}/plugins/myapps">
                                        @csrf
                                        <input type="hidden" name="pluginSettingsShown" value="1" />
                                        <x-global::elements.section-header icon="fa fa-puzzle-piece">{{ __('headlines.plugins') }}</x-global::elements.section-header>
                                        @if ($pluginSettings['autoUpdate'] !== null)
                                            <div class="form-group tw-mt-m tw-mb-l">
                                                <x-global::forms.checkbox variant="toggle" name="autoUpdate" id="pluginAutoUpdate" :checked="$pluginSettings['autoUpdate']"
                                                    :description="__('text.plugin_auto_update_hint')">{{ __('label.plugin_auto_update') }}</x-global::forms.checkbox>
                                            </div>
                                        @endif
                                        <div class="form-group tw-mt-m tw-mb-l">
                                            <x-global::forms.checkbox variant="toggle" name="showStorePictures" id="pluginStorePictures" :checked="$pluginSettings['showStorePictures']"
                                                :description="__('text.plugin_store_pictures_hint')">{{ __('label.plugin_store_pictures') }}</x-global::forms.checkbox>
                                        </div>
                                        <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" />
                                    </form>
                                </div>
                            </div>
                        </div>
                    @endif

                    @dispatchEvent('tabsContent')
                </x-global::navigation.section-tabs>

            </div>
        </div>
    </x-global::layout.content-box>




</div>

@endsection
