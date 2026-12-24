<?php

namespace Unit\app\Core\Controller;

use Leantime\Core\Auth\Permissions\PermissionEnforcer;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\Http\IncomingRequest;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Unit\TestCase;

/**
 * Plain controllers bound in a domain's routes.php (Blueprints needs a board type in the path)
 * have no callAction(). When an address misses their routes, e.g. /blueprints/showCanvas with no
 * board type, the legacy fallback still finds the class by name. It must answer "not found"
 * rather than fail on the missing method.
 */
final class FrontcontrollerRouteOnlyControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['debug' => true]);
    }

    /**
     * dispatch() without its response-code side effect: parse the address, resolve the class
     * the way the fallback does, then run it.
     */
    private function dispatch(string $uri, string $method = 'GET'): void
    {
        $permissions = $this->createMock(PermissionEnforcer::class);
        // Nothing about the controller runs: not the permission check, not its constructor.
        $permissions->expects($this->never())->method('enforce');

        $request = IncomingRequest::create($uri, $method);
        $frontcontroller = new Frontcontroller($request, $permissions);

        [$module, $type, $action, $verb] = $frontcontroller->parseRequestParts($request);
        $call = $frontcontroller->getValidControllerCall($module, $action, $verb, $type);

        $frontcontroller->executeAction($call['class'], $call['method']);
    }

    public static function blueprintsActionsWithoutBoardType(): array
    {
        return [
            'showCanvas' => ['/blueprints/showCanvas'],
            'showCanvas with id' => ['/blueprints/showCanvas/5'],
            'editCanvasItem' => ['/blueprints/editCanvasItem'],
            'editCanvasComment' => ['/blueprints/editCanvasComment/3'],
            'boardDialog' => ['/blueprints/boardDialog'],
            'delCanvas' => ['/blueprints/delCanvas/2'],
            'delCanvasItem' => ['/blueprints/delCanvasItem'],
            'export' => ['/blueprints/export'],
        ];
    }

    /**
     * @dataProvider blueprintsActionsWithoutBoardType
     */
    public function test_blueprints_action_without_board_type_is_not_found(string $uri): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->dispatch($uri);
    }

    public function test_post_without_board_type_is_not_found(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->dispatch('/blueprints/showCanvas', 'POST');
    }

    public function test_route_only_controller_class_is_not_found(): void
    {
        $permissions = $this->createMock(PermissionEnforcer::class);
        $permissions->expects($this->never())->method('enforce');

        $this->expectException(NotFoundHttpException::class);

        (new Frontcontroller(IncomingRequest::create('/'), $permissions))
            ->executeAction(\Leantime\Domain\Blueprints\Controllers\ShowCanvas::class, 'get');
    }
}
