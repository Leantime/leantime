<?php

namespace Unit\app\Domain\Logicmodelcanvas\Controllers;

use Codeception\Test\Feature\Stub;
use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Blueprints\Repositories\Blueprints as BlueprintsRepository;
use Leantime\Domain\Blueprints\Services\Blueprints as BlueprintsService;
use Leantime\Domain\Blueprints\Services\TemplateRegistry;
use Leantime\Domain\ContentTemplates\Services\ContentTemplateRegistry;
use Leantime\Domain\Logicmodelcanvas\Controllers\BoardDialog;
use Leantime\Domain\Logicmodelcanvas\Controllers\ShowCanvas;
use Leantime\Domain\Logicmodelcanvas\Repositories\Logicmodelcanvas as LogicmodelcanvasRepository;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Saving the title of an existing Logic Model board: a new title renames it, the title of another
 * board is refused, and saving without a change works.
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

        $_POST = [];
        session(['currentProject' => 3, 'userdata.id' => 2]);

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->connection->statement('CREATE TABLE zp_user (id INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT)');
        $this->connection->statement('CREATE TABLE zp_canvas (id INTEGER PRIMARY KEY, title TEXT, description TEXT, author INTEGER, created TEXT, modified TEXT, type TEXT, projectId INTEGER)');
        $board = fn (int $id, string $title): array => ['id' => $id, 'title' => $title, 'description' => 'Why we do this', 'author' => 2, 'created' => '2026-12-01 10:00:00', 'type' => 'logicmodelcanvas', 'projectId' => 3];
        $this->connection->table('zp_canvas')->insert([$board(10, 'Spring'), $board(11, 'Summer'), $board(12, 'Twin'), $board(13, 'Twin')]);
    }

    protected function tearDown(): void
    {
        $_POST = [];

        parent::tearDown();
    }

    /**
     * Saves a board with the dialog's controller, or with the board page's own one.
     *
     * @param  class-string  $controller
     */
    private function save(string $controller, int $boardId, string $title): void
    {
        $database = ['connection' => $this->connection, 'dbHelper' => new DatabaseHelper($this->connection)];
        $language = $this->make(Language::class, ['__' => fn (string $key): string => $key]);
        $service = new BlueprintsService($this->make(BlueprintsRepository::class, $database + ['getCanvasItemsById' => fn (): array => []]), new TemplateRegistry, $language, new ContentTemplateRegistry, $this->allModulesOn());
        $service->setPermissionService($this->make(PermissionService::class, ['authorize' => fn (): null => null, 'currentUserCan' => fn (): true => true]));

        app()->instance(BlueprintsService::class, $service);
        app()->instance(ProjectService::class, $this->createMock(ProjectService::class));
        app()->instance(LogicmodelcanvasRepository::class, $this->make(LogicmodelcanvasRepository::class, $database + [
            // The board page reads its labels from here.
            'getCanvasTypes' => fn (): array => [],
            'getStatusLabels' => fn (): array => [],
            'getRelatesLabels' => fn (): array => [],
            'getDataLabels' => fn (): array => [],
            'getDisclaimer' => fn (): string => '',
            'getAllCanvas' => fn () => $this->connection->table('zp_canvas')->get()->map(fn (object $row): array => (array) $row)->all(),
        ]));

        $tpl = $this->createMock(Template::class);
        $tpl->method('displayPartial')->willReturnCallback(fn (string $template): Response => new Response($template));
        $tpl->method('display')->willReturnCallback(fn (string $template): Response => new Response($template));
        $tpl->method('setNotification')->willReturnCallback(function (string $message, string $type): void {
            $this->notifications[] = [$message, $type];
        });

        $this->notifications = [];
        $_POST = ['editCanvas' => (string) $boardId, 'canvastitle' => $title];

        (new $controller($this->createMock(IncomingRequest::class), $tpl, $language))->post($_POST + ['id' => (string) $boardId]);
    }

    /**
     * @return list<string>
     */
    private function titles(): array
    {
        return $this->connection->table('zp_canvas')->orderBy('id')->pluck('title')->all();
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

        $this->assertSame(['Autumn', 'Summer', 'Twin', 'Twin'], $this->titles());
        $this->assertSame('Why we do this', $this->connection->table('zp_canvas')->where('id', 10)->value('description'));
        $this->assertSame([['notification.board_edited', 'success']], $this->notifications);
    }

    /**
     * @dataProvider controllers
     *
     * @param  class-string  $controller
     */
    public function test_the_title_of_another_board_is_refused(string $controller): void
    {
        $this->save($controller, 10, 'Summer');

        $this->assertSame(['Spring', 'Summer', 'Twin', 'Twin'], $this->titles());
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
        $this->assertSame([['notification.board_edited', 'success']], $this->notifications);

        // Also when another board already has the same title.
        $this->save($controller, 12, 'Twin');
        $this->assertSame([['notification.board_edited', 'success']], $this->notifications);
    }
}
