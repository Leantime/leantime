{{-- The person's own list (profile), or someone else's (edit user page) when $appsOfUserId is given. --}}
@php
    $appsOfUserId ??= null;
@endphp
<div class="row {{ $appsOfUserId ? '' : 'tw-mt-6' }}">
    <div class="col-md-12">
        <x-global::elements.section-header as="h5">{{ __('oauth.headline.connected_apps') }}</x-global::elements.section-header>
        <p>{{ $appsOfUserId ? __('oauth.text.user_connected_apps_intro') : __('oauth.text.connected_apps_intro') }}</p>

        @if (empty($connectedApps))
            @if ($appsOfUserId)
                <p class="tw-mt-2">{{ __('oauth.text.user_no_connected_apps') }}</p>
            @else
                <p class="tw-mt-2">{{ sprintf(__('oauth.text.no_connected_apps'), '') }}<code>{{ $mcpUrl }}</code></p>
            @endif
        @else
            <table class="table table-bordered" id="connected-apps-table">
                <thead>
                    <tr>
                        <th>{{ __('oauth.label.app') }}</th>
                        <th>{{ __('oauth.label.redirects_to') }}</th>
                        <th>{{ __('oauth.label.last_active') }}</th>
                        <th>{{ __('label.actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                @foreach ($connectedApps as $connectedApp)
                    <tr>
                        <td>{{ $connectedApp['name'] }}</td>
                        <td>{{ $connectedApp['redirectHost'] }}</td>
                        <td>{{ format($connectedApp['lastActiveAt'])->date() }} {{ format($connectedApp['lastActiveAt'])->time() }}</td>
                        <td>
                            <x-global::forms.button
                                state="danger"
                                class="btn-sm"
                                hx-delete="{{ $appsOfUserId ? BASE_URL.'/hx/oauth/userConnectedApps/disconnect/'.$appsOfUserId.'?clientId='.rawurlencode($connectedApp['clientId']) : BASE_URL.'/hx/oauth/connectedApps/disconnect/'.$connectedApp['clientId'] }}"
                                hx-confirm="{{ sprintf(__('oauth.text.disconnect_confirm'), $connectedApp['name']) }}"
                                hx-target="#connectedApps"
                                :labelText="__('oauth.buttons.disconnect')" />
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>
</div>
