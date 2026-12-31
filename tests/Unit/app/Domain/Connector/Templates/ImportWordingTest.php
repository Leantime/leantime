<?php

namespace Unit\app\Domain\Connector\Templates;

use Unit\TestCase;

/**
 * The import's English text promises only what the import does.
 */
final class ImportWordingTest extends TestCase
{
    /**
     * Reads one key of the English language file.
     *
     * @param  string  $key  The language key.
     */
    private function english(string $key): string
    {
        $strings = parse_ini_file(APP_ROOT.'/app/Language/en-US.ini', false, INI_SCANNER_RAW);

        $this->assertIsArray($strings);
        $this->assertArrayHasKey($key, $strings);

        return (string) $strings[$key];
    }

    public function test_the_reimport_line_says_rows_are_updated_and_promises_no_remembered_answers(): void
    {
        $line = $this->english('text.import_ready_reimport');

        // Answers live in one upload's form only; a new upload asks again (remembering them is #14781).
        $this->assertStringNotContainsStringIgnoringCase('answers', $line);
        $this->assertStringContainsString('updated, not added again', $line);
    }

    public function test_the_status_guide_says_other_values_are_asked_about(): void
    {
        $line = $this->english('text.import_guide_status');

        // An unknown status opens a question on the Check step (Connector::UNKNOWN_STATUS).
        $this->assertStringNotContainsString('become New', $line);
        $this->assertStringContainsString('you choose a status on the next step', $line);
    }
}
