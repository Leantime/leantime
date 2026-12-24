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
 * The Type field in the Filter panel of the to-do views (board, table, list) must not offer
 * "milestone": picking it cancels the default that keeps milestones off and puts them on the
 * board as cards. The milestone views, where milestone is the active type, keep the option.
 */
final class TypeFilterOptionsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    protected function setUp(): void
    {
        parent::setUp();

        session(['currentProject' => 5, 'userdata.id' => 2]);
    }

    public function test_todo_views_do_not_offer_milestone_as_a_type(): void
    {
        $types = $this->service()->getTicketTemplateAssignments([])['types'];

        $this->assertSame(['task', 'subtask', 'story', 'bug'], $types);
    }

    public function test_a_picked_ticket_type_does_not_bring_milestone_back(): void
    {
        $types = $this->service()->getTicketTemplateAssignments(['type' => 'bug,task'])['types'];

        $this->assertNotContains('milestone', $types);
    }

    public function test_milestone_views_keep_milestone_selectable(): void
    {
        $service = $this->service();
        $params = $service->normalizeRoadmapParams([]);

        $assignments = $service->getTicketTemplateAssignments($params);

        $this->assertSame('milestone', $assignments['searchCriteria']['type']);
        $this->assertContains('milestone', $assignments['types']);
    }

    public function test_an_old_link_with_type_milestone_still_shows_it_so_it_can_be_removed(): void
    {
        $types = $this->service()->getTicketTemplateAssignments(['type' => 'task,Milestone'])['types'];

        $this->assertContains('milestone', $types);
    }

    /** @dataProvider milestonePageTypes */
    public function test_milestone_pages_always_offer_milestone(string $pickedType): void
    {
        $service = $this->service();
        $criteria = $service->prepareTicketSearchArray(['type' => $pickedType]);

        $types = $service->getTypeFilterOptions($criteria, milestoneView: true);

        $this->assertSame(['task', 'subtask', 'story', 'bug', 'milestone'], $types);
    }

    public static function milestonePageTypes(): array
    {
        return [
            'type cleared (Calendar)' => [''],
            'another type picked' => ['task'],
            'milestone picked' => ['milestone'],
        ];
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
