<?php

namespace Unit\app\Domain\Projects\Middleware;

use Leantime\Core\Http\IncomingRequest;
use Leantime\Domain\Auth\Services\Auth as AuthService;
use Leantime\Domain\Help\Services\Helper;
use Leantime\Domain\Projects\Middleware\CurrentProject;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * A page load sets the current project (a ?projectId= on a page link switches to it). A window
 * (modal) loads in the background and must not switch the project of the page behind it, even
 * when its link carries ?projectId= (calendar entries link to to-dos that way).
 */
final class CurrentProjectTest extends TestCase
{
    private ProjectService&MockObject $projects;

    protected function setUp(): void
    {
        parent::setUp();

        session(['userdata.id' => 2, 'userdata.role' => 'editor']);

        $auth = $this->createMock(AuthService::class);
        $auth->method('loggedIn')->willReturn(true);
        app()->instance(AuthService::class, $auth);

        app()->instance(Helper::class, $this->createMock(Helper::class));

        $this->projects = $this->createMock(ProjectService::class);
        app()->instance(ProjectService::class, $this->projects);
    }

    private function handle(IncomingRequest $request): void
    {
        (new CurrentProject)->handle($request, fn (): Response => new Response('ok'));
    }

    public function test_a_page_load_sets_the_current_project(): void
    {
        $this->projects->expects($this->once())->method('setCurrentProject');

        $this->handle(IncomingRequest::create('/tickets/showKanban?projectId=4', 'GET'));
    }

    public function test_a_window_load_keeps_the_current_project(): void
    {
        $this->projects->expects($this->never())->method('setCurrentProject');

        $request = IncomingRequest::create('/tickets/showTicket/137?projectId=4', 'GET');
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');

        $this->handle($request);
    }
}
