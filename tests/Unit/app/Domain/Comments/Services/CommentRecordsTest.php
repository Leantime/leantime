<?php

namespace Unit\app\Domain\Comments\Services;

use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language as LanguageCore;
use Leantime\Domain\Comments\Enums\CommentKind;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Comments\Services\Comments;
use Leantime\Domain\Projects\Events\ProjectStatusUpdatePosted;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Reactions\Services\Reactions as ReactionsService;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Services\Tickets as TicketsService;
use Unit\TestCase;

/**
 * Decisions and summaries are recorded as marked comments (CommentKind), read back as a project's
 * decision log, and shown in the project feed, but kept out of the project's status (its colour
 * and latest update).
 */
final class CommentRecordsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<int, array<string, mixed>> */
    private array $stored = [];

    protected function setUp(): void
    {
        parent::setUp();
        session(['userdata.id' => 5, 'userdata.name' => 'Gloria']);
        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        // The comment service loads the entity through the container.
        $this->app->instance(ProjectService::class, $this->make(ProjectService::class, [
            'notifyProjectUsers' => fn (): null => null,
            'getProject' => fn ($id): array|bool => (int) $id === 9 ? ['id' => 9, 'name' => 'Site'] : false,
        ]));
        $this->app->instance(TicketsService::class, $this->make(TicketsService::class, [
            'getTicket' => fn ($id): TicketModel|bool => (int) $id === 1
                ? new TicketModel(['id' => 1, 'projectId' => 9, 'type' => 'task', 'headline' => 'Pick a host'])
                : false,
        ]));
    }

    private function service(?PermissionService $permissions = null, ?CommentRepository $repo = null): Comments
    {
        $service = new Comments(
            $repo ?? $this->make(CommentRepository::class, [
                'resolveModuleProjectId' => fn (): int => 9,
                'addComment' => function (array $mapper, string $module): string {
                    $this->stored[] = $mapper + ['module' => $module];

                    return (string) (600 + count($this->stored));
                },
            ]),
            $this->app->make(ProjectService::class),
            $this->make(LanguageCore::class, ['__' => fn ($key) => $key]),
            $this->make(ReactionsService::class, []),
        );
        $service->setPermissionService($permissions ?? $this->make(PermissionService::class, [
            'authorize' => fn (): null => null,
            'currentUserCan' => fn (): bool => true,
        ]));

        return $service;
    }

    public function test_a_decision_is_one_marked_comment_with_its_options(): void
    {
        $this->assertSame(601, $this->service()->logDecision('ticket', 1, 'Which host?', ['Fly.io: cheaper', '<b>Render</b>: simpler', ' '], 'Render', 'Less to run'), 'the new comment\'s id');

        $this->assertCount(1, $this->stored);
        $comment = $this->stored[0];
        $this->assertSame('decision', $comment['status']);
        $this->assertSame('ticket', $comment['module']);
        $this->assertSame(1, $comment['moduleId']);
        $this->assertStringContainsString('<li>Fly.io: cheaper</li><li>&lt;b&gt;Render&lt;/b&gt;: simpler</li></ul>', $comment['text'], 'options listed, escaped, blanks dropped');
        $this->assertStringContainsString('label.decision_chosen</strong> Render', $comment['text']);
        $this->assertStringContainsString('label.decision_reason</strong> Less to run', $comment['text']);
    }

    public function test_a_decision_needs_its_parts_and_a_to_do_or_project(): void
    {
        $cases = [
            ['idea', 1, 'Q', ['A'], 'A'],
            ['ticket', 1, ' ', ['A'], 'A'],
            ['ticket', 1, 'Q', [], 'A'],
            ['ticket', 1, 'Q', array_fill(0, 11, 'x'), 'x'],
            ['ticket', 1, 'Q', ['A'], ''],
        ];
        foreach ($cases as [$module, $id, $question, $options, $chosen]) {
            try {
                $this->service()->logDecision($module, $id, $question, $options, $chosen);
                $this->fail('Expected a validation error');
            } catch (ValidationException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame([], $this->stored);
    }

    public function test_a_summary_is_a_marked_comment_and_a_project_record_is_not_a_status_update(): void
    {
        $posted = [];
        \Illuminate\Support\Facades\Event::listen(ProjectStatusUpdatePosted::class, function ($event) use (&$posted): void {
            $posted[] = $event;
        });

        $this->assertSame(601, $this->service()->logWorkSummary('project', 9, "Moved the docs.\nLive at /docs.\n\n- Redirects\n- Search", 40));
        $this->assertSame(602, $this->service()->logDecision('project', 9, 'Ship on Monday?', ['Yes', 'No'], 'Yes'));

        $this->assertSame(['summary', 'decision'], array_column($this->stored, 'status'));
        $this->assertStringContainsString('Moved the docs.<br>Live at /docs.', $this->stored[0]['text']);
        $this->assertStringContainsString('<li>Redirects</li>', $this->stored[0]['text'], 'lists are kept, like in any comment');
        $this->service()->logWorkSummary('project', 9, "Removed the <br> after each line.\nTests pass.");
        $this->assertStringContainsString('Removed the &lt;br&gt; after each line.<br>Tests pass.', $this->stored[2]['text'], 'a typed tag stays text');
        $this->assertStringContainsString('label.work_summary_minutes', $this->stored[0]['text']);
        $this->assertSame([], $posted, 'decisions and summaries on a project are not status updates');

        $this->expectException(ValidationException::class);
        $this->service()->logWorkSummary('ticket', 1, 'Done', -5);
    }

    public function test_the_decision_log_reads_decisions_as_text_with_links(): void
    {
        $asked = null;
        $repo = $this->make(CommentRepository::class, [
            'getRecordComments' => function (int $projectId, array $kinds, ?string $from, ?string $until, int $limit) use (&$asked): array {
                $asked = [$projectId, $kinds, $from, $until, $limit];

                return [
                    ['id' => 7, 'module' => 'ticket', 'moduleId' => 1, 'date' => '2026-12-10 10:00:00', 'firstname' => 'Gloria', 'lastname' => 'F',
                        'entityHeadline' => 'Pick a host', 'entityType' => 'task', 'text' => '<p><strong>Question:</strong> Which host?</p><p><strong>Options:</strong></p><ul><li>Fly.io</li><li>Render</li></ul><p><strong>Picked:</strong> Render</p>'],
                    ['id' => 8, 'module' => 'ticket', 'moduleId' => 50, 'date' => '2026-12-10 09:00:00', 'firstname' => 'Gloria', 'lastname' => 'F',
                        'entityHeadline' => 'Launch', 'entityType' => 'milestone', 'text' => '<p>Go</p>'],
                    ['id' => 6, 'module' => 'project', 'moduleId' => 9, 'date' => '2026-12-09 10:00:00', 'firstname' => 'Marcel', 'lastname' => '',
                        'entityHeadline' => null, 'text' => '<p>Ship &amp; tell</p>'],
                ];
            },
        ]);

        $log = $this->service(null, $repo)->getDecisionLog(9, null, null, 500);

        $this->assertSame([9, ['decision'], null, null, 200], $asked, 'only decisions, limit capped');
        $this->assertSame("Question: Which host?\nOptions:\n- Fly.io\n- Render\nPicked: Render", $log[0]['text']);
        $this->assertSame(BASE_URL.'/#/tickets/showTicket/1', $log[0]['link'], 'to-dos open as a dialog over the app');
        $this->assertSame('Gloria F', $log[0]['author']);
        $this->assertSame(dtHelper()->parseDbDateTime('2026-12-10 10:00:00')->setToUserTimezone()->toIso8601String(), $log[0]['date'], 'the date is in the caller\'s timezone, with its offset');
        $this->assertSame(BASE_URL.'/#/tickets/editMilestone/50', $log[1]['link'], 'milestones open the milestone dialog');
        $this->assertSame(BASE_URL.'/projects/showProject/9', $log[2]['link']);
        $this->assertSame('Ship & tell', $log[2]['text']);
    }

    public function test_date_only_bounds_cover_whole_days(): void
    {
        $asked = null;
        $repo = $this->make(CommentRepository::class, [
            'getRecordComments' => function (int $projectId, array $kinds, ?string $from, ?string $until) use (&$asked): array {
                $asked = [$from, $until];

                return [];
            },
        ]);

        $this->service(null, $repo)->getDecisionLog(9, '2026-12-01', '2026-12-01');

        [$from, $until] = $asked;
        $this->assertSame(86399, strtotime($until) - strtotime($from), 'from the start to the end of that day');
        $midnight = \Carbon\CarbonImmutable::parse($from, 'UTC')->setTimezone(dtHelper()->userNow()->getTimezone());
        $this->assertSame('2026-12-01 00:00:00', $midnight->format('Y-m-d H:i:s'), 'the day starts at midnight in the person\'s timezone');

        $this->service(null, $repo)->getDecisionLog(9, '2026-12-01 14:30');
        $this->assertNotSame($from, $asked[0], 'a given time is kept');

        // The same day in the person's own date format (en-US m/d/Y here) is a whole day too.
        session(['usersettings.date_format' => 'm/d/Y']);
        app()->forgetInstance(\Leantime\Core\Support\DateTimeHelper::class);
        try {
            $this->service(null, $repo)->getDecisionLog(9, '12/01/2026', '12/01/2026');
        } finally {
            session()->forget('usersettings.date_format');
            app()->forgetInstance(\Leantime\Core\Support\DateTimeHelper::class);
        }
        $this->assertSame([$from, $until], $asked, 'a same-day range in the user\'s format covers the whole day');

        foreach (['not a date', '2026-02-30'] as $impossible) {
            try {
                $this->service(null, $repo)->getDecisionLog(9, $impossible);
                $this->fail("Expected {$impossible} to be refused, not read as another day");
            } catch (ValidationException $e) {
                $this->assertSame('from must be a date, for example 2026-12-01.', $e->getMessage());
            }
        }
    }

    public function test_report_status_updates_leave_out_records(): void
    {
        $connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $connection->statement('CREATE TABLE zp_user (id INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT, profileId TEXT)');
        $connection->statement('CREATE TABLE zp_comment (id INTEGER PRIMARY KEY, module TEXT, moduleId INTEGER, text TEXT, date TEXT, userId INTEGER, commentParent INTEGER, status TEXT)');
        $connection->table('zp_user')->insert(['id' => 5, 'firstname' => 'Gloria', 'lastname' => 'F']);
        $connection->table('zp_comment')->insert([
            ['id' => 1, 'module' => 'project', 'moduleId' => 9, 'text' => 'On track', 'date' => '2026-12-01 10:00:00', 'userId' => 5, 'commentParent' => 0, 'status' => 'green'],
            ['id' => 2, 'module' => 'project', 'moduleId' => 9, 'text' => 'Decided', 'date' => '2026-12-05 10:00:00', 'userId' => 5, 'commentParent' => 0, 'status' => 'decision'],
            ['id' => 3, 'module' => 'project', 'moduleId' => 9, 'text' => 'Done', 'date' => '2026-12-06 10:00:00', 'userId' => 5, 'commentParent' => 0, 'status' => 'summary'],
        ]);
        $engine = new \Leantime\Domain\Reports\Repositories\ReportEngine(
            $this->make(DbCore::class, ['getConnection' => fn (): SQLiteConnection => $connection]),
            new \Leantime\Core\Db\DatabaseHelper($connection),
        );

        $latest = $engine->getLatestStatusUpdateForProjects([9]);

        $this->assertSame('green', $latest[9]->status, 'the latest real update sets the status pill');
        $this->assertSame('On track', $latest[9]->text);
    }

    public function test_the_decision_log_is_refused_without_access(): void
    {
        $denying = $this->make(PermissionService::class, [
            'authorize' => function (): never {
                throw new AuthorizationException;
            },
            'currentUserCan' => fn (): bool => false,
        ]);

        $this->expectException(AuthorizationException::class);
        $this->service($denying)->getDecisionLog(9);
    }

    public function test_the_project_feed_shows_records_and_the_log_finds_them(): void
    {
        $connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $connection->statement('CREATE TABLE zp_user (id INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT, profileId TEXT, modified TEXT)');
        $connection->statement('CREATE TABLE zp_tickets (id INTEGER PRIMARY KEY, projectId INTEGER, headline TEXT, type TEXT)');
        $connection->statement('CREATE TABLE zp_comment (id INTEGER PRIMARY KEY, module TEXT, moduleId INTEGER, text TEXT, date TEXT, userId INTEGER, commentParent INTEGER, status TEXT)');
        $connection->table('zp_user')->insert(['id' => 5, 'firstname' => 'Gloria', 'lastname' => 'F']);
        $connection->table('zp_tickets')->insert([['id' => 1, 'projectId' => 9, 'headline' => 'Pick a host', 'type' => 'task'], ['id' => 2, 'projectId' => 8, 'headline' => 'Other', 'type' => 'task']]);
        $row = fn (int $id, string $module, int $moduleId, ?string $status, string $date): array => [
            'id' => $id, 'module' => $module, 'moduleId' => $moduleId, 'text' => "c{$id}", 'date' => $date, 'userId' => 5, 'commentParent' => 0, 'status' => $status,
        ];
        $connection->table('zp_comment')->insert([
            $row(1, 'project', 9, 'green', '2026-12-01 10:00:00'),
            $row(2, 'project', 9, null, '2026-12-02 10:00:00'),
            $row(3, 'project', 9, 'decision', '2026-12-03 10:00:00'),
            $row(4, 'ticket', 1, 'decision', '2026-12-04 10:00:00'),
            $row(5, 'ticket', 2, 'decision', '2026-12-05 10:00:00'),
            $row(6, 'ticket', 1, 'summary', '2026-12-06 10:00:00'),
        ]);
        $repo = new CommentRepository($this->make(DbCore::class, ['getConnection' => fn (): SQLiteConnection => $connection]));

        $feed = $repo->getComments('project', 9);
        $this->assertSame([3, 2, 1], array_map(intval(...), array_column($feed, 'id')), 'the feed shows the decision with the updates (Marcel, d2)');
        $this->assertSame([3, 2, 1], array_map(intval(...), array_column($repo->getCommentsBetween('project', 9, '2026-12-01 00:00:00', '2026-12-31 00:00:00'), 'id')), 'same in a period');
        $this->assertSame(2, (int) CommentKind::latestStatusUpdate($feed)['id'], 'the latest status update skips the decision');
        $this->assertSame([4, 3], array_map(intval(...), array_column($repo->getRecordComments(9, ['decision'], null, null, 10), 'id')), 'the project and its to-dos, not another project');
        $this->assertSame('Pick a host', $repo->getRecordComments(9, ['decision'], '2026-12-04 00:00:00', null, 10)[0]['entityHeadline']);
        $this->assertSame([6, 4], array_map(intval(...), array_column($repo->getComments('ticket', 1), 'id')), 'to-do comments keep their records');
    }
}
