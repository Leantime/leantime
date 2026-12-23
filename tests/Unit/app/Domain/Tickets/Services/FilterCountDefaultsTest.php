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
 * The milestone views start with their own filters (type=milestone on Milestones and Timeline,
 * status=not_done on the overview). The Filter button counts only what the person picked.
 */
final class FilterCountDefaultsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    protected function setUp(): void
    {
        parent::setUp();

        session(['currentProject' => 5, 'userdata.id' => 2]);
    }

    public function test_a_fresh_milestones_view_counts_no_filters(): void
    {
        $service = $this->service();
        $defaults = $service->normalizeRoadmapParams([]);

        $assignments = $service->getTicketTemplateAssignments($defaults, filterDefaults: $defaults);

        $this->assertSame('milestone', $assignments['searchCriteria']['type'], 'The view still shows milestones');
        $this->assertSame(0, $assignments['numOfFilters']);
    }

    public function test_the_tab_links_keep_the_milestones_default(): void
    {
        $service = $this->service();
        $defaults = $service->normalizeRoadmapParams([]);

        $assignments = $service->getTicketTemplateAssignments($defaults, filterDefaults: $defaults);

        // The Calendar tab next to Milestones needs it, or it would list tasks too.
        parse_str(ltrim($assignments['searchParams'], '?'), $linkParams);
        $this->assertSame('milestone', $linkParams['type'] ?? null);
    }

    public function test_a_picked_filter_on_the_milestones_view_is_counted(): void
    {
        $service = $this->service();
        $defaults = $service->normalizeRoadmapParams([]);

        $assignments = $service->getTicketTemplateAssignments(
            $service->normalizeRoadmapParams(['users' => '2']),
            filterDefaults: $defaults
        );

        $this->assertSame(1, $assignments['numOfFilters']);
    }

    public function test_a_type_other_than_the_default_is_counted(): void
    {
        $service = $this->service();
        $defaults = $service->normalizeRoadmapParams([]);

        $criteria = $service->prepareTicketSearchArray($service->normalizeRoadmapParams(['type' => 'milestone,task']));

        $this->assertSame(1, $service->countSetFilters($criteria, $defaults));
    }

    public function test_a_fresh_overview_counts_no_filters(): void
    {
        $service = $this->service();
        $defaults = $service->getMilestonesOverviewSearchCriteria([]);

        $criteria = $service->getMilestonesOverviewSearchCriteria([]);

        $this->assertSame('not_done', $criteria['status'], 'The overview still shows open milestones');
        $this->assertSame(0, $service->countSetFilters($criteria, $defaults));
    }

    public function test_a_picked_status_on_the_overview_is_counted(): void
    {
        $service = $this->service();
        $defaults = $service->getMilestonesOverviewSearchCriteria([]);

        $criteria = $service->getMilestonesOverviewSearchCriteria(['status' => '3', 'term' => 'launch']);

        $this->assertSame(2, $service->countSetFilters($criteria, $defaults));
    }

    public function test_without_defaults_the_count_is_unchanged(): void
    {
        $service = $this->service();

        $criteria = $service->prepareTicketSearchArray(['users' => '2', 'priority' => '1']);

        $this->assertSame(
            $service->countSetFilters($criteria),
            $service->countSetFilters($criteria, [])
        );
    }

    private function service(): Tickets
    {
        return new Tickets(
            language: $this->make(Language::class),
            ticketRepository: $this->make(TicketRepository::class, [
                'getAllBySearchCriteria' => [],
                'getStateLabels' => [],
                'getAllMilestones' => [],
            ]),
            timesheetsRepo: $this->make(TimesheetRepository::class),
            settingsRepo: $this->make(Setting::class),
            projectService: $this->make(Projects::class, ['getUsersWithAccessToProject' => []]),
            timesheetService: $this->make(Timesheets::class, ['isClocked' => false]),
            sprintService: $this->make(Sprints::class, [
                'getCurrentSprintId' => 0,
                'getAllSprints' => [],
                'getAllFutureSprints' => [],
            ]),
            ticketHistoryRepo: $this->make(TicketHistory::class),
            goalcanvasService: $this->make(Goalcanvas::class),
            dateTimeHelper: $this->make(DateTimeHelper::class),
            commentService: $this->make(Comments::class),
            clientService: $this->make(Clients::class),
            projectModules: $this->allModulesOn(),
        );
    }
}
