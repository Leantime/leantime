<title>@dispatchFilter('page_title', $sitename)</title>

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
<script>document.documentElement.setAttribute('data-theme', 'dark');</script>
@endif
<meta name="theme" content="{{ $theme }}">
<meta name="identifier-URL" content="{!! BASE_URL !!}">
<meta name="leantime-version" content="{{ $version }}">
<meta name="soft-reload" content="{{ $softReload ? 'true' : 'false' }}">

@dispatchEvent('afterMetaTags')

<link rel="shortcut icon" href="{!! BASE_URL !!}/dist/images/favicon.png"/>
<link rel="apple-touch-icon" href="{!! BASE_URL !!}/dist/images/apple-touch-icon.png">

@php
    // Cache-buster: the filenames only change per app version, so rebuilds of
    // the SAME version were served stale from browser cache (no query hash in
    // the mix manifest — core mix does not version() the css). The bundle's
    // mtime changes on every build, which busts exactly when needed.
    $mainCssPath = APP_ROOT.'/public/dist/css/main.'.$version.'.min.css';
    $cssBust = is_file($mainCssPath) ? filemtime($mainCssPath) : $version;
@endphp
<link rel="stylesheet" href="{!! BASE_URL !!}/dist/css/main.{!! $version !!}.min.css?v={!! $cssBust !!}"/>
<link rel="stylesheet" href="{!! BASE_URL !!}/dist/css/app.{!! $version !!}.min.css?v={!! $cssBust !!}"/>
@if($tpl->needsComponent('tiptap'))
<link rel="stylesheet" href="{!! BASE_URL !!}/dist/css/tiptap-editor.{!! $version !!}.min.css?v={!! $cssBust !!}"/>
<link rel="stylesheet" href="{!! BASE_URL !!}/dist/css/katex.min.css?v={!! $cssBust !!}"/>
@endif

@dispatchEvent('afterLinkTags')

<script src="{!! BASE_URL !!}/api/i18n?v={!! $version !!}"></script>

<script src="{!! BASE_URL !!}/dist/js/compiled-htmx.{!! $version !!}.min.js"></script>
<script src="{!! BASE_URL !!}/dist/js/compiled-htmx-extensions.{!! $version !!}.min.js"></script>

<!-- libs -->
<script src="{!! BASE_URL !!}/dist/js/compiled-frameworks.{!! $version !!}.min.js"></script>
<script src="{!! BASE_URL !!}/dist/js/compiled-framework-plugins.{!! $version !!}.min.js"></script>
<script src="{!! BASE_URL !!}/dist/js/compiled-global-component.{!! $version !!}.min.js"></script>
<script src="{!! BASE_URL !!}/dist/js/compiled-mermaid.{!! $version !!}.min.js"></script>
{{-- Feature-component libraries are leaf bundles used only inside controller
     functions that run on/after DOMContentLoaded (e.g. initCalendar()), never at
     module-load. Deferring them keeps these heavy bundles (the tiptap editor alone
     is ~6.8MB) from blocking first render; deferred scripts still execute before
     DOMContentLoaded, so the init handlers find them ready. --}}
@if($tpl->needsComponent('calendar'))
<script defer src="{!! BASE_URL !!}/dist/js/compiled-calendar-component.{!! $version !!}.min.js"></script>
@endif
@if($tpl->needsComponent('table'))
<script defer src="{!! BASE_URL !!}/dist/js/compiled-table-component.{!! $version !!}.min.js"></script>
@endif
@if($tpl->needsComponent('tiptap'))
<script defer src="{!! BASE_URL !!}/dist/js/compiled-tiptap-toolbar.{!! $version !!}.min.js"></script>
<script defer src="{!! BASE_URL !!}/dist/js/compiled-tiptap-editor.{!! $version !!}.min.js"></script>
@endif
@if($tpl->needsComponent('gantt'))
<script defer src="{!! BASE_URL !!}/dist/js/compiled-gantt-component.{!! $version !!}.min.js"></script>
@endif
@if($tpl->needsComponent('chart'))
<script defer src="{!! BASE_URL !!}/dist/js/compiled-chart-component.{!! $version !!}.min.js"></script>
@endif

