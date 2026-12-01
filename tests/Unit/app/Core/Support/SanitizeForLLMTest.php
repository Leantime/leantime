<?php

namespace Test\Unit;

use Illuminate\Support\Str;
use Leantime\Domain\Tickets\Models\Tickets;
use Leantime\Domain\Tickets\Support\TicketFormatter;

class SanitizeForLLMTest extends \Unit\TestCase
{
    public function test_user_content_characters_and_indentation_are_preserved(): void
    {
        $description = "Quotes: \"double quotes\"\nJSON: {\"json\": 1}\nPath: C:\\path\n    indented  spacing";

        $this->assertSame($description, Str::sanitizeForLLM($description));
    }

    public function test_ticket_formatter_preserves_user_content_characters_and_indentation(): void
    {
        $description = "Quotes: \"double quotes\"\nJSON: {\"json\": 1}\nPath: C:\\path\n    indented  spacing";
        $ticket = new Tickets([
            'id' => 123,
            'headline' => 'Ticket headline',
            'description' => $description,
        ]);

        $formatted = (new TicketFormatter($ticket))->format();

        $this->assertStringContainsString($description, $formatted);
    }

    public function test_prompt_injection_patterns_are_still_removed(): void
    {
        $this->assertSame('hello world', Str::sanitizeForLLM('hello <system>world</system>'));
    }
}
