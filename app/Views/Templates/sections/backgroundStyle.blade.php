{{--
    The user's page background. Rendered in the page header and swapped out of band
    (oob = true) when the user changes their background in their settings.

    Variables: $themeBg (image URL), $themeBgCss (the URL as CSS string, Header::toCssString),
    $themeOpacity, $themeType ('gradient' | 'image').
--}}
<style id="backgroundImageSetter" @if(!empty($oob)) hx-swap-oob="true" @endif>
    {{-- Painted on the shell's background layer (.rightpanel:before spans the whole row below the
         header), so the image also sits behind the left menu, and on the top bar's copy of that
         layer (.header::before), so the solid bar still shows the same picture. The selectors
         outrank the themes' opacity rules for those layers. --}}
    @if(!empty($themeBg))
        .mainwrapper .overlay .rightpanel:before,
        .mainwrapper .header::before {
            background-image: url({!! $themeBgCss ?? '""' !!});
            opacity: {{ $themeOpacity }};
            mix-blend-mode: {{ $themeType == 'image' ? 'normal' : 'multiply' }};
            background-size: var(--background-size, cover);
        }
        @if($themeType == 'image')
            {{-- A photo, not the accent gradient, sits behind the default theme's top bar and left
                 menu: their text stays white instead of following the accents
                 (--accent-gradient-label-color, sections/header). --}}
            :root { --nav-link-on-image-color: #fff; }
        @endif
    @endif
</style>
