<!DOCTYPE html>
<html dir="{{ __('language.direction') }}" lang="{{ __('language.code') }}">
<head>
    @include('global::sections.header')
    <style>
        .leantimeLogo { position: fixed; bottom: 10px; inset-inline-end: 10px; }
    </style>
    @stack('styles')
    @php
        $entryTheme = app(\Leantime\Core\UI\Theme::class);
        $entryAccents = $entryTheme->getColorMode() === 'dark' ? $entryTheme->getBaseAccentColors() : null;
    @endphp
    @if ($entryAccents && preg_match('/^#[0-9a-fA-F]{3,8}$/', $entryAccents[0]) && preg_match('/^#[0-9a-fA-F]{3,8}$/', $entryAccents[1]))
        {{-- Dark mode lightens the accents for text; the gradient panel keeps the scheme's own colours. --}}
        <style>body.loginpage { --entry-accent1: {{ $entryAccents[0] }}; --entry-accent2: {{ $entryAccents[1] }}; }</style>
    @endif
</head>

<body class="loginpage" style="height:100%;" hx-headers='{"X-CSRF-TOKEN": "{{ csrf_token() }}"}'>

<div class="header hidden-gt-sm tw-p-[10px]" style="background:var(--header-gradient)">
    <a href="{!! BASE_URL !!}" target="_blank">
        <img src="{{ BASE_URL }}/dist/images/logo.svg" alt="{{ __('label.leantime_home') }}" class="tw-h-full" style="width: auto; max-width: 100%; object-fit: contain;" />
    </a>
</div>

<div class="row" style="min-height:100vh; max-width: 98vw; height: auto;">
    <div class="col-md-4 hidden-phone regLeft">

        <div class="logo">
            <a href="{!! BASE_URL !!}" target="_blank">
                <img src="{{ BASE_URL }}/dist/images/logo.svg" alt="{{ __('label.leantime_home') }}" />
            </a>
        </div>

        {{-- A page can replace this panel's content (the sign-up shows its steps here). --}}
        @hasSection('entryLeft')
            @yield('entryLeft')
        @else
            <div class="welcomeContent">
                @dispatchFilter('welcomeText', '<h1 class="mainWelcome">'.$language->__("headlines.welcome_back").'</h1>')
            </div>

            @dispatchFilter('belowWelcomeText', '')
        @endif

    </div>
    <div class="col-md-8 col-sm-12 regRight">

        <div class="regpanel">
            <div class="regpanelinner">

                @if($logoPath != '')
                    <a href="{!! BASE_URL !!}" target="_blank">

                        @if(!str_ends_with($logoPath, "dist/images/logo.svg" ))
                            <img src="{{ $logoPath }}" class="tw-h-full" style="width: auto; max-width: 100%; object-fit: contain;" />
                        @endif
                    </a>
                @endif

                @isset($action, $module)
                    @include("$module::$action")
                @else
                    @yield('content')
                @endisset
            </div>
        </div>

    </div>
    <div class="leantimeLogo">
        <img style="height: 25px;" src="{!! BASE_URL !!}/dist/images/logo-powered-by-leantime.png">
    </div>
</div>

@include('global::sections.pageBottom')
@stack('scripts')
</body>

</html>
