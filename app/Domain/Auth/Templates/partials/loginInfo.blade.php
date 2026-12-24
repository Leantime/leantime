@dispatchEvent('beforeUserinfoMenuOpen')

<div class="userinfo">
    @dispatchEvent('afterUserinfoMenuOpen')
    @php
        $companyLogo = session()->exists("companysettings.logoPath") && session("companysettings.logoPath") !== false && session("companysettings.logoPath") !== ''
            ? session("companysettings.logoPath")
            : null;
    @endphp
    <x-global::actions.dropdown variant="panel" menu-as="ul" :ariaLabel="__('headlines.my_profile')">
        <x-slot:trigger class="profileHandler {{ $companyLogo ? 'includeLogo' : '' }}" href="{{ BASE_URL }}/users/editOwn/" preload="mouseover">
            <x-global::elements.avatar :user-id="$user['id'] ?? null" :version="$user['modified'] ?? null" />
            @if ($companyLogo)
                <img src="{{ $companyLogo }}" class="logo tw-pl-1" alt="" />
            @endif
        </x-slot:trigger>
        @dispatchEvent('afterUserinfoDropdownMenuOpen')
        <li>
            <a href='{{ BASE_URL }}/users/editOwn/' preload="mouseover">
                {!! __("menu.my_profile") !!}
            </a>
        </li>
        @dispatchEvent('afterMyProfile')
        <li>
            <a href='{{ BASE_URL }}/users/editOwn#theme' preload="mouseover">
                {!! __("menu.theme") !!}
            </a>
        </li>
        <li>
            <a href='{{ BASE_URL }}/users/editOwn#background' preload="mouseover">
                {!! __("menu.background") !!}
            </a>
        </li>
        @dispatchEvent('afterTheme')
        <li>
            <a href='{{ BASE_URL }}/users/editOwn#settings' preload="mouseover">
                {!! __("menu.settings") !!}
            </a>
        </li>
        @dispatchEvent('afterSettings')
        <li class="border">
            @can('plugins.manage')
                <a href='{{BASE_URL}}/plugins/marketplace#/help/support' >
                    <span class="fa-solid fa-hand-holding-heart" style="color:#f61067;"></span> {{ __('link.support_us') }}
                </a>
            @else
                <a href='#/help/support'  >
                    <span class="fa-solid fa-hand-holding-heart" style="color:#f61067;"></span> {{ __('link.support_us') }}
                </a>
            @endcan
        </li>
        <li class="border">
            <a href='{{ BASE_URL }}/auth/logout'>
                {!! __("menu.sign_out") !!}
            </a>
        </li>
        @dispatchEvent('beforeUserinfoDropdownMenuClose')
    </x-global::actions.dropdown>
@dispatchEvent('beforeUserinfoMenuClose')
</div>
@dispatchEvent('afterUserinfoMenuClose')
