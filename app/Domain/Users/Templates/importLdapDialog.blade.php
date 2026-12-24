@extends($layout)
@section('content')

<div class="showDialogOnLoad" style="display:none;">

    <x-global::actions.modal-header>
    <x-slot:title><i class="fa fa-arrow-circle-o-right"></i> {!! __('headlines.import_ldap_users') !!}</x-slot:title>
</x-global::actions.modal-header>{!! $tpl->displayNotification() !!}

    @if ($confirmUsers)
        <form class="importModal userImportModal" method="post" action="{{ BASE_URL }}/users/import">
            @foreach ($allLdapUsers as $user)
                <div>
                    <x-global::forms.checkbox name="users[]" :value="$user['user']" :id="$user['user']" checked>{{ $user['user'] }} - {{ $user['firstname'] }}, {{ $user['lastname'] }}</x-global::forms.checkbox>
                </div>
            @endforeach
            <br />
            <input type="hidden" name="importSubmit" value="1"/>
            <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.import')" />
        </form>

    @else
        <form class="importModal userImportModal" method="post" action="{{ BASE_URL }}/users/import">
            <x-global::forms.field for="ldapPassword" :label="__('label.please_enter_password')">
                <x-global::forms.text-input type="password" name="password" id="ldapPassword" />
            </x-global::forms.field>
            <input type="hidden" name="pwSubmit" value="1"/>
            <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.find_users')" />
        </form>

    @endif

</div>

@endsection
