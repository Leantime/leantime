<?php

namespace Unit\app\Core\Support;

use Illuminate\Support\Str;
use Unit\TestCase;

/**
 * Str::textToHtml(): plain text from AI assistants and API clients keeps its line breaks and
 * lists once stored as HTML. The services (quick add, patch, comments) use it, so JSON-RPC and
 * every MCP tool get the same result.
 */
final class TextToHtmlTest extends TestCase
{
    public function test_line_breaks_and_paragraphs_are_kept(): void
    {
        $this->assertSame('<p>Line one<br>Line two</p><p>New paragraph</p>', $this->html("Line one\nLine two\n\nNew paragraph"));
    }

    public function test_bullet_lines_become_a_list(): void
    {
        $this->assertSame(
            '<p>Decisions:</p><ul><li>Ship Friday</li><li>Ben owns QA</li></ul><p>Thanks</p>',
            $this->html("Decisions:\n- Ship Friday\n- Ben owns QA\n\nThanks")
        );
        $this->assertSame('<ul><li>Milk</li><li>Eggs</li></ul>', $this->html("• Milk\n• Eggs"));
    }

    public function test_typed_html_and_special_characters_are_escaped(): void
    {
        $this->assertSame('<p>Q&amp;A: is 3 &lt; 4?</p>', $this->html('Q&A: is 3 < 4?'));
        $this->assertStringNotContainsString('javascript:', $this->html('[click](javascript:alert(1))'));
    }

    public function test_a_tag_inside_a_code_example_is_plain_text(): void
    {
        $this->assertSame('<p>Use <code>&lt;p&gt;</code> for the summary.<br>Next step</p>', $this->html("Use `<p>` for the summary.\nNext step"));
    }

    public function test_html_and_empty_text_are_left_alone(): void
    {
        $html = "<p>Already <strong>HTML</strong></p>\n<ul><li>one</li></ul>";

        $this->assertSame($html, Str::textToHtml($html));
        $this->assertSame('', Str::textToHtml(''));
        $this->assertSame('', Str::textToHtml(null));
    }

    public function test_windows_line_endings_are_handled(): void
    {
        $this->assertSame('<p>a<br>b</p>', $this->html("a\r\nb"));
    }

    private function html(string $text): string
    {
        return (string) preg_replace('/>\s+</', '><', Str::textToHtml($text));
    }
}
