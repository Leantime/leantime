<?php

namespace Unit\app\Domain\Ideas\Controllers;

use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Ideas\Controllers\BoardDialog;
use Leantime\Domain\Ideas\Services\Ideas as IdeaService;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Ideas shows the board in the session key "currentIdeaCanvas". A board created in the dialog has to
 * be the one it shows next.
 */
final class BoardDialogTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $assigned = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        $_POST = [];
        $this->assigned = [];
        session(['currentProject' => 3, 'userdata.id' => 2, 'currentIdeaCanvas' => 42]);
    }

    protected function tearDown(): void
    {
        $_POST = [];

        parent::tearDown();
    }

    private function controller(): BoardDialog
    {
        $ideaService = $this->createMock(IdeaService::class);
        $ideaService->method('createBoardFromDialog')->willReturn(43);
        $ideaService->method('getBoardTitle')->willReturn('Spring ideas');
        app()->instance(IdeaService::class, $ideaService);
        app()->instance(ProjectService::class, $this->createMock(ProjectService::class));

        $tpl = $this->createMock(Template::class);
        $tpl->method('displayPartial')->willReturnCallback(fn (string $template): Response => new Response($template));
        $tpl->method('assign')->willReturnCallback(function (string $name, mixed $value): void {
            $this->assigned[$name] = $value;
        });

        return new BoardDialog($this->createMock(IncomingRequest::class), $tpl, $this->createMock(Language::class));
    }

    public function test_ideas_opens_on_a_new_board(): void
    {
        $_POST = ['newCanvas' => 'true', 'canvastitle' => 'Spring ideas'];

        $response = $this->controller()->post($_POST);

        $this->assertSame(43, session('currentIdeaCanvas'));
        $this->assertSame(BASE_URL.'/ideas/boardDialog/43?created=1', $response->headers->get('Location'));
    }

    public function test_the_answer_after_creating_says_that_the_board_is_new(): void
    {
        $this->controller()->get(['id' => '43', 'created' => '1']);
        $this->assertTrue($this->assigned['justCreated']);

        $this->controller()->get(['id' => '43']);
        $this->assertFalse($this->assigned['justCreated']);
    }

    public function test_opening_the_dialog_of_a_board_does_not_switch_boards(): void
    {
        $this->controller()->get(['id' => '43']);

        $this->assertSame(42, session('currentIdeaCanvas'));
    }

    public function test_no_title_creates_nothing(): void
    {
        $_POST = ['newCanvas' => 'true', 'canvastitle' => ''];

        $this->controller()->post($_POST);

        $this->assertSame(42, session('currentIdeaCanvas'));
    }
}
