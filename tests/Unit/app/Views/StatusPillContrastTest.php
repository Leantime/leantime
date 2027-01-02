<?php

namespace Unit\app\Views;

use Leantime\Core\Support\ColorContrast;
use Leantime\Domain\Tickets\Services\Tickets;
use Unit\TestCase;

/**
 * A status picked in a select shows as a colored pill. Its text has to be readable on every color a
 * status can have, in every theme.
 */
final class StatusPillContrastTest extends TestCase
{
    public static function themes(): array
    {
        return [
            'default light' => ['default/css/light.css'],
            'default dark' => ['default/css/dark.css'],
            'minimal light' => ['minimal/css/light.css'],
            'minimal dark' => ['minimal/css/dark.css'],
        ];
    }

    /**
     * @dataProvider themes
     */
    public function test_every_status_color_has_readable_pill_text(string $file): void
    {
        $theme = (string) file_get_contents(APP_ROOT.'/public/theme/'.$file);
        $labels = (string) file_get_contents(APP_ROOT.'/public/assets/css/components/dropdowns.css');

        foreach (Tickets::STATUS_COLOURS as $class) {
            $rule = '/\.ss-list span\.'.$class.',[^{}]*\{\s*background:\s*var\((--[a-z-]+)\);\s*color:\s*var\((--[a-z-]+)\);/';
            $this->assertSame(1, preg_match($rule, $labels, $names), "$class has a fill and a text color");

            $ratio = ColorContrast::ratio($this->value($theme, $names[1]), $this->value($theme, $names[2]));
            $this->assertNotNull($ratio, "$class uses hex colors in $file");
            $this->assertGreaterThanOrEqual(4.5, $ratio, "$class in $file");
        }
    }

    public function test_the_pill_rule_does_not_replace_the_text_color_of_the_status(): void
    {
        $css = (string) file_get_contents(APP_ROOT.'/public/assets/css/libs/slimselect.leantime.css');

        $count = preg_match_all('/span\[class\*="label-"\]\s*\{([^}]*)\}/', $css, $rules);

        $this->assertGreaterThan(0, $count);
        foreach ($rules[1] as $declarations) {
            $this->assertDoesNotMatchRegularExpression('/(^|[;\s])color\s*:/', $declarations);
        }
    }

    private function value(string $theme, string $name): string
    {
        $this->assertSame(1, preg_match('/^\s*'.$name.':\s*(#[0-9a-fA-F]{3,6})\b/m', $theme, $match), "$name is a hex color");

        return $match[1];
    }
}
