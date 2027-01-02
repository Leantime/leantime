<?php

namespace Unit\app\Domain\Tickets\Templates;

use Illuminate\Container\EntryNotFoundException;
use Illuminate\Contracts\Auth\Access\Gate;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\Template;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Comments\Services\Comments as CommentService;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Tickets\Controllers\EditMilestone;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/** The top of the milestone window has the milestone's color and shows how much of it is done. */
final class MilestoneColorAndProgressTest extends TestCase
{
    private bool $canEdit = true;

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        session(['userdata.id' => 2, 'currentProject' => 4]);

        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturnCallback(fn (): bool => $this->canEdit);
        app()->instance(PermissionService::class, $permissions);

        $gate = $this->createStub(Gate::class);
        $gate->method('check')->willReturnCallback(fn (): bool => $this->canEdit);
        $gate->method('any')->willReturnCallback(fn (): bool => $this->canEdit);
        $gate->method('denies')->willReturnCallback(fn (): bool => ! $this->canEdit);
        app()->instance(Gate::class, $gate);

        // The comment list reads the comments repository (the database).
        app()->instance(CommentRepository::class, $this->createMock(CommentRepository::class));
    }

    private function milestone(?string $color = '#1b75bb'): TicketModel
    {
        $milestone = new TicketModel;
        $milestone->id = 135;
        $milestone->projectId = 4;
        $milestone->type = 'milestone';
        $milestone->headline = 'Launch new homepage';
        $milestone->status = 3;
        $milestone->tags = $color;

        return $milestone;
    }

    private function renderWindow(?string $color = '#1b75bb', int $percentDone = 0): string
    {
        $tpl = new class
        {
            public function __call(string $name, array $arguments): string
            {
                return '';
            }
        };

        return view('tickets::milestoneDialog', [
            'tpl' => $tpl,
            'milestone' => $this->milestone($color),
            'percentDone' => $percentDone,
            'allAssignedprojects' => [['id' => 4, 'name' => 'Website refresh', 'type' => 'project']],
            'statusLabels' => [],
            'milestones' => [],
            'users' => [],
            'comments' => [],
        ])->render();
    }

    public function test_the_top_has_the_milestones_color(): void
    {
        $html = $this->renderWindow('#1b75bb');

        $this->assertStringContainsString('lt-title-area--colored', $html);
        $this->assertStringContainsString('--lt-area-color: #1b75bb; --lt-area-on-color: #fff', $html);
    }

    public function test_the_flag_is_dark_on_a_light_color(): void
    {
        $this->assertStringContainsString('--lt-area-color: #fdab3d; --lt-area-on-color: #1a1a1a', $this->renderWindow('#fdab3d'));
    }

    /** @return array<string, array{?string}> */
    public static function valuesThatAreNoHexColor(): array
    {
        return [
            'none picked' => [null],
            'empty' => [''],
            'a variable' => ['var(--grey)'],
            'more than a color' => ['#fff; background: url(https://example.com/x)'],
        ];
    }

    /** @dataProvider valuesThatAreNoHexColor */
    public function test_only_a_hex_color_goes_into_the_style(?string $color): void
    {
        $html = $this->renderWindow($color);

        $this->assertStringContainsString('lt-title-area--colored', $html);
        $this->assertStringNotContainsString('--lt-area-color: ', $html);
    }

    public function test_progress_shows_once_something_is_done(): void
    {
        $html = $this->renderWindow(percentDone: 46);

        $this->assertStringContainsString('aria-valuenow="46"', $html);
        $this->assertStringContainsString('background: var(--lt-area-color)', $html);
        $this->assertStringNotContainsString('role="progressbar"', $this->renderWindow(percentDone: 0));
    }

    public function test_people_who_can_only_read_see_the_progress_too(): void
    {
        $this->canEdit = false;
        $html = $this->renderWindow(percentDone: 46);

        $this->assertStringContainsString('aria-valuenow="46"', $html);
        $this->assertStringNotContainsString('id="milestoneHeadline"', $html);
    }

    /** What the window gets as its progress when the service answers (or refuses) like this. */
    private function percentFor(float|\Throwable $progress): mixed
    {
        $tickets = $this->createMock(TicketService::class);
        $tickets->method('getMilestone')->willReturn($this->milestone());
        $progress instanceof \Throwable
            ? $tickets->method('getMilestoneProgress')->willThrowException($progress)
            : $tickets->method('getMilestoneProgress')->willReturn($progress);

        $assigned = [];
        $tpl = $this->createMock(Template::class);
        $tpl->method('assign')->willReturnCallback(function (string $name, mixed $value) use (&$assigned): void {
            $assigned[$name] = $value;
        });
        $tpl->method('displayPartial')->willReturn(new Response('window'));

        $request = IncomingRequest::create('/tickets/editMilestone/135', 'GET');
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');

        app()->instance('request', $request);

        $controller = (new \ReflectionClass(EditMilestone::class))->newInstanceWithoutConstructor();
        foreach (['incomingRequest' => $request, 'tpl' => $tpl, 'language' => $this->createMock(Language::class)] as $name => $value) {
            (new \ReflectionProperty($controller, $name))->setValue($controller, $value);
        }
        $controller->init($tickets, $this->createMock(CommentService::class), $this->createMock(ProjectService::class));
        $controller->get(['id' => 135]);

        return $assigned['percentDone'];
    }

    public function test_the_window_gets_whole_percents(): void
    {
        $this->assertSame(46, $this->percentFor(46.3));
    }

    public function test_the_window_still_opens_when_the_todos_cannot_be_counted(): void
    {
        $this->assertSame(0, $this->percentFor(new EntryNotFoundException("Can't find milestone")));
    }
}
