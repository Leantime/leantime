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
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Repositories\TicketHistory;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Timesheets\Repositories\Timesheets as TimesheetRepository;
use Leantime\Domain\Timesheets\Services\Timesheets;
use Unit\TestCase;

/**
 * Board lanes grouped by milestone are keyed by the milestone id, so two milestones with the same
 * name get their own lane id (fold state, counts, drag target), while lanes stay ordered by name.
 */
final class MilestoneLanesTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const MILESTONES = [
        100 => 'Recipe testing',
        101 => 'Recipe testing',
        102 => 'Launch week',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        session(['userdata.id' => 2]);
    }

    public function test_two_milestones_with_the_same_name_get_their_own_lane_id(): void
    {
        $groups = $this->groupedByMilestone([
            ['id' => 1, 'milestoneid' => 100],
            ['id' => 2, 'milestoneid' => 101],
        ]);

        $this->assertSame(['100', '101'], array_column($groups, 'id'));
        $this->assertSame(['Recipe testing', 'Recipe testing'], array_column($groups, 'label'));
        $this->assertSame([[1], [2]], array_map(fn (array $group): array => array_column($group['items'], 'id'), $groups));
    }

    public function test_lane_id_matches_the_lane_value_so_a_dragged_card_gets_that_milestone(): void
    {
        $groups = $this->groupedByMilestone([
            ['id' => 1, 'milestoneid' => 102],
            ['id' => 2, 'milestoneid' => 0],
        ]);

        foreach ($groups as $group) {
            $this->assertSame($group['value'], $group['id']);
        }
    }

    public function test_lanes_stay_ordered_by_name_with_no_milestone_last(): void
    {
        $groups = $this->groupedByMilestone([
            ['id' => 1, 'milestoneid' => 0],
            ['id' => 2, 'milestoneid' => 100],
            ['id' => 3, 'milestoneid' => 102],
            ['id' => 4, 'milestoneid' => 101],
        ]);

        $this->assertSame(['Launch week', 'Recipe testing', 'Recipe testing', 'No Milestone Set'], array_column($groups, 'label'));
        $this->assertSame(['102', '100', '101', '0'], array_column($groups, 'id'));
    }

    public function test_status_breakdown_keeps_same_named_lanes_apart(): void
    {
        $service = $this->service([
            ['id' => 1, 'milestoneid' => 100, 'status' => 3],
            ['id' => 2, 'milestoneid' => 101, 'status' => 1],
            ['id' => 3, 'milestoneid' => 101, 'status' => 1],
        ]);
        $groups = $service->getAllGrouped(['groupBy' => 'milestoneid']);

        $breakdown = $service->getStatusBreakdownBySwimlane($groups, [3 => 'New', 1 => 'Blocked']);

        $this->assertSame(1, $breakdown['100']['totalCount']);
        $this->assertSame(2, $breakdown['101']['totalCount']);
    }

    private function groupedByMilestone(array $tickets): array
    {
        return $this->service($tickets)->getAllGrouped(['groupBy' => 'milestoneid']);
    }

    private function service(array $tickets): Tickets
    {
        $tickets = array_map(fn (array $ticket): array => $ticket + [
            'milestoneHeadline' => self::MILESTONES[$ticket['milestoneid']] ?? '',
            'status' => 3,
        ], $tickets);

        $milestone = function ($id): false|TicketModel {
            if (! isset(self::MILESTONES[$id])) {
                return false;
            }

            $milestone = new TicketModel;
            $milestone->id = $id;
            $milestone->headline = self::MILESTONES[$id];
            $milestone->type = 'milestone';
            $milestone->projectId = 5;
            $milestone->status = 3;
            $milestone->tags = '#1b75bb';
            $milestone->editFrom = '2026-12-01 00:00:00';
            $milestone->editTo = '2026-12-31 00:00:00';

            return $milestone;
        };

        return new Tickets(
            language: $this->make(Language::class, ['__' => fn ($key) => $key]),
            ticketRepository: $this->make(TicketRepository::class, [
                'getAllBySearchCriteria' => fn (): array => $tickets,
                'getTicket' => $milestone,
                'getStateLabels' => [],
            ]),
            timesheetsRepo: $this->make(TimesheetRepository::class),
            settingsRepo: $this->make(Setting::class),
            projectService: $this->make(Projects::class, ['isUserAssignedToProject' => true]),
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
