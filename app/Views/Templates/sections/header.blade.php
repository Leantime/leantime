<title>{{ $tpl->dispatchTplFilter('page_title', $pageTitle, ['sitename' => $sitename]) }}</title>

<meta name="csrf-token" content="{{ csrf_token() }}">
<meta name="requestId" content="{{ \Illuminate\Support\Str::random(4) }}">
<meta name="description" content="{{ $sitename }}">
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-touch-fullscreen" content="yes">
<meta name="theme-color" content="{{ $primaryColor }}">
<meta name="color-scheme" content="{{ $themeColorMode }}">
@if ($themeColorMode === 'dark')
{{-- The editor, Docs and the reverse wizard keep their dark styles under [data-theme="dark"]. --}}
{{-- Paper is always light, so the dark markers come off while the page is printed. --}}
<script>
    document.documentElement.setAttribute('data-theme', 'dark');
    (function () {
        var pageTheme = null, darkParts = [];
        window.addEventListener('beforeprint', function () {
            pageTheme = document.documentElement.getAttribute('data-theme');
            document.documentElement.removeAttribute('data-theme');
            ['rd-dark', 'ra-dark'].forEach(function (name) {
                document.querySelectorAll('.' + name).forEach(function (el) {
                    el.classList.remove(name);
                    darkParts.push([el, name]);
                });
            });
        });
        window.addEventListener('afterprint', function () {
            if (pageTheme) {
                document.documentElement.setAttribute('data-theme', pageTheme);
            }
            darkParts.splice(0).forEach(function (part) { part[0].classList.add(part[1]); });
        });
    })();
</script>
@endif
<meta name="theme" content="{{ $theme }}">
<meta name="identifier-URL" content="{!! BASE_URL !!}">
<meta name="leantime-version" content="{{ $version }}">
<meta name="soft-reload" content="{{ $softReload ? 'true' : 'false' }}">

@dispatchEvent('afterMetaTags')

<link rel="shortcut icon" href="{!! BASE_URL !!}/dist/images/favicon.png"/>
<link rel="apple-touch-icon" href="{!! BASE_URL !!}/dist/images/apple-touch-icon.png">

{{-- Before the styles, so words and icons have their final width when the page is first drawn. --}}
@foreach ($fontFiles as $fontFile)
<link rel="preload" as="font" crossorigin href="{{ $fontFile }}"/>
@endforeach

{{-- distUrl() adds the build time ("?v="), so browsers never pair a new page with an old file. --}}
<link rel="stylesheet" href="{!! \Leantime\Core\UI\AssetVersion::distUrl('css/main.'.$version.'.min.css', $version) !!}"/>
<link rel="stylesheet" href="{!! \Leantime\Core\UI\AssetVersion::distUrl('css/app.'.$version.'.min.css', $version) !!}"/>
@if($tpl->needsComponent('tiptap'))
<link rel="stylesheet" href="{!! \Leantime\Core\UI\AssetVersion::distUrl('css/tiptap-editor.'.$version.'.min.css', $version) !!}"/>
<link rel="stylesheet" href="{!! \Leantime\Core\UI\AssetVersion::distUrl('css/katex.min.css', $version) !!}"/>
@endif

@dispatchEvent('afterLinkTags')

<script src="{!! BASE_URL !!}/api/i18n?v={!! $i18nVersion ?? $version !!}"></script>

<script src="{!! \Leantime\Core\UI\AssetVersion::distUrl('js/compiled-htmx.'.$version.'.min.js', $version) !!}"></script>
<script src="{!! \Leantime\Core\UI\AssetVersion::distUrl('js/compiled-htmx-extensions.'.$version.'.min.js', $version) !!}"></script>

<!-- libs -->
<script src="{!! \Leantime\Core\UI\AssetVersion::distUrl('js/compiled-frameworks.'.$version.'.min.js', $version) !!}"></script>
<script src="{!! \Leantime\Core\UI\AssetVersion::distUrl('js/compiled-framework-plugins.'.$version.'.min.js', $version) !!}"></script>
<script src="{!! \Leantime\Core\UI\AssetVersion::distUrl('js/compiled-global-component.'.$version.'.min.js', $version) !!}"></script>
<script src="{!! \Leantime\Core\UI\AssetVersion::distUrl('js/compiled-mermaid.'.$version.'.min.js', $version) !!}"></script>
{{-- Feature-component libraries are leaf bundles used only inside controller
     functions that run on/after DOMContentLoaded (e.g. initCalendar()), never at
     module-load. Deferring them keeps these heavy bundles (the tiptap editor alone
     is ~6.8MB) from blocking first render; deferred scripts still execute before
     DOMContentLoaded, so the init handlers find them ready. --}}
