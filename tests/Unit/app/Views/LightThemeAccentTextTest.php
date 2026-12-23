<?php

namespace Unit\app\Views;

use Unit\TestCase;

/**
 * The light themes write accent-coloured words in --accent1-text / --accent2-text: the accent with its
 * OKLCH lightness and chroma capped. These tests check that the caps in light.css keep that text at
 * 4.5:1 or better on white, the grey tabs (#e6e6e6) and the picked menu row (#e0e0e0) for every hue, and that the fallback for
 * browsers without relative colours does too.
 */
final class LightThemeAccentTextTest extends TestCase
{
    private const SURFACES = ['#ffffff', '#e6e6e6', '#e0e0e0'];

    public static function themes(): array
    {
        return [
            'default' => ['default'],
            'minimal' => ['minimal'],
        ];
    }

    /**
     * @dataProvider themes
     */
    public function test_capped_accent_text_reads_on_light_surfaces_for_every_hue(string $theme): void
    {
        $css = $this->lightCss($theme);

        foreach (['accent1', 'accent2'] as $accent) {
            $found = preg_match('/--'.$accent.'-text:\s*oklch\(from var\(--'.$accent.'\) min\(l, ([0-9.]+)\) min\(c, ([0-9.]+)\) h\)/', $css, $match);
            $this->assertSame(1, $found, "$theme light.css caps --$accent-text with oklch(from …)");

            [$lightnessCap, $chromaCap] = [(float) $match[1], (float) $match[2]];

            // Worst case: the highest luminance any hue and chroma up to the cap can reach at the capped
            // lightness, unclipped (wide-gamut screens) or clipped to sRGB (gamut mapping lowers chroma,
            // which the chroma sweep covers).
            $worst = 0.0;
            for ($hue = 0; $hue < 360; $hue += 2) {
                for ($step = 0; $step <= 30; $step++) {
                    $linear = $this->oklchToLinearSrgb($lightnessCap, $chromaCap * $step / 30, $hue);
                    $clipped = array_map(fn ($value) => min(max($value, 0.0), 1.0), $linear);
                    $worst = max($worst, $this->luminance($linear), $this->luminance($clipped));
                }
            }

            foreach (self::SURFACES as $surface) {
                $ratio = ($this->hexLuminance($surface) + 0.05) / ($worst + 0.05);
                $this->assertGreaterThanOrEqual(4.5, $ratio, "$theme --$accent-text on $surface");
            }
        }
    }

    /** Words painted with a gradient use the readable text versions too, in light and dark. */
    public function test_gradient_text_uses_the_text_versions_of_the_accents(): void
    {
        $css = (string) file_get_contents(APP_ROOT.'/public/assets/css/components/style.default.css');
        $count = preg_match_all('/\{([^{}]*background-clip:\s*text[^{}]*)\}/', $css, $rules);

        $this->assertGreaterThan(0, $count, 'style.default.css still has gradient text');
        foreach ($rules[1] as $rule) {
            $this->assertStringNotContainsString('--element-gradient', $rule);
            $this->assertDoesNotMatchRegularExpression('/var\(--accent[12]\)/', $rule);
        }
    }

    /**
     * @dataProvider themes
     */
    public function test_fallback_mix_reads_on_light_surfaces_even_for_white(string $theme): void
    {
        $css = $this->lightCss($theme);

        foreach (['accent1', 'accent2'] as $accent) {
            $found = preg_match('/--'.$accent.'-text:\s*color-mix\(in srgb, var\(--'.$accent.'\) ([0-9.]+)%, #000\)/', $css, $match);
            $this->assertSame(1, $found, "$theme light.css has a color-mix fallback for --$accent-text");

            // The lightest possible accent (white) mixed with black in sRGB gives this grey.
            $grey = (float) $match[1] / 100;
            $greyLuminance = $this->channel($grey);

            foreach (self::SURFACES as $surface) {
                $ratio = ($this->hexLuminance($surface) + 0.05) / ($greyLuminance + 0.05);
                $this->assertGreaterThanOrEqual(4.5, $ratio, "$theme fallback --$accent-text on $surface");
            }
        }
    }

