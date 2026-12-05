<?php

namespace Unit\app\Core\Support;

use Leantime\Core\Support\PlainTextHtml;
use PHPUnit\Framework\TestCase;

/**
 * Plain text from AI assistants keeps its line breaks and bullet lists once stored as HTML.
 */
class PlainTextHtmlTest extends TestCase
{
    public function test_line_breaks_and_paragraphs_are_kept(): void
    {
        $this->assertSame(
            '<p>Line one<br>Line two</p><p>New paragraph</p>',
            PlainTextHtml::fromText("Line one\nLine two\n\nNew paragraph")
        );
    }

    public function test_bullet_lines_become_a_list(): void
    {
        $this->assertSame(
            '<p>Decisions:</p><ul><li>Ship Friday</li><li>Ben owns QA</li></ul><p>Thanks</p>',
            PlainTextHtml::fromText("Decisions:\n- Ship Friday\n* Ben owns QA\nThanks")
        );
    }

    public function test_special_characters_are_escaped(): void
    {
        $this->assertSame('<p>Q&amp;A: is 3 &lt; 4?</p>', PlainTextHtml::fromText('Q&A: is 3 < 4?'));
    }

    public function test_html_is_left_alone(): void
    {
        $html = "<p>Already <strong>HTML</strong></p>\n<ul><li>one</li></ul>";

        $this->assertSame($html, PlainTextHtml::fromText($html));
        $this->assertSame('', PlainTextHtml::fromText(''));
        $this->assertSame('One line', strip_tags(PlainTextHtml::fromText('One line')));
    }

    public function test_windows_line_endings_are_handled(): void
    {
        $this->assertSame('<p>a<br>b</p>', PlainTextHtml::fromText("a\r\nb"));
    }
}
