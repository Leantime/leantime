{{--
    Project settings → Team: the people on the project, each with a role, and a search to add someone.
    One form with one Save. projectsController moves people between the list and the search
    (data-lt-team-*): picking a name copies that person's <template> into the list.
--}}
@php
    $assignedIds = array_column($project['assignedUsers'], 'id');
    $others = array_filter($availableUsers, fn ($user) => ! in_array($user['id'], $assignedIds));
@endphp

<form method="post" class="lt-settings-panel" action="{{ BASE_URL }}/projects/showProject/{{ $project['id'] }}#team" data-lt-team data-lt-save-in-place>
    <input type="hidden" name="saveUsers" value="1" />
    <x-global::settings.section icon="fa fa-users" :title="__('headlines.on_this_project')" :count="count($project['assignedUsers'])" :description="__('text.project_role_help')" :list="false">
        <ul class="lt-list lt-settings-section-list" data-lt-team-list>
            @foreach ($project['assignedUsers'] as $person)
                @include('projects::partials.settings.teamRow', ['person' => $person])
            @endforeach
        </ul>
        <div class="lt-settings-add">
            <x-global::forms.select enhanced :search="true" width="full" data-lt-team-add="" data-placeholder="{{ __('settings.add_person') }}" aria-label="{{ __('settings.add_person') }}">
                <option value=""></option>
                @foreach ($others as $person)
                    <option value="{{ $person['id'] }}">{{ sprintf(__('text.full_name'), $person['firstname'], $person['lastname']) }}</option>
                @endforeach
            </x-global::forms.select>
            @can('users.create')
                <x-global::forms.button tag="a" link="{{ BASE_URL }}/users/newUser?preSelectProjectId={{ $project['id'] }}" contentRole="default" class="userEditModal"><i class="fa fa-user-plus" aria-hidden="true"></i> {!! __('links.create_user') !!}</x-global::forms.button>
            @endcan
        </div>
    </x-global::settings.section>
    @foreach ($others as $person)
        <template data-lt-team-template="{{ $person['id'] }}">@include('projects::partials.settings.teamRow', ['person' => ['projectRole' => ''] + $person])</template>
    @endforeach
    <div class="lt-card-ft">
        <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" name="saveUsers" />
    </div>
</form>
