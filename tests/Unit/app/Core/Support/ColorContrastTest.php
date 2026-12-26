<?php

namespace Unit\app\Core\Support;

use Leantime\Core\Support\ColorContrast;
use Unit\TestCase;

final class ColorContrastTest extends TestCase
{
    public function test_luminance_of_black_and_white(): void
    {
        $this->assertEqualsWithDelta(0.0, ColorContrast::luminance('#000000'), 0.0001);
        $this->assertEqualsWithDelta(1.0, ColorContrast::luminance('#ffffff'), 0.0001);
        $this->assertEqualsWithDelta(1.0, ColorContrast::luminance('#FFF'), 0.0001);
    }

    public function test_non_hex_values_have_no_luminance(): void
    {
        $this->assertNull(ColorContrast::luminance('var(--grey)'));
        $this->assertNull(ColorContrast::luminance('red'));
        $this->assertNull(ColorContrast::luminance(''));
        $this->assertNull(ColorContrast::luminance(null));
        $this->assertNull(ColorContrast::luminance('#12345'));
    }

    public function test_ratio_matches_wcag(): void
    {
        $this->assertEqualsWithDelta(21.0, ColorContrast::ratio('#000', '#fff'), 0.01);
        $this->assertEqualsWithDelta(4.87, ColorContrast::ratio('#1b75bb', '#ffffff'), 0.01);
        $this->assertEqualsWithDelta(2.17, ColorContrast::ratio('#b0b0b0', '#ffffff'), 0.01);
        $this->assertNull(ColorContrast::ratio('#fff', 'var(--x)'));
    }

    public function test_text_color_is_picked_per_fill(): void
    {
        // Dark fills keep white text; light fills get dark text.
        $this->assertFalse(ColorContrast::prefersDarkText('#1b75bb'));
        $this->assertFalse(ColorContrast::prefersDarkText('#7A4FB8'));
        $this->assertTrue(ColorContrast::prefersDarkText('#f7d774'));
        $this->assertTrue(ColorContrast::prefersDarkText('#b0b0b0'));
        $this->assertNull(ColorContrast::prefersDarkText('var(--dark-grey)'));

        $this->assertSame('var(--dark-grey-text-color)', ColorContrast::labelTextColor('#1b75bb'));
        $this->assertSame('var(--grey-text-color)', ColorContrast::labelTextColor('#f7d774'));
        $this->assertNull(ColorContrast::labelTextColor('var(--dark-grey)'));
    }
}
