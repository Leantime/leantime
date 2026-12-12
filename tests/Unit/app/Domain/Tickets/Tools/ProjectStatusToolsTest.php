<?php

namespace Unit\app\Domain\Tickets\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Setting\Services\Setting;
use Leantime\Domain\Setting\Tools\RenameStatusTool;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Tools\AddStatusTool;
use Unit\TestCase;

/**
 * addStatus and renameStatus pass what they're given to the service and report its refusals.
 */
class ProjectStatusToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_add_status_passes_its_fields_and_reports_the_new_id(): void
    {
        $called = null;
        $tickets = $this->make(Tickets::class, ['addStatusLabel' => function (...$args) use (&$called) {
            $called = $args;

            return 7;
        }]);

        $result = (new AddStatusTool($tickets))->handle(new Request([
            'projectId' => 12, 'name' => 'Awarded', 'statusType' => 'DONE', 'colour' => 'green', 'showOnBoard' => false,
        ]));

        $this->assertSame([12, 'Awarded', 'DONE', 'green', false], $called);
        $this->assertFalse($result->isError());
        $this->assertStringContainsString('status ID 7', (string) $result->content());
    }

    public function test_add_status_defaults_and_refusals(): void
    {
        $called = null;
        $tickets = $this->make(Tickets::class, ['addStatusLabel' => function (...$args) use (&$called) {
            $called = $args;

            throw new ValidationException(['name' => ['taken']], 'This project already has a status called "Done" (ID 0).');
        }]);

        $result = (new AddStatusTool($tickets))->handle(new Request(['projectId' => 12, 'name' => 'Done']));

        $this->assertSame([12, 'Done', 'NEW', 'grey', true], $called, 'defaults: NEW, grey, on the board');
        $this->assertTrue($result->isError());
        $this->assertStringContainsString('already has a status called "Done"', (string) $result->content());
    }

    public function test_rename_status_renames_a_to_do_status_in_the_named_project(): void
    {
        $called = null;
        $settings = $this->make(Setting::class, ['saveProjectLabel' => function (...$args) use (&$called) {
            $called = $args;

            return true;
        }]);

        $result = (new RenameStatusTool($settings))->handle(new Request(['projectId' => 12, 'statusId' => 2, 'name' => 'Submitted']));

        $this->assertSame(['ticketlabels', 2, 'Submitted', 12], $called);
        $this->assertFalse($result->isError());
        $this->assertStringContainsString('"Submitted"', (string) $result->content());
    }

    public function test_rename_status_reports_a_refusal(): void
    {
        $settings = $this->make(Setting::class, ['saveProjectLabel' => function () {
            throw new ValidationException(['labelKey' => ['missing']], 'This project has no status with ID 99. getStatusLabels lists its statuses.');
        }]);

        $result = (new RenameStatusTool($settings))->handle(new Request(['projectId' => 12, 'statusId' => 99, 'name' => 'Submitted']));

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('getStatusLabels', (string) $result->content());
    }
}