    /**
     * The big number tiles (My Work, Goals dashboard) have an always dark backing, so their text must
     * not follow the page titles, which turn dark on light accents.
     */
    public function test_big_number_tiles_keep_white_text_on_their_dark_backing(): void
    {
        $css = $this->lightCss('default');
        $this->assertStringContainsString('--big-number-box-color: #fff;', $css);

        $components = (string) file_get_contents(APP_ROOT.'/public/assets/css/components/style.default.css');
        foreach (['.bigNumberBox .icon .fa', '.bigNumberBoxNumber', '.bigNumberBoxText'] as $selector) {
            $this->assertMatchesRegularExpression(
                '/^'.preg_quote($selector, '/').' \{[^}]*\bcolor: var\(--big-number-box-color, var\(--main-titles-color\)\);/m',
                $components,
                $selector
            );
        }

        // Fallback without relative colours: the lightest accent (white), over a white page.
        $found = preg_match('/--big-number-box-bg:[^;]*var\(--accent1\) ([0-9.]+)%, black\) ([0-9.]+)%, transparent\)\);/', $css, $match);
        $this->assertSame(1, $found, 'light.css darkens the accent with black for the tile backing');
        [$mix, $alpha] = [(float) $match[1] / 100, (float) $match[2] / 100];
        $this->assertGreaterThanOrEqual(4.5, 1.05 / ($this->channel($mix * $alpha + 1 - $alpha) + 0.05));

        $found = preg_match('/--big-number-box-bg:[^;]*min\(l, ([0-9.]+)\) c h \/ ([0-9.]+)\)\);/', $css, $match);
        $this->assertSame(1, $found, 'light.css caps the lightness of the tile backing');
        [$lightnessCap, $alpha] = [(float) $match[1], (float) $match[2]];

        // 0.33: a little over the highest chroma an sRGB accent can have.
        for ($hue = 0; $hue < 360; $hue += 2) {
            for ($step = 0; $step <= 30; $step++) {
                $overWhite = array_map(
                    fn ($value): float => $this->channel($this->encode(min(max($value, 0.0), 1.0)) * $alpha + 1 - $alpha),
                    $this->oklchToLinearSrgb($lightnessCap, 0.33 * $step / 30, $hue)
                );
                $this->assertGreaterThanOrEqual(4.5, 1.05 / ($this->luminance($overWhite) + 0.05), "hue $hue");
            }
        }
    }

    private function lightCss(string $theme): string
    {
        return (string) file_get_contents(APP_ROOT.'/public/theme/'.$theme.'/css/light.css');
    }

    /** OKLCH to linear sRGB (Björn Ottosson's OKLab matrices). */
    private function oklchToLinearSrgb(float $lightness, float $chroma, float $hue): array
    {
        $a = $chroma * cos(deg2rad($hue));
        $b = $chroma * sin(deg2rad($hue));

        $l = ($lightness + 0.3963377774 * $a + 0.2158037573 * $b) ** 3;
        $m = ($lightness - 0.1055613458 * $a - 0.0638541728 * $b) ** 3;
        $s = ($lightness - 0.0894841775 * $a - 1.2914855480 * $b) ** 3;

        return [
            4.0767416621 * $l - 3.3077115913 * $m + 0.2309699292 * $s,
            -1.2684380046 * $l + 2.6097574011 * $m - 0.3413193965 * $s,
            -0.0041960863 * $l - 0.7034186147 * $m + 1.7076147010 * $s,
        ];
    }

    private function luminance(array $linear): float
    {
        return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
    }

    /** sRGB-encoded channel (0–1) to linear light. */
    private function channel(float $value): float
    {
        return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
    }

    /** Linear light to an sRGB-encoded channel (0–1). */
    private function encode(float $value): float
    {
        return $value <= 0.0031308 ? $value * 12.92 : 1.055 * $value ** (1 / 2.4) - 0.055;
    }

    private function hexLuminance(string $hex): float
    {
        $rgb = array_map(fn (string $pair): float => $this->channel(hexdec($pair) / 255), str_split(ltrim($hex, '#'), 2));

        return $this->luminance($rgb);
    }
}
