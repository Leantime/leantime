<?php

namespace Unit\app\Domain\Connector\Models;

use Leantime\Domain\Connector\Models\ImportResult;
use Unit\TestCase;

/**
 * "To finish" on the Done page: one entry per to-do, from its last saved row.
 */
final class ImportResultTest extends TestCase
{
    public function test_a_to_do_saved_twice_is_listed_once_with_its_last_row(): void
    {
        $result = new ImportResult;
        $result->setSkipped(5, 'Receipts', 9, ['editorId']);
        $result->setSkipped(6, 'Payment', 9, ['status']);
        $result->setSkipped(5, 'Receipts', 10, ['editorId', 'storypoints']);

        $this->assertSame([6 => [6, 9, ['status']], 5 => [5, 10, ['editorId', 'storypoints']]], array_map(fn (array $item): array => [$item['id'], $item['projectId'], $item['fields']], $result->skipped));
    }

    public function test_a_later_row_that_gives_the_value_clears_it(): void
    {
        $result = new ImportResult;
        $result->setSkipped(5, 'Receipts', 9, ['editorId']);
        $result->setSkipped(5, 'Receipts', 9, []);

        $this->assertSame([], $result->skipped);
    }
}
