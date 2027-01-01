<?php

namespace Unit\app\Domain\Blueprints\Controllers;

use Codeception\Test\Feature\Stub;
use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Blueprints\Controllers\BoardDialog;
use Leantime\Domain\Blueprints\Controllers\ShowCanvas;
use Leantime\Domain\Blueprints\Repositories\Blueprints as BlueprintsRepository;
use Leantime\Domain\Blueprints\Services\Blueprints as BlueprintsService;
use Leantime\Domain\Blueprints\Services\TemplateRegistry;
use Leantime\Domain\ContentTemplates\Services\ContentTemplateRegistry;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Saving the title of an existing board: a new title renames it, the title of another board is
 * refused, and saving without a change works.
 */
final class BoardTitleTest extends TestCase
{
    use Stub;

    private SQLiteConnection $connection;

    /** @var list<array{string, string}> */
    private array $notifications = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        session(['currentProject' => 3, 'userdata.id' => 2]);

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->connection->statement('CREATE TABLE zp_user (id INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT)');
        $this->connection->statement('CREATE TABLE zp_canvas (id INTEGER PRIMARY KEY, title TEXT, description TEXT, author INTEGER, created TEXT, modified TEXT, type TEXT, projectId INTEGER)');
        $board = fn (int $id, string $title, string $type = 'swotcanvas', int $project = 3): array => ['id' => $id, 'title' => $title, 'description' => 'Why we do this', 'author' => 2, 'created' => '2026-12-01 10:00:00', 'type' => $type, 'projectId' => $project];
        $this->connection->table('zp_canvas')->insert([
            $board(10, 'Spring'),
            $board(11, 'Summer'),
            $board(12, 'Twin'),
            $board(13, 'Twin'),
            $board(14, 'Lean one', 'leancanvas'),
            $board(15, 'Elsewhere', 'swotcanvas', 4),
        ]);
    }

    /**
     * Saves a board with the dialog's controller, or with the board page's own one.
     *
     * @param  class-string  $controller
     */
    private function save(string $controller, int $boardId, string $title): Response
    {
        $repository = $this->make(BlueprintsRepository::class, [
            'connection' => $this->connection,
            'dbHelper' => new DatabaseHelper($this->connection),
            'getCanvasItemsById' => fn (): array => [],
            'getAllCanvas' => fn () => $this->connection->table('zp_canvas')->where('projectId', 3)->where('type', 'swotcanvas')->get()->map(fn (object $row): array => (array) $row)->all(),
        ]);
        $language = $this->make(Language::class, ['__' => fn (string $key): string => $key]);
        $service = new BlueprintsService($repository, new TemplateRegistry, $language, new ContentTemplateRegistry, $this->allModulesOn());
        $service->setPermissionService($this->make(PermissionService::class, ['authorize' => fn (): null => null, 'currentUserCan' => fn (): true => true]));

        $input = ['editCanvas' => (string) $boardId, 'canvastitle' => $title];
        // IncomingRequest has its own method(), so stubs go through expects().
        $request = $this->createMock(IncomingRequest::class);
        $request->expects($this->any())->method('route')->willReturn('swot');
        $request->expects($this->any())->method('has')->willReturnCallback(fn (string $key): bool => isset($input[$key]));
        $request->expects($this->any())->method('input')->willReturnCallback(fn (string $key): ?string => $input[$key] ?? null);
        $request->expects($this->any())->method('getRequestParams')->willReturn($input);

        $tpl = $this->createMock(Template::class);
        $tpl->method('displayPartial')->willReturnCallback(fn (string $template): Response => new Response($template));
        $tpl->method('display')->willReturnCallback(fn (string $template): Response => new Response($template));
        $tpl->method('setNotification')->willReturnCallback(function (string $message, string $type): void {
            $this->notifications[] = [$message, $type];
        });

        $this->notifications = [];

        return app()->make($controller, [
            'request' => $request,
            'tpl' => $tpl,
            'language' => $language,
            'projectService' => $this->createMock(ProjectService::class),
            'blueprintsService' => $service,
            'blueprintsRepo' => $repository,
            'templateRegistry' => new TemplateRegistry,
        ])->post('swot', (string) $boardId);
    }

    private function title(int $boardId): string
    {
        return (string) $this->connection->table('zp_canvas')->where('id', $boardId)->value('title');
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function controllers(): array
    {
        return ['dialog' => [BoardDialog::class], 'board page' => [ShowCanvas::class]];
    }

    /**
     * @dataProvider controllers
     *
     * @param  class-string  $controller
     */
    public function test_a_new_title_renames_the_board_and_keeps_its_description(string $controller): void
    {
        $this->save($controller, 10, 'Autumn');

        $this->assertSame('Autumn', $this->title(10));
        $this->assertSame('Why we do this', $this->connection->table('zp_canvas')->where('id', 10)->value('description'));
        $this->assertSame([['notification.board_edited', 'success']], $this->notifications);
        $this->assertSame(6, $this->connection->table('zp_canvas')->count(), 'no board is added');
    }

    /**
     * @dataProvider controllers
     *
     * @param  class-string  $controller
     */
    public function test_the_title_of_another_board_is_refused(string $controller): void
    {
        $this->save($controller, 10, 'Summer');

        $this->assertSame('Spring', $this->title(10));
        $this->assertSame([['notification.board_exists', 'error']], $this->notifications);
    }

    /**
     * @dataProvider controllers
     *
     * @param  class-string  $controller
     */
    public function test_a_board_can_be_saved_unchanged(string $controller): void
    {
        $this->save($controller, 10, 'Spring');

        $this->assertSame('Spring', $this->title(10));
        $this->assertSame([['notification.board_edited', 'success']], $this->notifications);
    }

    /**
     * @dataProvider controllers
     *
     * @param  class-string  $controller
     */
    public function test_boards_that_already_share_a_title_can_be_saved_unchanged(string $controller): void
    {
        $this->save($controller, 12, 'Twin');

        $this->assertSame([['notification.board_edited', 'success']], $this->notifications);
    }

    public function test_only_boards_of_the_same_type_and_project_count(): void
    {
        $this->save(BoardDialog::class, 10, 'Lean one');
        $this->assertSame('Lean one', $this->title(10));

        $this->save(BoardDialog::class, 10, 'Elsewhere');
        $this->assertSame('Elsewhere', $this->title(10));
    }

    public function test_a_description_can_still_be_changed_and_emptied(): void
    {
        $repository = $this->make(BlueprintsRepository::class, ['connection' => $this->connection]);
        $description = fn () => $this->connection->table('zp_canvas')->where('id', 10)->value('description');

        $repository->updateCanvas(['id' => 10, 'title' => 'Spring', 'description' => 'New reason']);
        $this->assertSame('New reason', $description());

        // An emptied form field arrives as null.
        $repository->updateCanvas(['id' => 10, 'title' => 'Spring', 'description' => null]);
        $this->assertSame('', $description());
    }
}