@if($tpl->needsComponent('calendar'))
<script defer src="{!! \Leantime\Core\UI\AssetVersion::distUrl('js/compiled-calendar-component.'.$version.'.min.js', $version) !!}"></script>
@endif
@if($tpl->needsComponent('table'))
<script defer src="{!! \Leantime\Core\UI\AssetVersion::distUrl('js/compiled-table-component.'.$version.'.min.js', $version) !!}"></script>
@endif
@if($tpl->needsComponent('tiptap'))
<script defer src="{!! \Leantime\Core\UI\AssetVersion::distUrl('js/compiled-tiptap-toolbar.'.$version.'.min.js', $version) !!}"></script>
<script defer src="{!! \Leantime\Core\UI\AssetVersion::distUrl('js/compiled-tiptap-editor.'.$version.'.min.js', $version) !!}"></script>
@endif
@if($tpl->needsComponent('gantt'))
<script defer src="{!! \Leantime\Core\UI\AssetVersion::distUrl('js/compiled-gantt-component.'.$version.'.min.js', $version) !!}"></script>
@endif
@if($tpl->needsComponent('chart'))
<script defer src="{!! \Leantime\Core\UI\AssetVersion::distUrl('js/compiled-chart-component.'.$version.'.min.js', $version) !!}"></script>
@endif

@dispatchEvent('afterScriptLibTags')

<!-- app -->
<script src="{!! \Leantime\Core\UI\AssetVersion::distUrl('js/compiled-app.'.$version.'.min.js', $version) !!}"></script>
@dispatchEvent('afterMainScriptTag')

<!--
//For future file based ref js loading
<script src="{!! BASE_URL !!}/dist/js/{{ ucwords(\Leantime\Core\Controller\Frontcontroller::getModuleName()) }}/Js/{{ \Leantime\Core\Controller\Frontcontroller::getModuleName() }}Controller.js"></script>
-->

