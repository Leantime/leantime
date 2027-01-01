<?php

declare(strict_types=1);

namespace Unit\app\Domain\Blueprints\Controllers;

use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Blueprints\Controllers\EditCanvasItem;
use Leantime\Domain\Blueprints\Models\CanvasTemplate;
use Leantime\Domain\Blueprints\Services\Blueprints as BlueprintsService;
use Leantime\Domain\Blueprints\Services\TemplateRegistry;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Logicmodelcanvas\Controllers\EditCanvasItem as EditLogicModelItem;
use Leantime\Domain\Logicmodelcanvas\Repositories\Logicmodelcanvas;
use Leantime\Domain\Notifications\Models\Notification;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Unit\TestCase;

/**
 * The link in the email and notification about a board item opens that item. It used to point at a
 * page that doesn't exist.
 */
final class BoardItemLinkTest extends TestCase
{
    /** @var list<string> */
    private array $links = [];

    private ProjectService $projects;

    private BlueprintsService $blueprints;

    private CommentRepository $comments;

    private Language $language;

    protected function setUp(): void
    {
        parent::setUp();
        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }
        session(['userdata.id' => 1, 'userdata.name' => 'Author']);

        $this->projects = $this->createMock(ProjectService::class);
        $this->projects->method('notifyProjectUsers')->willReturnCallback(function (Notification $notification): void {
            $this->links[] = $notification->url['url'];
        });
        $this->blueprints = $this->createMock(BlueprintsService::class);
        $this->blueprints->method('getCanvasItem')->willReturn(['id' => 5, 'canvasId' => 2, 'projectId' => 7]);
        $this->blueprints->method('createCanvasItem')->willReturn('5');
        $this->blueprints->method('getTranslatedBoxes')->willReturn(['a_box' => ['title' => 'A box']]);
        $this->comments = $this->createMock(CommentRepository::class);
        $this->comments->method('addComment')->willReturn('9');
        $this->language = $this->createMock(Language::class);
        $this->language->method('__')->willReturnArgument(0);
    }

    protected function tearDown(): void
    {
        unset($_POST['description']);

        parent::tearDown();
    }

    /** @return array<string, array{array<string, ?string>}> */
    public static function posts(): array
    {
        $fields = ['box' => 'a_box', 'status' => null, 'relates' => null, 'assumptions' => null, 'data' => null, 'conclusion' => null, 'milestoneId' => null];

        return [
            'a new item' => [['changeItem' => '1', 'itemId' => null, 'description' => 'Fast support'] + $fields],
            'a changed item' => [['changeItem' => '1', 'itemId' => '5', 'id' => '5', 'description' => 'Fast support'] + $fields],
            'a comment' => [['comment' => '1', 'id' => '5', 'text' => 'Nice', 'father' => '0']],
        ];
    }

    /**
     * @param  array<string, ?string>  $params
     *
     * @dataProvider posts
     */
    public function test_the_link_opens_the_item_of_a_blueprint(array $params): void
    {
        // IncomingRequest has its own method(), so stubs go through expects().
        $request = $this->createMock(IncomingRequest::class);
        $request->expects($this->any())->method('route')->willReturn('swot');
        $request->expects($this->any())->method('getRequestParams')->willReturn($params);
        $registry = $this->createMock(TemplateRegistry::class);
        $registry->method('get')->willReturn($this->createMock(CanvasTemplate::class));

        (new EditCanvasItem($request, $this->createMock(Template::class), $this->language, $this->createMock(TicketService::class), $this->projects, $this->comments, $this->blueprints, $registry))->post('swot');

        $this->assertSame([BASE_URL.'/dashboard/home#/blueprints/swot/editCanvasItem/5'], $this->links);
    }

    /**
     * @param  array<string, ?string>  $params
     *
     * @dataProvider posts
     */
    public function test_the_link_opens_the_item_of_a_logic_model(array $params): void
    {
        $_POST['description'] = $params['description'] ?? null;
        $board = $this->createMock(Logicmodelcanvas::class);
        $board->method('getCanvasTypes')->willReturn(['a_box' => ['title' => 'A box']]);
        foreach ([
            TicketService::class => $this->createMock(TicketService::class),
            ProjectService::class => $this->projects,
            CommentRepository::class => $this->comments,
            BlueprintsService::class => $this->blueprints,
            Logicmodelcanvas::class => $board,
        ] as $class => $instance) {
            app()->instance($class, $instance);
        }

        (new EditLogicModelItem($this->createMock(IncomingRequest::class), $this->createMock(Template::class), $this->language))->post($params);

        $this->assertSame([BASE_URL.'/dashboard/home#/logicmodelcanvas/editCanvasItem/5'], $this->links);
    }
}
