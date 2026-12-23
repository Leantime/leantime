<?php

namespace Unit\app\Domain\Connector\Services;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Connector\Services\Connector;
use Leantime\Domain\Connector\Services\ImportReview;
use Leantime\Domain\Connector\Services\Integrations;
use Leantime\Domain\CsvImport\Services\Presets;
use Unit\TestCase;

/**
 * ImportReview::reviewRows() and importRows(): the one import entry point for the MCP tools and
 * JSON-RPC.
 */
final class ImportRowsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private int $reviews = 0;

    private function service(bool $canImport = true): ImportReview
    {
        $this->reviews = 0;

        return $this->make(ImportReview::class, [
            'integrations' => $this->make(Integrations::class, [
                'getAvailableEntities' => fn (): array => ['tickets' => ['name' => 'To-Dos']],
                'getEntityFields' => fn (): array => ['headline' => ['name' => 'Title']],
            ]),
            'presets' => new Presets,
            'permissions' => $this->make(PermissionService::class, ['currentUserCan' => fn (): bool => $canImport]),
            'recognise' => fn (): null => null,
            'startingChoices' => fn (): array => [],
            'review' => function (array $values): array {
                $this->reviews++;

                return ['values' => $values, 'flags' => []];
            },
        ]);
    }

    public function test_it_checks_the_permission_itself_for_in_process_callers(): void
    {
        // The MCP tools call it in-process, where no JSON-RPC check runs.
        $this->expectException(AuthorizationException::class);

        try {
            $this->service(canImport: false)->reviewRows([['Title' => 'One']]);
        } finally {
            $this->assertSame(0, $this->reviews, 'nothing is reviewed');
        }
    }

    public function test_rows_are_numbered_below_the_heading_row(): void
    {
        $review = $this->service()->reviewRows([['Title' => 'One'], ['Title' => 'Two', Connector::ROW_KEY => '7']]);

        $this->assertSame('2', $review['values'][0][Connector::ROW_KEY]);
        $this->assertSame('7', $review['values'][1][Connector::ROW_KEY], 'a row number that came with the row stays');
        $this->assertSame(['Title'], $review['headings']);
    }

    public function test_unknown_entities_columns_fields_and_too_many_rows_are_refused(): void
    {
        foreach ([
            fn (ImportReview $s): array => $s->reviewRows([['Title' => 'One']], 'invoices'),
            fn (ImportReview $s): array => $s->reviewRows([['Title' => 'One']], matches: ['Owner' => 'editorId']),
            fn (ImportReview $s): array => $s->reviewRows([['Title' => 'One']], matches: ['Title' => 'nonsense']),
            fn (ImportReview $s): array => $s->reviewRows([]),
            fn (ImportReview $s): array => $s->reviewRows(['not a row']),
            fn (ImportReview $s): array => $s->reviewRows(array_fill(0, ImportReview::MAX_ROWS + 1, ['Title' => 'One'])),
        ] as $index => $call) {
            try {
                $call($this->service());
                $this->fail("call $index should be refused");
            } catch (ValidationException $e) {
                $this->assertNotSame('', $e->getClientMessage());
            }
        }
        $this->assertSame(0, $this->reviews);
    }
}
