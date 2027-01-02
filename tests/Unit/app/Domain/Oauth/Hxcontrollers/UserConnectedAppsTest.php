<?php

namespace Unit\app\Domain\Oauth\Hxcontrollers;

use Codeception\Test\Feature\Stub;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\UI\Template;
use Leantime\Domain\Oauth\Hxcontrollers\UserConnectedApps;
use Leantime\Domain\Oauth\Services\ConnectedApps;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Someone's connected apps on the edit user page: the list is theirs, and disconnecting changes
 * something only on DELETE.
 */
final class UserConnectedAppsTest extends TestCase
{
    use Stub;

    /** @var array<int, array{0: int, 1: string}> */
    private array $disconnected = [];

    private function controller(string $method): UserConnectedApps
    {
        $controller = (new \ReflectionClass(UserConnectedApps::class))->newInstanceWithoutConstructor();
        $controller->tpl = $this->make(Template::class, [
            'assign' => null,
            'setNotification' => null,
            'emptyResponse' => fn (int $code = 200): Response => new Response('', $code),
        ]);
        (new \ReflectionProperty($controller, 'incomingRequest'))->setValue($controller, IncomingRequest::create('/hx/oauth/userConnectedApps/disconnect/2?id=2&clientId=claude', $method));
        $controller->init($this->make(ConnectedApps::class, [
            'getConnectedAppsOfUser' => [],
            'disconnectAppOfUser' => function (int $userId, string $clientId): bool {
                $this->disconnected[] = [$userId, $clientId];

                return true;
            },
        ]));

        return $controller;
    }

    public function test_only_a_delete_request_disconnects(): void
    {
        foreach (['GET', 'POST'] as $method) {
            $this->assertSame(405, $this->controller($method)->disconnect()->getStatusCode(), $method);
        }
        $this->assertSame([], $this->disconnected);

        $this->assertNull($this->controller('DELETE')->disconnect());
        $this->assertSame([[2, 'claude']], $this->disconnected);
    }

    /**
     * The box on the edit user page asks for the list of the person being edited.
     */
    public function test_the_edit_user_page_loads_the_list_of_that_person(): void
    {
        $this->assertStringContainsString('hx-get="'.rtrim(BASE_URL, '/').'/hx/oauth/userConnectedApps/get/12"', $this->boxOnEditUserPage(12, true));
        $this->assertStringNotContainsString('hx-get', $this->boxOnEditUserPage(12, false));
    }

    /** Only the part of the page after the form, on an isolated Blade stack (see ContentBoxTest). */
    private function boxOnEditUserPage(int $id, bool $show): string
    {
        $page = (string) file_get_contents(APP_ROOT.'/app/Domain/Users/Templates/editUser.blade.php');
        $start = strpos($page, '@if ($showConnectedApps)');
        $this->assertIsInt($start);

        $files = new Filesystem;
        $cache = sys_get_temp_dir().'/lt-connected-apps-blade-'.getmypid();
        $files->ensureDirectoryExists($cache);
        $compiler = new BladeCompiler($files, $cache);
        $compiler->anonymousComponentNamespace('global::components', 'global');
        $resolver = new EngineResolver;
        $resolver->register('blade', fn (): CompilerEngine => new CompilerEngine($compiler, $files));
        $finder = new FileViewFinder($files, [APP_ROOT.'/app/Views/Templates']);
        $finder->addNamespace('global', APP_ROOT.'/app/Views/Templates');
        $factory = new Factory($resolver, $finder, new Dispatcher);
        app()->instance(\Illuminate\Contracts\View\Factory::class, $factory);
        app()->instance('view', $factory);

        $files->put($cache.'/box.blade.php', str_replace('@endsection', '', substr($page, $start)));
        $html = (string) $factory->file($cache.'/box.blade.php', ['id' => $id, 'showConnectedApps' => $show])->render();
        $files->deleteDirectory($cache);

        return $html;
    }
}
