<?php

namespace Unit\app\Domain\Tickets\Tools;

use Carbon\CarbonImmutable;
use Laravel\Mcp\Request;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Tools\FindMilestonesTool;
use Leantime\Domain\Tickets\Tools\FindTasksTool;
use Leantime\Domain\Tickets\Tools\GetMilestoneTool;
use Unit\TestCase;

/**
 * What assistants read about milestones: days on the person's calendar (an end stored as
 * 2027-01-30 07:59:59 UTC is January 29 in Los Angeles), the status by name, progress in whole
 * percents, and in findTasks the milestone's name and the to-do's creator.
 */
class MilestoneAnswersToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    protected function setUp(): void
    {
        parent::setUp();

        session(['usersettings.timezone' => 'America/Los_Angeles']);
        app()->forgetInstance(DateTimeHelper::class);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-23 10:00:00', 'America/Los_Angeles'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        session()->forget('usersettings.timezone');
        app()->forgetInstance(DateTimeHelper::class);

        parent::tearDown();
    }

    /** The stored milestone: Jan 4 to Jan 29 for someone in Los Angeles, no due date. */
    private function milestone(): TicketModel
    {
        return new TicketModel([
            'id' => 786, 'headline' => 'Pilot launch', 'type' => 'milestone', 'status' => 4, 'projectId' => 13,
            'editFrom' => '2027-01-04 08:00:00', 'editTo' => '2027-01-30 07:59:59', 'dateToFinish' => '0000-00-00 00:00:00',
            'editorId' => 7, 'editorFirstname' => 'Ana', 'editorLastname' => 'Lee', 'tags' => '#bb1b25', 'description' => '<p>First cohort</p>',
        ]);
    }

    private function tickets(array $stubs = []): Tickets
    {
        return $this->make(Tickets::class, $stubs + [
            'getTicket' => fn () => $this->milestone(),
            'getAllMilestones' => fn () => [$this->milestone()],
            'getMilestoneProgress' => fn () => 31.231884057971,
            'getStatusLabels' => fn () => [4 => ['name' => 'In Progress', 'statusType' => 'INPROGRESS', 'class' => 'label-warning']],
        ]);
    }

    public function test_get_milestone_gives_days_status_progress_and_owner(): void
    {
        $text = (string) (new GetMilestoneTool($this->tickets()))->handle(new Request(['id' => 786]))->content();

        $this->assertStringContainsString('Pilot launch', $text);
        $this->assertStringContainsString('2027-01-04', $text);
        $this->assertStringContainsString('2027-01-29', $text, 'the end is the person\'s day');
        $this->assertStringNotContainsString('2027-01-30', $text);
        $this->assertStringContainsString('no date', $text, 'no due date, not 0000-00-00');
        $this->assertStringNotContainsString('0000-00-00', $text);
        $this->assertStringContainsString('In Progress (ID: 4)', $text);
        $this->assertStringContainsString('31%', $text);
        $this->assertStringContainsString('Ana Lee (ID: 7)', $text);
    }

    public function test_find_milestones_gives_days_and_whole_percents(): void
    {
        $text = (string) (new FindMilestonesTool($this->tickets()))->handle(new Request(['projectId' => 13]))->content();

        $this->assertStringContainsString("Start Date: 2027-01-04\n", $text);
        $this->assertStringContainsString("End Date: 2027-01-29\n", $text);
        $this->assertStringContainsString('Progress: 31% completed', $text);
    }

    /**
     * findTasks rows come from the to-do search, which names the creator author* and carries the
     * milestone's name; both used to be dropped ("Untitled Milestone", "Created By: Unknown").
     */
    public function test_find_tasks_shows_the_milestone_name_and_creator_and_leaves_milestones_out(): void
    {
        $criteria = null;
        $tickets = $this->tickets([
            'getAll' => function ($searchCriteria) use (&$criteria) {
                $criteria = $searchCriteria;

                return [[
                    'id' => 15824, 'headline' => 'Ship it', 'type' => 'task', 'status' => 4, 'projectId' => 125, 'projectName' => 'Releases',
                    'milestoneid' => 14209, 'milestoneHeadline' => 'Release Jan 11', 'authorFirstname' => 'Gloria', 'authorLastname' => 'F', 'userId' => 21,
                ]];
            },
        ]);

        $text = (string) (new FindTasksTool($tickets))->handle(new Request(['projectIds' => [125]]))->content();

        $this->assertSame('milestone', $criteria['excludeType']);
        $this->assertStringContainsString('Release Jan 11 (ID: 14209)', $text);
        $this->assertStringNotContainsString('Untitled Milestone', $text);
        $this->assertStringContainsString('Gloria F (ID: 21)', $text);
        $this->assertStringNotContainsString('Unknown', $text);
    }
}
