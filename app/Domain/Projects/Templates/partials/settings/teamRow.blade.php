{{-- One person in Project settings → Team: name, role on this project, and a remove button. Saved with the page's Save. --}}
@php
    $fullName = sprintf(__('text.full_name'), $person['firstname'], $person['lastname']);
    $notes = array_filter([
        $person['jobTitle'] ?? '',
        ($person['source'] ?? '') === 'api' ? __('label.api_access') : '',
        strtolower($person['status'] ?? '') === 'i' ? strip_tags(__('label.invited')) : '',
    ]);
@endphp
<x-global::settings.row :title="$fullName" :help="implode(' · ', $notes)" data-lt-team-person="{{ $person['id'] }}" data-name="{{ $fullName }}">
    <x-slot:leading><x-global::elements.avatar :userId="$person['id']" :version="$person['modified'] ?? null" /></x-slot:leading>
    <input type="hidden" name="editorId[]" value="{{ $person['id'] }}" />
    @if ($roles::isAtLeast($person['role'], $roles::$admin))
        <span class="lt-settings-role">{{ $roles::label($person['role']) }}</span>
    @else
        <x-global::forms.select name="userProjectRole-{{ $person['id'] }}" class="lt-settings-role" aria-label="{{ $fullName }}: {{ __('label.role') }}">
            <option value="inherit">{{ __('settings.same_as_company_role') }}</option>
            @foreach ($roles::getProjectAssignableRoles() as $projectRoleKey => $projectRoleName)
                <option value="{{ $projectRoleKey }}" @selected(($person['projectRole'] ?? '') == $projectRoleKey)>{{ $roles::label($projectRoleKey) }}</option>
            @endforeach
        </x-global::forms.select>
    @endif
    <x-global::forms.button inputType="button" contentRole="ghost" scale="s" icon="fa fa-trash" class="lt-settings-remove" data-lt-team-remove="" :ariaLabel="__('buttons.remove').': '.$fullName" />
</x-global::settings.row>
