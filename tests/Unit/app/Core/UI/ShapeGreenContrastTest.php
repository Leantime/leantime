<?php

namespace Unit\app\Core\UI;

use Unit\TestCase;

/**
 * --color-shape-green paints shapes that say "on track" or "low priority" without a word beside
 * them (a goal's dot, a card's left edge). They need 3:1 against the surface they sit on.
 */
final class ShapeGreenContrastTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function themes(): array
    {
        return [
            'default light' => ['default/css/light.css', '#ffffff'],
            'default dark' => ['default/css/dark.css', '#1e293b'],
            'minimal light' => ['minimal/css/light.css', '#ffffff'],
            'minimal dark' => ['minimal/css/dark.css', '#1e293b'],
        ];
    }

    /**
     * @dataProvider themes
     */
    public function test_the_shape_green_is_visible_on_its_surface(string $file, string $surface): void
    {
        $css = (string) file_get_contents(APP_ROOT.'/public/theme/'.$file);
        $green = $this->resolve($css, '--color-shape-green');

        $this->assertGreaterThanOrEqual(3.0, $this->contrast($green, $surface), "$file: $green on $surface");
    }

    private function resolve(string $css, string $token): string
    {
        $this->assertSame(1, preg_match('/^\s*'.preg_quote($token, '/').':\s*([^;]+);/m', $css, $match), "$token is not defined");

        return preg_match('/^var\((--[\w-]+)\)$/', trim($match[1]), $reference)
            ? $this->resolve($css, $reference[1])
            : trim($match[1]);
    }

    private function contrast(string $first, string $second): float
    {
        $luminances = array_map($this->luminance(...), [$first, $second]);

        return (max($luminances) + 0.05) / (min($luminances) + 0.05);
    }

    private function luminance(string $hex): float
    {
        $channels = array_map(function (string $channel): float {
            $value = hexdec($channel) / 255;

            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(ltrim($hex, '#'), 2));

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }
}
