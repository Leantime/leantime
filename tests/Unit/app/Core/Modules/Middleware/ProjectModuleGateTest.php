<?php

namespace Tests\Unit\app\Core\Modules\Middleware;

use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Modules\Contracts\StoresProjectModules;
use Leantime\Core\Modules\Middleware\ProjectModuleGate;
use Leantime\Core\Modules\ModuleRegistry;
use Leantime\Core\Modules\ProjectModules;
use Symfony\Component\HttpFoundation\Response;

/**
 * Docs is off in the session's project (another tab opened it). A doc from a project with Docs on
 * still saves by its id; everything that belongs to the session's project stays blocked.
 *
 * Uses the core modules as Modulemanager registers them, so the real itemRoutes are covered.
 */
final class ProjectModuleGateTest extends \Unit\TestCase
{
    private const PROJECT_WITHOUT_DOCS = 5;

    private ProjectModuleGate $gate;

    protected function setUp(): void
    {
        parent::setUp();

        $registry = new ModuleRegistry;
        app()->instance(ModuleRegistry::class, $registry);
        require APP_ROOT.'/app/Domain/Modulemanager/register.php';

        $store = $this->createStub(StoresProjectModules::class);
        $store->method('getModuleOverrides')->willReturnCallback(
            fn (int $projectId): array => $projectId === self::PROJECT_WITHOUT_DOCS ? ['wiki' => false, 'ideas' => false] : []
        );

        $this->gate = new ProjectModuleGate(new ProjectModules($registry, $store));
        session(['userdata' => ['id' => 3], 'currentProject' => self::PROJECT_WITHOUT_DOCS]);
    }

    /**
     * @param  'page'|'xhr'|'htmx'  $kind
     */
    private function passes(string $method, string $path, string $kind): bool
    {
        $headers = ['page' => [], 'xhr' => ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], 'htmx' => ['HTTP_HX_REQUEST' => 'true']][$kind];
        $request = IncomingRequest::create('https://leantime.example.com'.$path, $method, [], [], [], $headers);

        return $this->gate->handle($request, fn (): Response => new Response('next'))->getContent() === 'next';
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function requestsForOneDoc(): array
    {
        return [
            'autosave' => ['POST', '/hx/wiki/articleContent/save?articleId=42', 'htmx'],
            'edit window opens' => ['GET', '/wiki/articleDialog/42', 'xhr'],
            'edit window saves' => ['POST', '/wiki/articleDialog/42', 'xhr'],
            'comment form' => ['POST', '/wiki/show/42', 'page'],
        ];
    }

    /**
     * @dataProvider requestsForOneDoc
     */
    public function test_a_doc_reached_by_its_id_is_left_to_the_docs_own_project(string $method, string $path, string $kind): void
    {
        $this->assertTrue($this->passes($method, $path, $kind));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function requestsForTheSessionProject(): array
    {
        return [
            'docs page' => ['GET', '/wiki/show', 'page'],
            'docs page for one doc' => ['GET', '/wiki/show/42', 'page'],
            'new doc window' => ['GET', '/wiki/articleDialog', 'xhr'],
            'saving a new doc' => ['POST', '/wiki/articleDialog', 'xhr'],
            'autosave without an id' => ['POST', '/hx/wiki/articleContent/save', 'htmx'],
            'autosave with an id that is no number' => ['POST', '/hx/wiki/articleContent/save?articleId=x', 'htmx'],
            'another docs window' => ['GET', '/wiki/wikiDialog/7', 'xhr'],
            'a module without item routes' => ['POST', '/ideas/ideaDialog/7', 'xhr'],
        ];
    }

    /**
     * @dataProvider requestsForTheSessionProject
     */
    public function test_requests_for_the_session_project_stay_blocked(string $method, string $path, string $kind): void
    {
        $this->assertFalse($this->passes($method, $path, $kind));
    }

    public function test_docs_pages_open_in_a_project_that_has_docs_on(): void
    {
        session(['currentProject' => 9]);

        $this->assertTrue($this->passes('GET', '/wiki/show', 'page'));
    }
}
