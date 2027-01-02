<?php

namespace Unit\app\Core\UI;

use Leantime\Core\UI\FontFiles;
use Unit\TestCase;

final class FontFilesTest extends TestCase
{
    private const CSS = '@font-face{font-family:Roboto;font-style:normal;font-weight:700;src:url(../fonts/Roboto-Medium.woff2?a1) format("woff2"),url(../fonts/Roboto-Medium.ttf?a2) format("truetype")}'
        .'@font-face{font-family:Roboto;font-style:italic;font-weight:400;src:url(../fonts/Roboto-LightItalic.woff2?b1) format("woff2")}'
        .'@font-face{font-family:Roboto;font-style:normal;font-weight:400;src:url(../fonts/Roboto-Light.woff2?c1) format("woff2")}'
        .'@font-face{font-family:Roboto;font-style:normal;font-weight:500;src:url(../fonts/Roboto-Medium.woff2?a1) format("woff2")}'
        .'@font-face{font-family:"Atkinson Hyperlegible";font-style:normal;font-weight:400;src:url(../fonts/Atkinson.ttf?d1) format("truetype")}'
        .'@font-face{font-display:block;font-family:Font Awesome\ 6 Free;font-style:normal;font-weight:900;src:url(../fonts/fa-solid-900.woff2?e1) format("woff2")}'
        .'@font-face{font-family:Font Awesome\ 6 Brands;font-style:normal;src:url(../fonts/fa-brands-400.woff2?f1) format("woff2")}';

    public function test_it_names_the_upright_files_of_the_text_font_and_the_icons_once(): void
    {
        $this->assertSame(
            ['fonts/Roboto-Medium.woff2?a1', 'fonts/Roboto-Light.woff2?c1', 'fonts/fa-solid-900.woff2?e1'],
            FontFiles::paths(self::CSS, 'Roboto')
        );
    }

    public function test_another_text_font_loads_its_own_file_and_not_the_default_one(): void
    {
        $this->assertSame(
            ['fonts/Atkinson.ttf?d1', 'fonts/fa-solid-900.woff2?e1'],
            FontFiles::paths(self::CSS, 'Atkinson Hyperlegible')
        );
    }

    public function test_an_unknown_font_still_loads_the_icons(): void
    {
        $this->assertSame(['fonts/fa-solid-900.woff2?e1'], FontFiles::paths(self::CSS, ''));
    }

    public function test_nothing_is_named_when_the_styles_are_not_built(): void
    {
        $this->assertSame([], FontFiles::urls('0.0.0-not-built', 'Roboto'));
    }
}
