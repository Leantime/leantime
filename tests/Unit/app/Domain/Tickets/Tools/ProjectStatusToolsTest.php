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

        $this->assertSame(['ticketlabels', '2', 'Submitted', 12], $called, 'passed as given, for the service to read as a whole number');
        $this->assertFalse($result->isError());
        $this->assertStringContainsString('"Submitted"', (string) $result->content());
    }

    /**
     * "not-a-status" and 2.5 reach the service as given, so they're refused there instead of
     * being cast to status 0 (Done) or 2.
     */
    public function test_rename_status_does_not_cast_the_status_id(): void
    {
        $sent = [];
        $settings = $this->make(Setting::class, ['saveProjectLabel' => function ($module, $labelKey) use (&$sent) {
            $sent[] = $labelKey;

            return true;
        }]);
        $tool = new RenameStatusTool($settings);

        foreach (['not-a-status', 2.5, '2.5', true] as $statusId) {
            $tool->handle(new Request(['projectId' => 12, 'statusId' => $statusId, 'name' => 'Submitted']));
        }

        $this->assertSame(['not-a-status', '2.5', '2.5', ''], $sent);
    }

    /**
     * showOnBoard is read as a boolean: "false" and 0 mean off; a value that isn't yes or no keeps
     * the default.
     */
    public function test_add_status_reads_show_on_board_as_a_boolean(): void
    {
        $shown = [];
        $tickets = $this->make(Tickets::class, ['addStatusLabel' => function ($projectId, $name, $type, $colour, $showOnBoard) use (&$shown) {
            $shown[] = $showOnBoard;

            return 7;
        }]);
        $tool = new AddStatusTool($tickets);

        foreach (['false', 0, 'true', 1, 'maybe'] as $value) {
            $tool->handle(new Request(['projectId' => 12, 'name' => 'Awarded', 'showOnBoard' => $value]));
        }

        $this->assertSame([false, false, true, true, true], $shown);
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
