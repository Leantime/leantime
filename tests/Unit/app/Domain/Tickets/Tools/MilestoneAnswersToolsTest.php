<?php

namespace Unit\app\Domain\Tickets\Tools;

use Carbon\CarbonImmutable;
use Laravel\Mcp\Request;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Tools\FindMilestonesTool;
use Leantime\Domain\Tickets\Tools\FindTasksTool;
use Leantime\Domain\Tickets\Tools\GetMilestoneTool;
use Unit\TestCase;

/**
 * What assistants read about milestones: days on the person's calendar in their date format (an
 * end stored as 2027-01-30 07:59:59 UTC is 01/29/2027 for a profile in Los Angeles using m/d/Y), the status by name, progress in whole
 * percents, and in findTasks the milestone's name and the to-do's creator.
 */
final class MilestoneAnswersToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    protected function setUp(): void
    {
        parent::setUp();

        // A profile in Los Angeles that writes dates as m/d/Y.
        CarbonImmutable::mixin(new CarbonMacros('America/Los_Angeles', 'en-US', 'm/d/Y', 'h:i A'));
        session(['usersettings.timezone' => 'America/Los_Angeles', 'usersettings.date_format' => 'm/d/Y']);
        app()->forgetInstance(DateTimeHelper::class);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-23 10:00:00', 'America/Los_Angeles'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        CarbonImmutable::mixin(new CarbonMacros('UTC', 'en-US', 'Y-m-d', 'H:i'));
        session()->forget(['usersettings.timezone', 'usersettings.date_format']);
        app()->forgetInstance(DateTimeHelper::class);

        parent::tearDown();
    }

    /** The stored milestone: Jan 4 to Jan 29 for someone in Los Angeles; a legacy zero start where asked. */
    private function milestone(string $editFrom = '2027-01-04 08:00:00'): TicketModel
    {
        return new TicketModel([
            'id' => 786, 'headline' => 'Pilot launch', 'type' => 'milestone', 'status' => 4, 'projectId' => 13,
            'editFrom' => $editFrom, 'editTo' => '2027-01-30 07:59:59', 'dateToFinish' => '',
            'editorId' => 7, 'editorFirstname' => 'Ana', 'editorLastname' => 'Lee', 'tags' => '#bb1b25', 'description' => '<p>First cohort</p>',
        ]);
    }

    private function tickets(array $stubs = []): Tickets
    {
        return $this->make(Tickets::class, $stubs + [
            'getTicket' => fn (): TicketModel => $this->milestone(),
            'getAllMilestones' => fn (): array => [$this->milestone()],
            'getMilestoneProgress' => fn (): float => 31.231884057971,
            'getStatusLabels' => fn (): array => [4 => ['name' => 'In Progress', 'statusType' => 'INPROGRESS', 'class' => 'label-warning']],
        ]);
    }

    public function test_get_milestone_gives_days_status_progress_and_owner(): void
    {
        $text = (string) (new GetMilestoneTool($this->tickets()))->handle(new Request(['id' => 786]))->content();

        $this->assertStringContainsString('Pilot launch', $text);
        $this->assertStringContainsString('01/04/2027', $text);
        $this->assertStringContainsString('01/29/2027', $text, 'the end is the person\'s day, in their format');
        $this->assertStringNotContainsString('01/30/2027', $text);
        $this->assertStringNotContainsString('2027-01', $text, 'no UTC or ISO strings');
        $this->assertStringContainsString('In Progress (ID: 4)', $text);
        $this->assertStringContainsString('31%', $text);
        $this->assertStringContainsString('Ana Lee (ID: 7)', $text);
    }

    public function test_a_milestone_without_a_start_says_no_date(): void
    {
        $tickets = $this->tickets(['getTicket' => fn (): TicketModel => $this->milestone('0000-00-00 00:00:00')]);
        $text = (string) (new GetMilestoneTool($tickets))->handle(new Request(['id' => 786]))->content();

        $this->assertStringContainsString('no date', $text);
        $this->assertStringNotContainsString('0000-00-00', $text);
        $this->assertStringNotContainsString('-0001', $text);
    }

    public function test_find_milestones_gives_days_and_whole_percents(): void
    {
        $text = (string) (new FindMilestonesTool($this->tickets()))->handle(new Request(['projectId' => 13]))->content();

        $this->assertStringContainsString("Start Date: 01/04/2027\n", $text);
        $this->assertStringContainsString("End Date: 01/29/2027\n", $text);
        $this->assertStringContainsString('Progress: 31% completed', $text);
    }

    /**
     * findTasks rows come from the to-do search, which names the creator author* (authorId, no
     * userId) and carries the milestone's name; both used to be dropped ("Untitled Milestone",
     * "Created By: Unknown"). The fixture has the columns the search query selects.
     */
    public function test_find_tasks_shows_the_milestone_name_and_creator_and_leaves_milestones_out(): void
    {
        $criteria = null;
        $tickets = $this->tickets([
            'getAll' => function ($searchCriteria) use (&$criteria): array {
                $criteria = $searchCriteria;

                return [[
                    'id' => 15824, 'headline' => 'Ship it', 'type' => 'task', 'status' => 4, 'projectId' => 125, 'projectName' => 'Releases',
                    'milestoneid' => 14209, 'milestoneHeadline' => 'Release Jan 11', 'authorFirstname' => 'Gloria', 'authorLastname' => 'F', 'authorId' => 21,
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
