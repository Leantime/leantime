{{-- Project settings → Project Details. One form with one Save, laid out like the to-do window: name and
    status on top, the text on the left, the details as rows on the right. --}}
@php
    // What plugins add to the details (the program or strategy the project belongs to), as they print it.
    ob_start();
@endphp
@dispatchEvent('afterProjectAvatar', $project)
@php
    $pluginDetails = trim((string) ob_get_clean());
    $clientName = collect($clients)->firstWhere('id', $project['clientId'])['name'] ?? null;
@endphp

<form action="" method="post" class="lt-settings-panel">
    <x-global::layout.title-area>
        <x-slot:eyebrow>{{ $clientName }}</x-slot:eyebrow>
        <x-global::forms.title-field name="name" id="name" :value="$project['name']" required :aria-label="__('label.name')" :placeholder="__('input.placeholders.enter_title_of_project')" />
        <x-slot:below>
            <x-global::forms.button-group name="projectState" :label="__('label.project_state')" aria-describedby="projectState-help">
                <x-global::forms.button-group.option value="0" :checked="! $isClosed">{!! __('label.open') !!}</x-global::forms.button-group.option>
                <x-global::forms.button-group.option value="-1" :checked="$isClosed">{!! __('label.closed') !!}</x-global::forms.button-group.option>
            </x-global::forms.button-group>
            <small id="projectState-help">{{ __('text.project_state_help') }}</small>
        </x-slot:below>
    </x-global::layout.title-area>

    <div class="lt-detail-body">
        <x-global::elements.card>
            <x-slot:title><i class="fa fa-align-left" aria-hidden="true"></i> {{ __('label.description') }}</x-slot:title>
            <div class="lt-editor-box">
                <textarea name="details" id="details" class="tiptapComplex" rows="5" cols="50" aria-label="{{ __('label.description') }}">{{ $project['details'] }}</textarea>
                <i class="fa fa-pencil" aria-hidden="true"></i>
            </div>
        </x-global::elements.card>

        <x-global::elements.card>
            <x-slot:title><i class="fa fa-image" aria-hidden="true"></i> {{ __('label.project_picture') }}</x-slot:title>
            <div class="lt-settings-picture">
                {{-- projectsController needs these ids and classes. Its listeners find the controls by data-lt-picture-*. --}}
                <img src="{{ BASE_URL }}/api/projects?projectAvatar={{ $project['id'] }}&v={{ format($project['modified'])->timestamp() }}" class="lt-avatar lt-avatar--lg profileImg" alt="{{ __('headlines.profile_picture') }}" id="previousImage" />
                <div id="projectAvatar"></div>
                <div class="fileupload fileupload-new" data-provides="fileupload">
                    <span class="btn btn-default btn-file">
                        <span class="fileupload-new">{!! __('buttons.select_file') !!}</span>
                        <span class="fileupload-exists">{!! __('buttons.change') !!}</span>
                        <input type="file" name="file" data-lt-picture-input accept=".jpg,.png,.gif,.webp" aria-label="{{ __('label.project_picture') }}" />
                    </span>
                    <x-global::forms.button tag="a" link="#" contentRole="default" class="fileupload-exists" data-dismiss="fileupload" data-lt-picture-remove="">{!! __('buttons.remove') !!}</x-global::forms.button>
                    <x-global::forms.button inputType="button" contentRole="primary" id="save-picture" class="fileupload-exists ld-ext-right" data-lt-picture-save="">
                        {!! __('buttons.save') !!}
                        <span class="ld ld-ring ld-spin" aria-hidden="true"></span>
                    </x-global::forms.button>
                </div>
                <small>{{ __('text.project_picture_help') }}</small>
            </div>
        </x-global::elements.card>

        <div class="lt-detail-side">
            <x-global::elements.card>
                <x-slot:title><i class="fa fa-leaf" aria-hidden="true"></i> {{ __('tabs.ticketDetails') }}</x-slot:title>
                <ul class="lt-list">
                    <x-global::settings.row icon="fa fa-calendar" :title="__('label.project_start')" for="projectStart">
                        <x-global::forms.date-picker name="start" id="projectStart" range="from" rangeGroup="project" :value="format($project['start'])->date()" />
                    </x-global::settings.row>
                    <x-global::settings.row icon="fa fa-calendar-check" :title="__('label.project_end')" for="projectEnd">
                        <x-global::forms.date-picker name="end" id="projectEnd" range="to" rangeGroup="project" :value="format($project['end'])->date()" />
                    </x-global::settings.row>
                    <x-global::settings.row icon="fa fa-clock" tone="accent" :title="__('label.hourly_budget')" for="hourBudget">
                        <x-global::forms.text-input name="hourBudget" id="hourBudget" value="{{ $project['hourBudget'] }}" />
                    </x-global::settings.row>
                    <x-global::settings.row icon="fa fa-coins" tone="success" :title="__('label.budget_cost')" for="dollarBudget">
                        <x-global::forms.text-input name="dollarBudget" id="dollarBudget" value="{{ $project['dollarBudget'] }}" />
                    </x-global::settings.row>
                    @if ($projectTypes && count($projectTypes) > 1)
                        <x-global::settings.row icon="fa fa-shapes" :title="__('label.project_type')" :help="__('text.project_type_help')" helpId="projectType-help">
                            <x-global::forms.select enhanced name="type" aria-label="{{ __('label.project_type') }}" aria-describedby="projectType-help">
                                @foreach ($projectTypes as $key => $type)
                                    <option value="{{ $key }}" @selected($project['type'] == $key)>{{ __($type) }}</option>
                                @endforeach
                            </x-global::forms.select>
                        </x-global::settings.row>
                    @endif
                    <x-global::settings.row icon="fa fa-building" tone="warning">
                        <x-slot:title>{!! __('label.client_product') !!}</x-slot:title>
                        <x-global::forms.select enhanced name="clientId" id="clientId" aria-label="{{ __('label.client_product') }}">
                            @foreach ($clients as $row)
                                <option value="{{ $row['id'] }}" @selected($project['clientId'] == $row['id'])>{{ $row['name'] }}</option>
                            @endforeach
                        </x-global::forms.select>
                    </x-global::settings.row>
                    @can('clients.create')
                        <li class="lt-settings-note"><a href="{{ BASE_URL }}/clients/newClient" target="_blank">{!! __('label.client_not_listed') !!}</a></li>
                    @endcan
                    <x-global::settings.row icon="fa fa-lock-open" tone="info" :title="__('settings.who_has_access')">
                        <x-global::forms.select enhanced name="globalProjectUserAccess" aria-label="{{ __('settings.who_has_access') }}" aria-describedby="projectAccess-help">
                            <option value="restricted" @selected($project['psettings'] == 'restricted')>{{ __('settings.only_the_team') }}</option>
                            <option value="clients" @selected($project['psettings'] == 'clients')>{!! __('labels.everyone_in_client') !!}</option>
                            <option value="all" @selected($project['psettings'] == 'all')>{!! __('labels.everyone_in_org') !!}</option>
                        </x-global::forms.select>
                    </x-global::settings.row>
                    <li class="lt-settings-note" id="projectAccess-help">{{ __('text.project_access_help') }}</li>
                </ul>
            </x-global::elements.card>

            @if ($pluginDetails !== '')
                <div class="lt-settings-plugin">{!! $pluginDetails !!}</div>
            @endif
        </div>
    </div>

    <div class="lt-card-ft">
        <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" name="save" id="save" />
    </div>
</form>
