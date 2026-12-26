<?php

namespace Unit\app\Domain\Blueprints\Controllers;

use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Blueprints\Controllers\EditCanvasItem;
use Leantime\Domain\Blueprints\Models\CanvasTemplate;
use Leantime\Domain\Blueprints\Services\Blueprints as BlueprintsService;
use Leantime\Domain\Blueprints\Services\TemplateRegistry;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Notifications\Models\Notification;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Unit\TestCase;

/**
 * Saving an item that is already on a board. The form sends its id as text, and loading the
 * item's comments right after the save only takes a number: the change was stored, but the
 * person got an error and the project never heard about it.
 */
class EditCanvasItemSaveTest extends TestCase
{
    public function test_saving_an_existing_item_reopens_it_and_notifies_its_project(): void
    {
        session(['userdata.id' => 1, 'userdata.name' => 'Author']);

        // IncomingRequest has its own method(), so stubs go through expects().
        $request = $this->createMock(IncomingRequest::class);
        $request->expects($this->any())->method('route')->willReturn('swot');
        $request->expects($this->any())->method('getRequestParams')->willReturn([
            'changeItem' => '1',
            'itemId' => '5',
            'box' => 'swot_strengths',
            'description' => 'Fast support',
        ]);

        $template = $this->createMock(CanvasTemplate::class);
        $template->method('getDatabaseType')->willReturn('swotcanvas');
        $template->method('getCommentModule')->willReturn('swotcanvasitem');
        $registry = $this->createMock(TemplateRegistry::class);
        $registry->method('get')->willReturn($template);

        $blueprints = $this->createMock(BlueprintsService::class);
        $blueprints->method('getCanvasItem')->willReturn(['id' => 5, 'canvasId' => 2, 'projectId' => 7]);
        $blueprints->expects($this->once())->method('updateCanvasItem');

        $comments = $this->createMock(CommentRepository::class);
        $comments->expects($this->once())->method('getComments')->with('swotcanvasitem', 5)->willReturn([]);

        $notified = [];
        $projects = $this->createMock(ProjectService::class);
        $projects->method('notifyProjectUsers')->willReturnCallback(function (Notification $notification) use (&$notified): void {
            $notified[] = $notification->projectId;
        });

        $language = $this->createMock(Language::class);
        $language->method('__')->willReturnArgument(0);

        $response = (new EditCanvasItem(
            $request,
            $this->createMock(Template::class),
            $language,
            $this->createMock(TicketService::class),
            $projects,
            $comments,
            $blueprints,
            $registry,
        ))->post('swot', '5');

        $this->assertStringEndsWith('/blueprints/swot/editCanvasItem/5', $response->headers->get('Location'));
        $this->assertSame([7], $notified);
    }
}
