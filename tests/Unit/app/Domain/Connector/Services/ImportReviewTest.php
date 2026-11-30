<?php

namespace Unit\app\Domain\Connector\Services;

use Leantime\Core\Language;
use Leantime\Domain\Connector\Services\Connector;
use Leantime\Domain\Connector\Services\ImportReview;
use Leantime\Domain\Connector\Services\Integrations;
use Leantime\Domain\Connector\Services\ReviewFixes;
use Leantime\Domain\Connector\Services\ReviewTable;
use Leantime\Domain\CsvImport\Services\Presets;
use Unit\TestCase;

/**
 * The check step shared by the import page and the MCP tools: rows imported before.
 */
class ImportReviewTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_only_the_review_says_which_to_do_a_row_updates(): void
    {
        $parsed = [];
        $lookups = [];
        $connector = $this->make(Connector::class, [
            'importedBefore' => function (string $source, array $refsByKey) use (&$lookups) {
                $lookups[] = [$source, $refsByKey];

                return ['WEB-1' => 12];
            },
            'parseValues' => function ($fields, $values) use (&$parsed) {
                $parsed = [$fields, $values];

                return [];
            },
            'reviewProblems' => fn () => ['cells' => [], 'general' => [], 'fixable' => []],
            'reviewedValues' => fn () => [],
        ]);
        $review = new ImportReview(
            $connector,
            new Presets,
            $this->make(ReviewFixes::class, ['apply' => fn ($values) => $values, 'choices' => fn () => ['open' => [], 'applied' => []]]),
            $this->make(ReviewTable::class, ['build' => fn () => []]),
            $this->make(Integrations::class, ['getEntityFields' => fn () => []]),
            $this->make(Language::class, ['__' => fn (string $key) => $key]),
        );

        // Jira rows, as an assistant might pass them: the second one names a to-do of its own.
        $jira = ['Summary' => '', 'Issue Type' => 'Task', 'Status' => 'To Do', 'Priority' => 'High', 'Assignee' => '', 'Reporter' => '', 'Created' => ''];
        $review->review([
            ['Issue key' => 'WEB-1', 'Issue id' => '10001'] + $jira,
            ['Issue key' => 'WEB-2', 'Issue id' => '10002', Connector::IMPORTED_ID => '777'] + $jira,
        ], [['sourceField' => 'Summary', 'leantimeField' => 'headline']], 'tickets', 9, [], 'update');

        $this->assertSame([['jira', ['WEB-1' => '10001', 'WEB-2' => '10002']]], $lookups, 'keys with their Issue ids');
        [$fields, $values] = $parsed;
        $this->assertSame('12', $values[0][Connector::IMPORTED_ID]);
        $this->assertArrayNotHasKey(Connector::IMPORTED_ID, $values[1], 'a row can\'t name the to-do it updates');
        $this->assertContains(['sourceField' => 'Issue id', 'leantimeField' => Connector::SOURCE_REF.':jira'], $fields);
    }
}
