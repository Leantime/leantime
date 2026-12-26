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
 * The Filter button's count shows only the filters a person picked, never the built-in defaults.
 */
final class FilterCountTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_a_fresh_board_counts_no_filters(): void
    {
        $service = $this->service();
        $criteria = $service->prepareTicketSearchArray([]);

        $this->assertSame('milestone', $criteria['excludeType'], 'Milestones stay hidden by default');
        $this->assertSame(0, $service->countSetFilters($criteria));
    }

    public function test_filters_the_person_picked_are_still_counted(): void
    {
        $service = $this->service();
        $criteria = $service->prepareTicketSearchArray([
            'users' => '3',
            'status' => '1,2',
            'term' => 'menu',
        ]);

        $this->assertSame(3, $service->countSetFilters($criteria));
    }

    public function test_a_picked_type_counts_once_and_milestones_stay_hidden(): void
    {
        $service = $this->service();
        $criteria = $service->prepareTicketSearchArray(['type' => 'bug']);

        $this->assertSame('milestone', $criteria['excludeType']);
        $this->assertSame(1, $service->countSetFilters($criteria));
    }

    public function test_grouping_and_sorting_are_not_counted(): void
    {
        $service = $this->service();
        $criteria = $service->prepareTicketSearchArray([
            'groupBy' => 'milestoneid',
            'orderBy' => 'priority',
            'orderDirection' => 'ASC',
        ]);

        $this->assertSame(0, $service->countSetFilters($criteria));
    }

    private function service(): Tickets
    {
        return new Tickets(
            language: $this->make(Language::class),
            ticketRepository: $this->make(TicketRepository::class),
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
