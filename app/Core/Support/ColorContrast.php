<?php

namespace Leantime\Core\Support;

/**
 * WCAG 2.x contrast math for colours people pick themselves (milestone colours, for example), so
 * the text on a fill can be chosen per colour: light text on dark fills, dark text on light ones.
 */
final class ColorContrast
{
    /**
     * Relative luminance (0 = black, 1 = white) of a #rgb or #rrggbb colour, or null when the
     * value isn't a hex colour (a CSS variable, a named colour, an empty string).
     */
    public static function luminance(?string $color): ?float
    {
        if (! is_string($color) || preg_match('/^#?([0-9a-f]{3}|[0-9a-f]{6})$/i', trim($color), $match) !== 1) {
            return null;
        }

        $hex = $match[1];
        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }

        $linear = static function (string $channel): float {
            $value = hexdec($channel) / 255;

            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $linear(substr($hex, 0, 2))
            + 0.7152 * $linear(substr($hex, 2, 2))
            + 0.0722 * $linear(substr($hex, 4, 2));
    }

    /**
     * Contrast ratio (1 to 21) between two hex colours, or null when either isn't a hex colour.
     */
    public static function ratio(?string $first, ?string $second): ?float
    {
        $firstLuminance = self::luminance($first);
        $secondLuminance = self::luminance($second);
        if ($firstLuminance === null || $secondLuminance === null) {
            return null;
        }

        return (max($firstLuminance, $secondLuminance) + 0.05) / (min($firstLuminance, $secondLuminance) + 0.05);
    }

    /**
     * Whether dark (black) text reads better than white text on this fill. Null when the fill
     * isn't a hex colour, so the caller keeps its default text colour.
     */
    public static function prefersDarkText(?string $fill): ?bool
    {
        $whiteContrast = self::ratio($fill, '#ffffff');
        $blackContrast = self::ratio($fill, '#000000');
        if ($whiteContrast === null || $blackContrast === null) {
            return null;
        }

        return $blackContrast > $whiteContrast;
    }

    /**
     * The text colour for a label on this fill, as one of the label palette's text tokens: the
     * grey label's dark text on light fills, the dark grey label's white text on dark fills.
     * Null when the fill isn't a hex colour.
     */
    public static function labelTextColor(?string $fill): ?string
    {
        return match (self::prefersDarkText($fill)) {
            true => 'var(--grey-text-color)',
            false => 'var(--dark-grey-text-color)',
            null => null,
        };
    }
}