@dispatchEvent('afterScriptLibTags')

<!-- app -->
<script src="{!! BASE_URL !!}/dist/js/compiled-app.{!! $version !!}.min.js"></script>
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
        <link rel="stylesheet" @isset($style['id']) id="{{{ $style['id'] }}}" @endisset href="{!! $style['url'] !!}"/>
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

    // Both stops of the tour gradient need to work with the same label color.
    $secondaryLum = $accentLuminance($accents[1] ?? null);
    $tourHeaderNeedsContrast = $primaryLum !== null && $secondaryLum !== null
        && 1.05 / (max($primaryLum, $secondaryLum) + 0.05) < 4.5;
    $tourHeaderCanUseDarkLabel = $tourHeaderNeedsContrast
        && (min($primaryLum, $secondaryLum) + 0.05) / ($darkLabelLuminance + 0.05) >= 4.5;

    // Light mode: the accents as TEXT (links, tabs, the active menu item). A light accent, such as a
    // pale company colour, can't be read as words, so its text version keeps the hue and saturation
    // and gets darker until it reaches 4.5:1 on the greyest light surface those words sit on (the
    // minimal theme's tabs, #e6e6e6), and so on white too. Dark mode makes its lighter text version
    // in dark.css. core/snippets.js repeats this for the live colour preview.
    $accentTextSurfaceLuminance = $accentLuminance('#e6e6e6');
    $accentTextColor = static function ($color) use ($accentLuminance, $accentTextSurfaceLuminance): ?string {
        $luminance = $accentLuminance($color);
        if ($luminance === null) {
            return null;
        }

        if (($accentTextSurfaceLuminance + 0.05) / ($luminance + 0.05) >= 4.5) {
            return '#'.strtolower(ltrim($color, '#'));
        }

        [$red, $green, $blue] = array_map(static fn ($value) => $value / 255, sscanf(ltrim($color, '#'), '%02x%02x%02x'));

        $max = max($red, $green, $blue);
        $min = min($red, $green, $blue);
        $delta = $max - $min;
        $lightness = ($max + $min) / 2;
        $saturation = $delta == 0 ? 0 : $delta / (1 - abs(2 * $lightness - 1));
        $hue = match (true) {
            $delta == 0 => 0,
            $max == $red => fmod(($green - $blue) / $delta + 6, 6),
            $max == $green => ($blue - $red) / $delta + 2,
            default => ($red - $green) / $delta + 4,
        };

        for ($step = $lightness; $step > 0; $step -= 0.01) {
            $chroma = (1 - abs(2 * $step - 1)) * $saturation;
            $second = $chroma * (1 - abs(fmod($hue, 2) - 1));
            [$r, $g, $b] = match ((int) floor($hue)) {
                0 => [$chroma, $second, 0],
                1 => [$second, $chroma, 0],
                2 => [0, $chroma, $second],
                3 => [0, $second, $chroma],
                4 => [$second, 0, $chroma],
                default => [$chroma, 0, $second],
            };
            $offset = $step - $chroma / 2;
            $hex = sprintf('#%02x%02x%02x', round(($r + $offset) * 255), round(($g + $offset) * 255), round(($b + $offset) * 255));
            if (($accentTextSurfaceLuminance + 0.05) / ($accentLuminance($hex) + 0.05) >= 4.5) {
                return $hex;
            }
        }

        return '#000000';
    };
@endphp
<style id="colorSchemeSetter">
    :root { --nav-scrim: {{ $navNeedsScrim ? '0.22' : '0' }}; }
    @if($mainActionLabelColor)
        :root { --main-action-label-color: {{ $mainActionLabelColor }}; }
    @endif
    @if($tourHeaderCanUseDarkLabel)
        :root { --tour-header-color: #1a1a1a; }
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
            {{-- Scoped to light mode, so switching the mode in a live preview (data-theme) leaves dark.css in charge. --}}
            @if(($accentText = $accentTextColor($accent)) !== null)
                :root:not([data-theme="dark"]) { --accent{{ $loop->iteration }}-text: {{ $accentText }}; }
            @endif
        @endif
    @endforeach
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
