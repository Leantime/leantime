<!DOCTYPE html>
<html dir="{{ __('language.direction') }}" lang="{{ __('language.code') }}">
<head>
    @include('global::sections.header')
    @stack('styles')
</head>

<body class="" hx-ext="preload" hx-headers='{"X-CSRF-TOKEN": "{{ csrf_token() }}"}'>

    @include('global::sections.appAnnouncement')

    <div class="mainwrapper menu{{ session("menuState") ?? "closed" }}">
        {{-- Below 1200px the menu is a drawer that starts closed, whatever the saved desktop choice is
             (menuController.js, which opens and closes it). Closed here, before the first paint, so the
             drawer doesn't cover the page until the scripts have run. --}}
        <script>
            if (window.matchMedia('(max-width: 1199px)').matches) {
                document.currentScript.parentElement.classList.replace('menuopen', 'menuclosed');
            }
        </script>

        <div class="header">

            <div class="headerinner">

                <a class="barmenu" href="javascript:void(0);" aria-label="{{ __('label.toggle_menu') }}">
                    <span class="fa fa-bars" aria-hidden="true"></span>
                </a>

                <div class="logo">
                    <a
                        href="{{ BASE_URL }}"
                        aria-label="{{ __('label.leantime_home') }}"
                        style="background-image: url('{{ BASE_URL }}/dist/images/logo.svg')"
                    >&nbsp;</a>
                </div>

                @include('menu::headMenu')
            </div><!-- headerinner -->

        </div><!-- header -->



        {{-- data-side-apps: keeps the place of the side apps free until they arrive, after the page
             content (side-apps.css), so the content doesn't get narrower while the page loads. --}}
        <div
            class="overlay"
            style="position: relative; --lt-sideapp-w: {{ $sideAppWidth }}px"
            @if (! empty($sideApps)) data-side-apps="{{ empty($openSideApp) ? 'closed' : 'open' }}" @endif
        >
            <div class="leftpanel">
                <div class="leftmenu">
                    @include('menu::menu')
                </div><!-- leftmenu -->
            </div>
            <div class="rightpanel {{ $section }}">
                <div class="primaryContent">
                    @include('global::sections.appUrlWarning')
                    @isset($action, $module)
                        @include("$module::$action")
                    @else
                        @yield('content')
                    @endisset
                    <div class="clearfix"></div>
                    @include('global::sections.footer')
                </div>

            </div>

            @include('global::sections.sideApps')

        </div><!-- rightpanel -->

        <div class="menu-backdrop" aria-hidden="true"></div>

    </div><!-- mainwrapper -->

    @include('global::sections.pageBottom')
    {{-- Page init scripts. Kept in a container so the in-place refresh after a modal (modals.js
         softReload) can re-run them without re-running the layout's own scripts. --}}
    <div id="lt-page-scripts">
        @stack('scripts')
    </div>
    @include('help::helpermodal')
    @include('help::partials.helpGuide')
</body>

</html>
