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
        <x-global::forms.title-field name="name" id="name" :value="$project['name']" :aria-label="__('label.name')" :placeholder="__('input.placeholders.enter_title_of_project')" />
        <x-slot:below>
            <x-global::forms.button-group name="projectState" :label="__('label.project_state')" aria-describedby="projectState-help">
                <x-global::forms.button-group.option value="0" :checked="! $isClosed">{!! __('label.open') !!}</x-global::forms.button-group.option>
                <x-global::forms.button-group.option value="-1" :checked="$isClosed">{!! __('label.closed') !!}</x-global::forms.button-group.option>
            </x-global::forms.button-group>
            <small id="projectState-help">{{ __('text.project_state_help') }}</small>
        </x-slot:below>
    </x-global::layout.title-area>

    <div class="lt-detail-body">
        <x-global::elements.card :title="__('label.accomplish')">
            <div class="lt-editor-box">
                <textarea name="details" id="details" class="tiptapComplex" rows="5" cols="50" aria-label="{{ __('label.accomplish') }}">{{ $project['details'] }}</textarea>
                <i class="fa fa-pencil" aria-hidden="true"></i>
            </div>
        </x-global::elements.card>

        <x-global::elements.card :title="__('label.project_picture')">
            <div class="lt-settings-picture">
                {{-- projectsController.readURL / saveCroppie / clearCroppie need these ids and classes. --}}
                <img src="{{ BASE_URL }}/api/projects?projectAvatar={{ $project['id'] }}&v={{ format($project['modified'])->timestamp() }}" class="lt-avatar lt-avatar--lg profileImg" alt="{{ __('headlines.profile_picture') }}" id="previousImage" />
                <div id="projectAvatar"></div>
                <div class="fileupload fileupload-new" data-provides="fileupload">
                    <span class="btn btn-default btn-file">
                        <span class="fileupload-new">{!! __('buttons.select_file') !!}</span>
                        <span class="fileupload-exists">{!! __('buttons.change') !!}</span>
                        <input type="file" name="file" onchange="leantime.projectsController.readURL(this)" accept=".jpg,.png,.gif,.webp" aria-label="{{ __('label.project_picture') }}" />
                    </span>
                    <a href="#" class="btn btn-default fileupload-exists" data-dismiss="fileupload" onclick="leantime.projectsController.clearCroppie()">{!! __('buttons.remove') !!}</a>
                    <span id="save-picture" class="btn btn-primary fileupload-exists ld-ext-right">
                        <span onclick="leantime.projectsController.saveCroppie()">{!! __('buttons.save') !!}</span>
                        <span class="ld ld-ring ld-spin"></span>
                    </span>
                </div>
                <small>{{ __('text.project_picture_help') }}</small>
            </div>
        </x-global::elements.card>

        <div class="lt-detail-side">
            <x-global::elements.card :title="__('tabs.ticketDetails')">
                <ul class="lt-list">
                    <x-global::settings.row icon="fa fa-calendar" :title="__('label.project_start')" for="projectStart">
                        <input type="text" class="dates" name="start" id="projectStart" autocomplete="off" value="{{ format($project['start'])->date() }}" placeholder="{{ __('language.dateformat') }}" />
                    </x-global::settings.row>
                    <x-global::settings.row icon="fa fa-calendar-check" :title="__('label.project_end')" for="projectEnd">
                        <input type="text" class="dates" name="end" id="projectEnd" autocomplete="off" value="{{ format($project['end'])->date() }}" placeholder="{{ __('language.dateformat') }}" />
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
                </ul>
                @can('clients.create')
                    <a class="lt-settings-note" href="{{ BASE_URL }}/clients/newClient" target="_blank">{!! __('label.client_not_listed') !!}</a>
                @endcan
            </x-global::elements.card>

            <x-global::elements.card :title="__('labels.defaultaccess')">
                <p class="lt-settings-note" id="projectAccess-help">{{ __('text.project_access_help') }}</p>
                <x-global::forms.select enhanced width="full" name="globalProjectUserAccess" aria-label="{{ __('labels.defaultaccess') }}" aria-describedby="projectAccess-help">
                    <option value="restricted" @selected($project['psettings'] == 'restricted')>{!! __('labels.only_chose') !!}</option>
                    <option value="clients" @selected($project['psettings'] == 'clients')>{!! __('labels.everyone_in_client') !!}</option>
                    <option value="all" @selected($project['psettings'] == 'all')>{!! __('labels.everyone_in_org') !!}</option>
                </x-global::forms.select>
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
