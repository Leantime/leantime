<?php

namespace Unit\app\Domain\Comments\Services;

use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language as LanguageCore;
use Leantime\Domain\Comments\Enums\CommentKind;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Comments\Services\Comments;
use Leantime\Domain\Notifications\Repositories\Reminders as ReminderRepository;
use Leantime\Domain\Notifications\Services\Notifications as NotificationService;
use Leantime\Domain\Notifications\Services\RecipientAccess;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Reactions\Services\Reactions as ReactionsService;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Services\Tickets as TicketsService;
use Unit\TestCase;

/**
 * A comment can be a question for one person: it is stored as one marked comment, that person is
 * told, and their reply marks it answered.
 */
final class CommentQuestionsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private SQLiteConnection $connection;

    /** @var array<int, array<string, mixed>> */
    private array $notices = [];

    /** @var array<int, string> */
    private array $order = [];

    protected function setUp(): void
    {
        parent::setUp();
        session(['userdata.id' => 5, 'userdata.name' => 'Sam']);
        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }
        if (! defined('CURRENT_URL')) {
            define('CURRENT_URL', 'http://localhost/tickets/showTicket/1');
        }

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->connection->statement('CREATE TABLE zp_user (id INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT, profileId TEXT, modified TEXT)');
        $this->connection->statement('CREATE TABLE zp_tickets (id INTEGER PRIMARY KEY, projectId INTEGER)');
        $this->connection->statement('CREATE TABLE zp_comment (id INTEGER PRIMARY KEY, module TEXT, moduleId INTEGER, text TEXT, date TEXT, userId INTEGER, commentParent INTEGER, status TEXT)');
        $this->connection->table('zp_user')->insert([['id' => 5, 'firstname' => 'Sam'], ['id' => 6, 'firstname' => 'Ada'], ['id' => 7, 'firstname' => 'Kim']]);
        $this->connection->table('zp_tickets')->insert([['id' => 1, 'projectId' => 9], ['id' => 2, 'projectId' => 9]]);

        $this->app->instance(ProjectService::class, $this->make(ProjectService::class, [
            'notifyProjectUsers' => function (): void {
                $this->order[] = 'project';
            },
            'getProject' => fn ($id) => (int) $id === 9 ? ['id' => 9, 'name' => 'Site'] : false,
            'getUsersWithAccessToProject' => fn (int $id) => $id !== 9 ? [] : [
                ['id' => 5, 'firstname' => 'Sam', 'lastname' => 'Rivera', 'status' => 'a', 'role' => '20'],
                ['id' => 6, 'firstname' => 'Ada', 'lastname' => '<Park>', 'status' => 'A', 'role' => '20'],
                ['id' => 7, 'firstname' => 'Kim', 'lastname' => 'Lee', 'status' => 'a', 'role' => '20'],
                ['id' => 8, 'firstname' => 'Old', 'lastname' => 'Account', 'status' => 'i', 'role' => '20'],
                ['id' => 10, 'firstname' => 'Read', 'lastname' => 'Only', 'status' => 'a', 'role' => '20', 'projectRole' => '5'],
            ],
        ]));
        $this->app->instance(TicketsService::class, $this->make(TicketsService::class, [
            'getTicket' => fn ($id) => match ((int) $id) {
                1 => new TicketModel(['id' => 1, 'projectId' => 9, 'type' => 'task', 'headline' => 'Print the poster']),
                2 => new TicketModel(['id' => 2, 'projectId' => 9, 'type' => 'milestone', 'headline' => 'Spring fair']),
                default => false,
            },
        ]));
        $this->app->instance(RecipientAccess::class, new RecipientAccess(
            $this->make(ReminderRepository::class, ['userRole' => fn () => '20', 'projectRole' => fn (int $userId) => $userId === 10 ? '5' : '']),
            $this->make(PermissionService::class, ['roleHasPermission' => fn (string $role, string $key) => $key === 'comments.create' && $role !== 'readonly']),
        ));
        $this->app->instance(NotificationService::class, $this->make(NotificationService::class, [
            'notifyQuestion' => function (int $userId, int $authorId, string $question, string $itemName, int $commentId, string $url, int $projectId): void {
                $this->order[] = 'question';
                $this->notices[] = compact('userId', 'authorId', 'question', 'itemName', 'commentId', 'url', 'projectId');
            },
        ]));
    }

    private function service(): Comments
    {
        $service = new Comments(
            new CommentRepository($this->make(DbCore::class, ['getConnection' => fn () => $this->connection])),
            $this->app->make(ProjectService::class),
            $this->make(LanguageCore::class, ['__' => fn ($key) => $key]),
            $this->make(ReactionsService::class, []),
        );
        $service->setPermissionService($this->make(PermissionService::class, ['authorize' => fn () => null, 'currentUserCan' => fn () => true]));

        return $service;
    }

    private function stored(int $id): object
    {
        return $this->connection->table('zp_comment')->where('id', $id)->first();
    }

    public function test_a_question_is_a_marked_comment_that_names_the_person_and_tells_them(): void
    {
        $id = $this->service()->addComment(['text' => '<p>Color &amp; size?</p><p>Or grey?</p>', 'questionFor' => '6'], 'ticket', 1);

        $this->assertSame('question', $this->stored($id)->status);
        $this->assertSame(
            '<p><strong>label.decision_question</strong> Color &amp; size?</p><p>Or grey?</p>'
            .'<p><strong>label.question_for</strong> <a class="userMention" data-tagged-user-id="6">@Ada &lt;Park&gt;</a></p>',
            $this->stored($id)->text
        );
        $this->assertCount(1, $this->notices);
        $this->assertSame([6, 5, 'Print the poster', $id, 9], array_map(fn ($key) => $this->notices[0][$key], ['userId', 'authorId', 'itemName', 'commentId', 'projectId']));
        $this->assertSame('Color & size? Or grey?', $this->notices[0]['question'], 'plain text on one line');
        $this->assertSame(['question', 'project'], $this->order, 'first the person asked, so the general notice skips their mention');
    }

    public function test_a_question_on_a_milestone_links_to_the_milestone(): void
    {
        $this->service()->addComment(['text' => 'Which date?', 'questionFor' => 6], 'ticket', 2);

        $this->assertStringContainsString('/#/tickets/editMilestone/2', $this->notices[0]['url']);
    }

    public function test_only_a_reply_from_the_person_asked_answers_it(): void
    {
        $service = $this->service();
        $id = $service->addComment(['text' => '<p>Ask <a class="userMention" data-tagged-user-id="7">@Kim</a> too?</p>', 'questionFor' => 6], 'ticket', 1);

        foreach ([5, 7] as $someoneElse) {
            session(['userdata.id' => $someoneElse]);
            $service->addComment(['text' => 'Hm', 'father' => $id], 'ticket', 1);
            $this->assertSame('question', $this->stored($id)->status, 'mentioned in the question is not asked');
        }

        session(['userdata.id' => 6]);
        $service->addComment(['text' => 'In color', 'father' => $id], 'ticket', 1);
        $this->assertSame('answered', $this->stored($id)->status);
    }

    public function test_a_reply_leaves_other_kinds_alone(): void
    {
        $service = $this->service();
        $id = $service->logDecision('ticket', 1, 'Which?', ['A'], 'A');
        $service->addComment(['text' => 'Good', 'father' => $id], 'ticket', 1);

        $this->assertSame('decision', $this->stored($id)->status);
    }

    public function test_an_ordinary_comment_stays_one(): void
    {
        $id = $this->service()->addComment(['text' => '<p>Hi</p>', 'questionFor' => ''], 'ticket', 1);

        $this->assertSame(['<p>Hi</p>', ''], [$this->stored($id)->text, $this->stored($id)->status]);
        $this->assertSame([], $this->notices);
    }

    /**
     * @dataProvider cantBeAsked
     */
    public function test_a_question_is_for_another_active_person_in_the_project(mixed $person): void
    {
        try {
            $this->service()->addComment(['text' => 'Q?', 'questionFor' => $person], 'ticket', 1);
            $this->fail('Expected a validation error');
        } catch (ValidationException) {
            $this->assertSame(0, $this->connection->table('zp_comment')->count(), 'nothing stored');
            $this->assertSame([], $this->notices);
        }
    }

    /** @return array<string, array{mixed}> */
    public static function cantBeAsked(): array
    {
        return ['oneself' => [5], 'inactive' => [8], 'read only here' => [10], 'no access' => [99], 'not a number' => ['6.5'], 'a flag' => [true], 'a list' => [[6]]];
    }

    public function test_a_reply_cant_be_a_question(): void
    {
        $id = $this->service()->addComment(['text' => 'Hi'], 'ticket', 1);

        $this->expectException(ValidationException::class);
        $this->service()->addComment(['text' => 'Q?', 'father' => $id, 'questionFor' => 6], 'ticket', 1);
    }

    public function test_a_project_takes_no_questions(): void
    {
        $this->expectException(ValidationException::class);
        $this->service()->addComment(['text' => 'Q?', 'questionFor' => 6], 'project', 9);
    }

    public function test_callers_cant_set_the_pill_without_asking_someone(): void
    {
        foreach (['question', 'answered'] as $status) {
            try {
                $this->service()->addComment(['text' => 'Q?', 'status' => $status], 'ticket', 1);
                $this->fail('Expected a validation error');
            } catch (ValidationException) {
                $this->assertSame(0, $this->connection->table('zp_comment')->count());
            }
        }
    }

    public function test_an_edited_question_keeps_the_person_asked(): void
    {
        $service = $this->service();
        $id = $service->addComment(['text' => '<p>Color?</p>', 'questionFor' => 6], 'ticket', 1);
        $asked = '<p><strong>label.question_for</strong> <a class="userMention" data-tagged-user-id="6">@Ada &lt;Park&gt;</a></p>';

        $service->editComment(['text' => 'Color or grey?'], $id);
        $this->assertStringContainsString('Color or grey?', $this->stored($id)->text);
        $this->assertStringEndsWith($asked, $this->stored($id)->text, 'removed: put back');

        $editorHtml = '<p>Color!</p><p><strong>For:</strong> <a data-tagged-user-id="6" class="tiptap-mention">@Ada</a> </p>';
        $service->editComment(['text' => $editorHtml], $id);
        $this->assertSame($editorHtml, $this->stored($id)->text, 'still there: stored as sent');

        $service->editComment(['text' => str_replace(['"6"', '@Ada'], ['"7"', '@Kim'], $editorHtml)], $id);
        $this->assertSame($editorHtml, $this->stored($id)->text, 'changed to someone else: one line, the person asked');

        $body = '<p><strong>Note:</strong> <a class="userMention" data-tagged-user-id="7">@Kim</a></p>';
        $service->editComment(['text' => $body], $id);
        $this->assertSame($body.'<p><strong>For:</strong> <a data-tagged-user-id="6" class="tiptap-mention">@Ada</a> </p>', $this->stored($id)->text, 'a mention in the question stays');

        session(['userdata.id' => 6]);
        $service->addComment(['text' => 'Color', 'father' => $id], 'ticket', 1);
        $this->assertSame('answered', $this->stored($id)->status, 'the first person asked still answers it');
    }

    public function test_a_question_is_never_a_projects_status(): void
    {
        $update = ['id' => 1, 'status' => 'green'];

        $this->assertSame($update, CommentKind::latestStatusUpdate([['id' => 3, 'status' => 'question'], ['id' => 2, 'status' => 'answered'], $update]));
    }
}
