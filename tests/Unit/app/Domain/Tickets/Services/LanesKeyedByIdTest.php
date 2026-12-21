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
 * Board lanes grouped by parent task or by project are keyed by the parent's or project's id, so
 * two with the same name get their own lane id (fold state, counts), while lanes stay ordered by name.
 */
class LanesKeyedByIdTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_two_parents_with_the_same_headline_get_their_own_lane(): void
    {
        $groups = $this->service([
            $this->task(1, 0, ''),
            $this->task(2, 0, ''),
            $this->task(11, 1, 'Finalize dishes'),
            $this->task(12, 2, 'Finalize dishes'),
        ])->getAllGrouped(['groupBy' => 'dependingTicketId']);

        $parentLanes = array_values(array_filter($groups, fn ($group) => $group['label'] === 'Finalize dishes'));

        $this->assertSame(['1', '2'], array_column($parentLanes, 'id'));
        $this->assertSame([[11], [12]], array_map(fn ($group) => array_column($group['items'], 'id'), $parentLanes));
    }

    public function test_parent_lanes_stay_ordered_by_headline_with_no_parent_last(): void
    {
        $groups = $this->service([
            $this->task(1, 0, ''),
            $this->task(2, 0, ''),
            $this->task(3, 0, ''),
            $this->task(11, 3, 'Write notes'),
            $this->task(12, 1, 'Cost recipes'),
            $this->task(13, 2, 'Cost recipes'),
        ])->getAllGrouped(['groupBy' => 'dependingTicketId']);

        $this->assertSame(['Cost recipes', 'Cost recipes', 'Write notes', 'label.no_parent_task'], array_column($groups, 'label'));
        $this->assertSame(['1', '2', '3', '0'], array_column($groups, 'id'));
    }

    public function test_two_projects_with_the_same_name_get_their_own_lane(): void
    {
        $groups = $this->service([
            ['id' => 1, 'projectId' => 7, 'projectName' => 'Website'],
            ['id' => 2, 'projectId' => 9, 'projectName' => 'Website'],
            ['id' => 3, 'projectId' => 4, 'projectName' => 'Apps'],
        ])->getAllGrouped(['groupBy' => 'projectId']);

        $this->assertSame(['Apps', 'Website', 'Website'], array_column($groups, 'label'));
        $this->assertSame(['4', '7', '9'], array_column($groups, 'id'));
    }

    public function test_status_breakdown_keeps_same_named_parent_lanes_apart(): void
    {
        $service = $this->service([
            $this->task(1, 0, ''),
            $this->task(2, 0, ''),
            $this->task(11, 1, 'Finalize dishes'),
            $this->task(12, 2, 'Finalize dishes'),
            $this->task(13, 2, 'Finalize dishes'),
        ]);
        $groups = $service->getAllGrouped(['groupBy' => 'dependingTicketId']);

        $breakdown = $service->getStatusBreakdownBySwimlane($groups, [3 => 'New']);

        $this->assertSame(1, $breakdown['1']['totalCount']);
        $this->assertSame(2, $breakdown['2']['totalCount']);
    }

    private function task(int $id, int $parentId, string $parentHeadline): array
    {
        return ['id' => $id, 'headline' => 'Task '.$id, 'dependingTicketId' => $parentId, 'parentHeadline' => $parentHeadline, 'status' => 3];
    }

    private function service(array $tickets): Tickets
    {
        return new Tickets(
            language: $this->make(Language::class, ['__' => fn ($key) => $key]),
            ticketRepository: $this->make(TicketRepository::class, ['getAllBySearchCriteria' => fn () => $tickets]),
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