<!-- theme & custom -->
{{-- Theme js/css are optional: Theme::getAssetPath() returns FALSE when the
     file doesn't exist (the default theme ships no js at all). Rendering that
     as src=""/href="" makes the browser re-request the current page and try to
     execute the HTML as a script ("Refused to execute script ... MIME type
     ('text/html')"), so skip missing assets entirely. --}}
@foreach ($themeScripts as $script)
    @if(! empty($script))
        <script src="{!! $script !!}"></script>
    @endif
@endforeach

@foreach ($themeStyles as $style)
    @if(! empty($style['url']))
        <link rel="stylesheet" @isset($style['id']) id="{{{ $style['id'] }}}" @endisset @isset($style['media']) media="{{ $style['media'] }}" @endisset href="{!! $style['url'] !!}"/>
    @endif
@endforeach

@dispatchEvent('afterScriptsAndStyles')

<!-- Replace main theme colors -->
@php
    $accentLuminance = static function ($color): ?float {
        if (! is_string($color) || ! preg_match('/^#?([0-9a-fA-F]{6})$/', $color, $hex)) {
            return null;
        }

        [$red, $green, $blue] = sscanf($hex[1], '%02x%02x%02x');
        $linear = static fn ($value) => ($value /= 255) <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;

        return 0.2126 * $linear($red) + 0.7152 * $linear($green) + 0.0722 * $linear($blue);
    };

    // The nav bar sets white controls on the accent gradient. A light accent is
    // a mid-tone that fails WCAG AA for white text; detect that per-theme and
    // enable a dark scrim only then, so dark-accent themes stay fully vivid.
    $navNeedsScrim = false;
    foreach ($accents as $accentColor) {
        // No usable accent value here — nothing to reason about, skip.
        if ($accentColor === false || $accentColor === null || $accentColor === '') {
            continue;
        }
        // A real accent we can't parse as 6-digit hex (e.g. rgb()/hsl()/named
        // colors): we can't measure its luminance, so fail closed and enable the
        // scrim to protect white nav-text contrast rather than assuming it's safe.
        $accentLum = $accentLuminance($accentColor);
        if ($accentLum === null || 1.05 / ($accentLum + 0.05) < 4.5) {
            $navNeedsScrim = true;
            break;
        }
    }

    // Primary buttons put a white label on the first accent. Where that is below AA and dark
    // text reads better (light accents, e.g. Forest in dark mode), the label turns dark.
    $primaryLum = $accentLuminance($accents[0] ?? null);
    $darkLabelLuminance = 0.0103; // #1a1a1a
    $mainActionLabelColor = null;
    if ($primaryLum !== null) {
        $whiteLabelContrast = 1.05 / ($primaryLum + 0.05);
        $darkLabelContrast = ($primaryLum + 0.05) / ($darkLabelLuminance + 0.05);
        if ($whiteLabelContrast < 4.5 && $darkLabelContrast > $whiteLabelContrast) {
            $mainActionLabelColor = '#1a1a1a';
        }
    }

    // The band on top of a window fades from the first accent to the second under one label color. It stays
    // one color when that label is dark, or when the second accent is too light even with the nav's scrim.
    $bandIsOneColor = $mainActionLabelColor !== null;
    if (! $bandIsOneColor && is_string($accents[1] ?? null) && $accentLuminance($accents[1]) !== null) {
        $scrimmed = array_map(static fn ($value) => (int) round($value * 0.78), sscanf(ltrim($accents[1], '#'), '%02x%02x%02x'));
        $bandIsOneColor = 1.05 / ($accentLuminance(sprintf('#%02x%02x%02x', ...$scrimmed)) + 0.05) < 4.5;
    }

    // Both stops of the accent gradient (the tour header, and the nav in the default theme's light
    // mode) need to work with the same label color.
    $secondaryLum = $accentLuminance($accents[1] ?? null);
    $tourHeaderNeedsContrast = $primaryLum !== null && $secondaryLum !== null
        && 1.05 / (max($primaryLum, $secondaryLum) + 0.05) < 4.5;
    // The dark label has to read along the whole gradient, not only at its two stops: between two
    // light but different colours (green to magenta, say) the sRGB blend can be much darker.
    $gradientDarkestLum = null;
    if ($tourHeaderNeedsContrast) {
        $stops = array_map(static fn ($color) => sscanf(ltrim($color, '#'), '%02x%02x%02x'), [$accents[0], $accents[1]]);
        for ($step = 0; $step <= 10; $step++) {
            $mix = array_map(static fn ($a, $b) => (int) round($a + ($b - $a) * $step / 10), $stops[0], $stops[1]);
            $lum = $accentLuminance(sprintf('#%02x%02x%02x', ...$mix));
            $gradientDarkestLum = $gradientDarkestLum === null ? $lum : min($gradientDarkestLum, $lum);
        }
    }
    $tourHeaderCanUseDarkLabel = $gradientDarkestLum !== null
        && ($gradientDarkestLum + 0.05) / ($darkLabelLuminance + 0.05) >= 4.5;
@endphp
<style id="colorSchemeSetter">
    :root { --nav-scrim: {{ $navNeedsScrim ? '0.22' : '0' }}; }
    @if($mainActionLabelColor)
        :root { --main-action-label-color: {{ $mainActionLabelColor }}; }
    @endif
    @if($bandIsOneColor)
        :root { --modal-band-background: var(--header-bg-color); }
    @endif
    @if($tourHeaderCanUseDarkLabel)
        :root { --tour-header-color: #1a1a1a; --accent-gradient-label-color: #1a1a1a; }
    @elseif($tourHeaderNeedsContrast)
        :root {
            --tour-header-bg: var(--main-action-bg);
            --tour-header-color: var(--main-action-label-color, var(--main-action-color));
        }
    @endif
    @foreach ($accents as $accent)
        @if($accent !== false)
            :root {
                --accent{{ $loop->iteration }}: {{{ $accent }}};
            }
        @endif
    @endforeach
    @if($themeColorMode === 'dark')
        @media print {
            :root { color-scheme: light; }
            @if(! empty($printAccents))
                :root { --accent1: {{{ $printAccents[0] }}}; --accent2: {{{ $printAccents[1] }}}; }
            @endif
        }
    @endif
</style>

<style id="fontStyleSetter">
    :root {
        --primary-font-family: '{{{ $themeFont }}}', 'Helvetica Neue', Helvetica, sans-serif;
    }
</style>


@include('global::sections.backgroundStyle')


@dispatchEvent('afterThemeColors')


<script>
    window.leantime.currentProject = '{{ session("currentProject") }}';
    window.leantime.editorSettings = { emojiSuggestions: @json($emojiSuggestions ?? true) };
</script>
