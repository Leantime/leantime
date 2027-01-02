<?php

namespace Unit\app\Core\Mcp;

use Carbon\CarbonImmutable;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tool;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Domain\Comments\Services\Comments;
use Leantime\Domain\Comments\Tools\GetAllProjectCommentsTool;
use Leantime\Domain\Comments\Tools\GetCommentsTool;
use Leantime\Domain\Comments\Tools\PollCommentsTool;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas;
use Leantime\Domain\Goalcanvas\Tools\GetGoalTool;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Projects\Tools\GetAllProjectsTool;
use Leantime\Domain\Projects\Tools\GetProjectTool;
use Leantime\Domain\Search\Models\SearchResult;
use Leantime\Domain\Search\Providers\CommentsProvider;
use Leantime\Domain\Search\Services\Search;
use Leantime\Domain\Search\Tools\SearchTool;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Tools\GetTaskStatusSummaryTool;
use Leantime\Domain\Wiki\Models\Article;
use Leantime\Domain\Wiki\Services\Wiki;
use Leantime\Domain\Wiki\Tools\GetDocTool;
use Unit\TestCase;

/**
 * Something written on a Sunday evening in Los Angeles is stored as Monday in UTC. Every tool that
 * tells an assistant when it was written has to name the same moment, on the person's clock.
 */
final class ToolDatesInPersonTimezoneTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const STORED = '2026-12-14 01:46:00';

    private const SHOWN = '2026-12-13T17:46:00-08:00';

    protected function setUp(): void
    {
        parent::setUp();

        session(['usersettings.timezone' => 'America/Los_Angeles']);
        app()->forgetInstance(DateTimeHelper::class);
        // The Localization middleware registers the macros with the person's settings on each request.
        CarbonImmutable::mixin(new CarbonMacros('America/Los_Angeles', 'en-US', 'm/d/Y', 'h:i A'));
    }

    protected function tearDown(): void
    {
        app()->forgetInstance(DateTimeHelper::class);
        CarbonImmutable::mixin(new CarbonMacros('UTC', 'en-US', 'Y-m-d', 'H:i'));

        parent::tearDown();
    }

    public function test_get_comments(): void
    {
        $this->assertNamesThePersonsDay(new GetCommentsTool($this->comments()), ['module' => 'project', 'entityId' => 5]);
    }

    public function test_get_all_project_comments(): void
    {
        $this->assertNamesThePersonsDay(new GetAllProjectCommentsTool($this->comments()), ['projectId' => 5]);
    }

    public function test_poll_comments(): void
    {
        // The service returns UTC with a Z here, which API callers rely on.
        $comments = $this->make(Comments::class, [
            'pollComments' => fn () => [['date' => '2026-12-14T01:46:00Z'] + $this->comment()],
        ]);

        $this->assertNamesThePersonsDay(new PollCommentsTool($comments), []);
        $this->assertStringContainsString('Ana B', (string) (new PollCommentsTool($comments))->handle(new Request([]))->content());
    }

    public function test_search(): void
    {
        $search = $this->make(Search::class, [
            'getProviders' => fn () => ['comments' => $this->make(CommentsProvider::class, ['label' => 'Comments'])],
            'search' => fn () => [new SearchResult(type: 'comments', id: 7, title: 'Printer', modified: self::STORED)],
        ]);

        $this->assertNamesThePersonsDay(new SearchTool($search), ['term' => 'printer']);
    }

    public function test_get_doc(): void
    {
        $doc = new Article;
        $doc->id = 41;
        $doc->title = 'Plan';
        $doc->status = 'published';
        $doc->modified = self::STORED;

        $this->assertNamesThePersonsDay(
            new GetDocTool($this->make(Wiki::class, ['getArticle' => fn () => $doc])),
            ['id' => 41, 'projectId' => 5]
        );
    }

    public function test_get_goal(): void
    {
        $goals = $this->make(Goalcanvas::class, [
            'getGoalItem' => fn () => [
                'id' => 12, 'title' => 'Goal', 'description' => '', 'boardTitle' => 'Goals',
                'startValue' => 0, 'currentValue' => 0, 'endValue' => 2, 'metricType' => 'number',
                'status' => 'status_ontrack', 'startDate' => '', 'endDate' => '', 'authorFirstname' => 'A',
                'authorLastname' => 'B', 'created' => self::STORED, 'kpi' => 0, 'setting' => '',
            ],
            'getGoalMilestones' => fn () => ['milestones' => []],
        ]);

        $this->assertNamesThePersonsDay(new GetGoalTool($goals), ['goalId' => 12]);
    }

    public function test_last_update_of_one_project_and_of_all_projects(): void
    {
        $project = [
            'id' => 5, 'name' => 'Website', 'details' => '', 'clientName' => 'Print shop', 'type' => 'project',
            'state' => 0, 'start' => null, 'end' => null,
        ];
        $projects = $this->make(Projects::class, [
            'getProject' => fn () => $project,
            'getAll' => fn () => [$project],
            'getProjectProgress' => fn () => ['percent' => 10],
            'getUsersAssignedToProject' => fn () => [],
        ]);

        $this->assertNamesThePersonsDay(new GetProjectTool($projects, $this->comments()), ['projectId' => 5]);
        $this->assertNamesThePersonsDay(new GetAllProjectsTool($projects, $this->comments()), []);
    }

    public function test_status_summary_of_to_dos(): void
    {
        $task = ['id' => 5, 'headline' => 'Call the printer', 'type' => 'task', 'projectName' => 'Website'];
        $tickets = $this->make(Tickets::class, ['getStatusSummary' => fn () => [
            'countsByStatus' => [],
            'active' => [
                $task + ['dateToFinish' => self::STORED, 'modified' => self::STORED],
                $task + ['dateToFinish' => null, 'modified' => '0000-00-00 00:00:00'],
            ],
        ]]);
        $tool = new GetTaskStatusSummaryTool($tickets);

        $this->assertNamesThePersonsDay($tool, []);

        [$dated, $undated] = json_decode((string) $tool->handle(new Request([]))->content(), true)['active'];
        $this->assertSame([self::SHOWN, self::SHOWN], [$dated['dateToFinish'], $dated['modified']]);
        $this->assertSame([null, null], [$undated['dateToFinish'], $undated['modified']]);
    }

    public function test_a_missing_date_stays_empty(): void
    {
        $this->assertSame('', format(null)->isoDateTimeWithOffset());
        $this->assertSame('', format('0000-00-00 00:00:00')->isoDateTimeWithOffset());
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function assertNamesThePersonsDay(Tool $tool, array $arguments): void
    {
        $text = (string) $tool->handle(new Request($arguments))->content();

        $this->assertStringContainsString(self::SHOWN, $text);
        $this->assertStringNotContainsString('2026-12-14', $text, 'the stored UTC day is not shown next to it');
    }

    private function comments(): Comments
    {
        return $this->make(Comments::class, ['getComments' => fn () => [$this->comment()]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function comment(): array
    {
        return [
            'id' => 7, 'module' => 'project', 'moduleId' => 5, 'projectId' => 5, 'commentParent' => 0,
            'text' => 'We use the other printer.', 'date' => self::STORED, 'rawDate' => self::STORED,
            'userId' => 1, 'firstname' => 'Ana', 'lastname' => 'B', 'status' => 'green',
            'userModified' => self::STORED,
        ];
    }
}
