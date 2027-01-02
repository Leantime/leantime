<?php

namespace Unit\app\Domain\Tickets\Services;

use Leantime\Core\Language;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Domain\Clients\Services\Clients;
use Leantime\Domain\Comments\Services\Comments;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Setting\Repositories\Setting;
use Leantime\Domain\Sprints\Services\Sprints;
use Leantime\Domain\Tickets\Repositories\TicketHistory;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Timesheets\Repositories\Timesheets as TimesheetRepository;
use Leantime\Domain\Timesheets\Services\Timesheets;
use Unit\TestCase;

/**
 * A to-do without a milestone may store milestoneid as NULL or 0. Grouped by milestone, both
 * belong in the one "No Milestone" lane; a NULL one used to drop off the board, table and list.
 */
final class NoMilestoneLaneTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_null_and_zero_share_the_no_milestone_lane(): void
    {
        $groups = $this->service([
            ['id' => 1, 'milestoneid' => null, 'milestoneHeadline' => null],
            ['id' => 2, 'milestoneid' => 0, 'milestoneHeadline' => null],
            ['id' => 3, 'milestoneid' => '0', 'milestoneHeadline' => null],
        ])->getAllGrouped(['groupBy' => 'milestoneid']);

        $this->assertCount(1, $groups);
        $lane = array_values($groups)[0];
        $this->assertSame('No Milestone Set', $lane['label']);
        $this->assertSame('0', $lane['value']);
        $this->assertSame([1, 2, 3], array_column($lane['items'], 'id'));
    }

    public function test_no_to_do_goes_missing_when_grouped_by_milestone(): void
    {
        $tickets = [
            ['id' => 1, 'milestoneid' => null, 'milestoneHeadline' => null],
            ['id' => 2, 'milestoneid' => 0, 'milestoneHeadline' => null],
        ];

        $groups = $this->service($tickets)->getAllGrouped(['groupBy' => 'milestoneid']);

        $this->assertCount(count($tickets), array_merge(...array_column(array_values($groups), 'items')));
    }

    private function service(array $tickets): Tickets
    {
        return new Tickets(
            language: $this->make(Language::class),
            ticketRepository: $this->make(TicketRepository::class, ['getAllBySearchCriteria' => fn (): array => $tickets]),
            timesheetsRepo: $this->make(TimesheetRepository::class),
            settingsRepo: $this->make(Setting::class),
            projectService: $this->make(Projects::class),
            timesheetService: $this->make(Timesheets::class),
            sprintService: $this->make(Sprints::class),
            ticketHistoryRepo: $this->make(TicketHistory::class),
            goalcanvasService: $this->make(Goalcanvas::class),
            dateTimeHelper: $this->make(DateTimeHelper::class),
            commentService: $this->make(Comments::class),
            clientService: $this->make(Clients::class),
            projectModules: $this->allModulesOn(),
        );
    }
}
