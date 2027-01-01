<?php

namespace Unit\app\Domain\Ideas\Services;

use Codeception\Test\Feature\Stub;
use Illuminate\Database\SQLiteConnection;
use Laravel\Mcp\Request;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Http\Responses\JsonRpcErrorResponse;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Blueprints\Repositories\Blueprints as BlueprintsRepository;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Ideas\Controllers\BoardDialog;
use Leantime\Domain\Ideas\Repositories\Ideas as IdeasRepository;
use Leantime\Domain\Ideas\Services\Ideas as IdeaService;
use Leantime\Domain\Ideas\Tools\CreateIdeaBoardTool;
use Leantime\Domain\Notifications\Services\BoardNotifier;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Two idea boards in one project can't get the same title, whoever makes or renames them: the
 * dialog, the API or an assistant. Boards that already share one stay as they are.
 */
final class IdeaBoardTitleTest extends TestCase
{
    use Stub;

    private const TAKEN = 'Board name already exists';

    private SQLiteConnection $connection;

    /** @var list<array{string, string}> */
    private array $notifications = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        $_POST = [];
        session(['currentProject' => 3, 'userdata.id' => 2]);

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->connection->statement('CREATE TABLE zp_user (id INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT)');
        $this->connection->statement('CREATE TABLE zp_canvas (id INTEGER PRIMARY KEY, title TEXT, author INTEGER, created TEXT, type TEXT, projectId INTEGER)');
        $board = fn (int $id, string $title, string $type = 'idea', int $project = 3): array => ['id' => $id, 'title' => $title, 'author' => 2, 'created' => '2026-12-01 10:00:00', 'type' => $type, 'projectId' => $project];
        $this->connection->table('zp_canvas')->insert([
            $board(10, 'Spring'),
            $board(11, 'Summer'),
            $board(12, 'Twin'),
            $board(13, 'Twin'),
            $board(14, 'A SWOT', 'swotcanvas'),
            $board(15, 'Elsewhere', 'idea', 4),
        ]);
    }

    protected function tearDown(): void
    {
        $_POST = [];

        parent::tearDown();
    }

    private function language(): Language
    {
        return $this->make(Language::class, ['__' => fn (string $key): string => $key === 'notification.board_exists' ? self::TAKEN : $key]);
    }

    private function service(): IdeaService
    {
        app()->instance(BoardNotifier::class, $this->createMock(BoardNotifier::class));
        app()->instance(BlueprintsRepository::class, $this->make(BlueprintsRepository::class));

        $service = new IdeaService(
            new IdeasRepository(
                $this->make(DbCore::class, ['getConnection' => fn (): SQLiteConnection => $this->connection]),
                $this->language(),
                $this->make(DatabaseHelper::class),
            ),
            $this->make(CommentRepository::class),
            $this->make(ProjectService::class, ['getProject' => fn (): array => ['id' => 3]]),
            $this->make(TicketService::class),
            $this->language(),
            $this->allModulesOn(),
        );
        $service->setPermissionService($this->make(PermissionService::class, ['authorize' => fn (): null => null, 'currentUserCan' => fn (): true => true]));

        return $service;
    }

    /**
     * Saves the board dialog: a new board without an id, a rename with one.
     */
    private function saveDialog(string $title, ?int $boardId = null): Response
    {
        app()->instance(IdeaService::class, $this->service());
        app()->instance(ProjectService::class, $this->createMock(ProjectService::class));

        $tpl = $this->createMock(Template::class);
        $tpl->method('displayPartial')->willReturnCallback(fn (string $template): Response => new Response($template));
        $tpl->method('setNotification')->willReturnCallback(function (string $message, string $type): void {
            $this->notifications[] = [$message, $type];
        });

        $_POST = [$boardId === null ? 'newCanvas' : 'editCanvas' => 'true', 'canvastitle' => $title];
        $this->notifications = [];

        return (new BoardDialog($this->createMock(IncomingRequest::class), $tpl, $this->language()))
            ->post($_POST + ($boardId === null ? [] : ['id' => (string) $boardId]));
    }

    private function refusal(callable $save): ValidationException
    {
        try {
            $save();
        } catch (ValidationException $e) {
            return $e;
        }

        $this->fail('The title was not refused.');
    }

    /**
     * @return list<string>
     */
    private function titles(): array
    {
        return $this->connection->table('zp_canvas')->orderBy('id')->pluck('title')->all();
    }

    public function test_a_new_title_is_saved(): void
    {
        $service = $this->service();

        $this->assertSame(16, $service->createBoard('Autumn', 3, 2));
        $this->assertSame(17, $service->createBoardFromDialog('Winter', 3, 2));
        $service->updateBoard(10, 'Early spring');

        $this->assertSame(['Early spring', 'Summer', 'Twin', 'Twin', 'A SWOT', 'Elsewhere', 'Autumn', 'Winter'], $this->titles());
    }

    public function test_the_title_of_another_board_is_refused(): void
    {
        $service = $this->service();
        $before = $this->titles();

        foreach ([
            fn (): int => $service->createBoard('Summer', 3, 2),
            fn (): int => $service->createBoardFromDialog('Summer', 3, 2),
            fn () => $service->updateBoard(10, 'Summer'),
        ] as $save) {
            $this->assertSame(self::TAKEN, $this->refusal($save)->getClientMessage());
        }

        $this->assertSame($before, $this->titles());
    }

    public function test_a_board_can_be_saved_unchanged(): void
    {
        $this->saveDialog('Spring', 10);

        $this->assertSame([['notification.board_edited', 'success']], $this->notifications);
    }

    public function test_boards_that_already_share_a_title_can_be_saved_unchanged(): void
    {
        $this->saveDialog('Twin', 12);
        $this->assertSame([['notification.board_edited', 'success']], $this->notifications);

        $this->saveDialog('Twin', 13);
        $this->assertSame([['notification.board_edited', 'success']], $this->notifications);
        $this->assertCount(2, array_keys($this->titles(), 'Twin', true));
    }

    public function test_only_idea_boards_of_the_same_project_count(): void
    {
        $service = $this->service();

        $this->assertGreaterThan(0, $service->createBoard('A SWOT', 3, 2));
        $this->assertGreaterThan(0, $service->createBoard('Elsewhere', 3, 2));
    }

    public function test_the_dialog_stays_open_and_says_why(): void
    {
        $new = $this->saveDialog('Summer');
        $this->assertSame('ideas.boardDialog', $new->getContent());
        $this->assertSame([[self::TAKEN, 'error']], $this->notifications);

        $renamed = $this->saveDialog('Summer', 10);
        $this->assertSame('ideas.boardDialog', $renamed->getContent());
        $this->assertSame([[self::TAKEN, 'error']], $this->notifications);
    }

    public function test_an_assistant_is_told_why(): void
    {
        $response = (new CreateIdeaBoardTool($this->service()))->handle(new Request(['projectId' => 3, 'title' => 'Summer']));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString(self::TAKEN, (string) $response->content());
    }

    public function test_the_api_is_told_why(): void
    {
        $refusal = $this->refusal(fn (): int => $this->service()->createBoard('Summer', 3, 2));
        $error = json_decode(JsonRpcErrorResponse::fromException($refusal, 1)->toResponse(null)->getContent(), true)['error'];

        $this->assertSame(['code' => -32602, 'message' => self::TAKEN, 'data' => ['title' => [self::TAKEN]]], $error);
    }
}
