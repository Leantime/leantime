<?php

namespace Unit\app\Domain\Projects\Services;

use Leantime\Core\Http\IncomingRequest;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Unit\TestCase;

/**
 * Opening an item as a page switches the current project to the item's project and reloads the
 * page once. Windows, htmx and other background requests never switch. A failed switch never
 * redirects, so the reload can't loop.
 */
final class OpenForPageLoadTest extends TestCase
{
    /** The project open before. */
    private const OPEN_PROJECT = 5;

    /** The item's own project. */
    private const ITEM_PROJECT = 4;

    /** What changeCurrentSessionProject() does: 'ok' switches, 'refused' returns false, 'stuck' returns true without switching. */
    private string $switchResult = 'ok';

    /** @var list<int> */
    private array $switched = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        session(['currentProject' => self::OPEN_PROJECT, 'userdata.id' => 2]);
        $this->switchResult = 'ok';
        $this->switched = [];
    }

    public function test_a_page_load_switches_and_reloads_the_same_page(): void
    {
        $response = $this->service()->openForPageLoad(self::ITEM_PROJECT, $this->request());

        $this->assertSame([self::ITEM_PROJECT], $this->switched);
        $this->assertSame(self::ITEM_PROJECT, (int) session('currentProject'));
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(BASE_URL.'/wiki/show/223', $response->getTargetUrl());
    }

    public function test_the_reload_shows_the_page_without_switching_again(): void
    {
        $service = $this->service();
        $service->openForPageLoad(self::ITEM_PROJECT, $this->request());
        $this->switched = [];

        $this->assertNull($service->openForPageLoad(self::ITEM_PROJECT, $this->request()));
        $this->assertSame([], $this->switched);
    }

    public function test_windows_htmx_and_background_requests_never_switch(): void
    {
        $requests = [
            'htmx' => $this->request(headers: ['HTTP_HX_REQUEST' => 'true']),
            'boosted htmx' => $this->request(headers: ['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_BOOST' => 'true']),
            'XHR (window)' => $this->request(headers: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']),
        ];

        foreach ($requests as $label => $request) {
            $this->assertFalse($request->isPageLoad(), $label);
            $this->assertNull($this->service()->openForPageLoad(self::ITEM_PROJECT, $request), $label);
            $this->assertSame([], $this->switched, $label);
            $this->assertSame(self::OPEN_PROJECT, (int) session('currentProject'), $label);
        }
    }

    public function test_post_and_other_methods_never_switch(): void
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'HEAD'] as $method) {
            $request = $this->request(method: $method);

            $this->assertFalse($request->isPageLoad(), $method);
            $this->assertNull($this->service()->openForPageLoad(self::ITEM_PROJECT, $request), $method);
            $this->assertSame([], $this->switched, $method);
        }
    }

    public function test_api_and_cron_requests_are_not_page_loads(): void
    {
        foreach (['/api/jsonrpc', '/cron/run', '/mcp'] as $uri) {
            $this->assertFalse($this->request(uri: $uri)->isPageLoad(), $uri);
        }

        $this->assertTrue($this->request()->isPageLoad());
    }

    public function test_no_switch_when_the_project_is_already_current(): void
    {
        session(['currentProject' => self::ITEM_PROJECT]);

        $this->assertNull($this->service()->openForPageLoad(self::ITEM_PROJECT, $this->request()));
        $this->assertSame([], $this->switched);
    }

    public function test_no_switch_for_a_missing_project(): void
    {
        foreach ([0, -1] as $projectId) {
            $this->assertNull($this->service()->openForPageLoad($projectId, $this->request()), (string) $projectId);
        }

        $this->assertSame([], $this->switched);
    }

    public function test_a_failed_switch_never_redirects(): void
    {
        // 'refused': no access to the project. 'stuck': reported true, but the session didn't change.
        foreach (['refused', 'stuck'] as $result) {
            $this->switchResult = $result;
            $this->switched = [];

            $this->assertNull($this->service()->openForPageLoad(self::ITEM_PROJECT, $this->request()), $result);
            $this->assertSame([self::ITEM_PROJECT], $this->switched, $result);
            $this->assertSame(self::OPEN_PROJECT, (int) session('currentProject'), $result);
        }
    }

    public function test_the_reload_drops_project_id_and_keeps_the_other_query_parameters(): void
    {
        // A ?projectId= left in the URL would switch back before the page runs, and loop.
        $request = $this->request(uri: '/wiki/show/223?projectId=5&tab=activity&q=a%20b');

        $response = $this->service()->openForPageLoad(self::ITEM_PROJECT, $request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(BASE_URL.'/wiki/show/223?tab=activity&q=a+b', $response->getTargetUrl());
    }

    public function test_the_reload_leaves_out_what_routing_added_to_the_query(): void
    {
        // The front controller adds act and id to the query (and QUERY_STRING) of every request.
        $request = $this->request(uri: '/wiki/show?setWiki=8&projectId=5');
        $request->query->set('act', 'wiki.show.get');
        $request->query->set('id', '223');
        $request->server->set('QUERY_STRING', http_build_query($request->query->all()));

        $response = $this->service()->openForPageLoad(self::ITEM_PROJECT, $request);

        $this->assertSame(BASE_URL.'/wiki/show?setWiki=8', $response->getTargetUrl());
    }

    /**
     * @param  array<string, string>  $headers  Extra server values (request headers).
     */
    private function request(string $uri = '/wiki/show/223', string $method = 'GET', array $headers = []): IncomingRequest
    {
        $request = IncomingRequest::create($uri, $method, [], [], [], $headers);
        app()->instance('request', $request);

        return $request;
    }

    /**
     * The real service, with only the session switch replaced.
     */
    private function service(): ProjectService&MockObject
    {
        $service = $this->getMockBuilder(ProjectService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['changeCurrentSessionProject'])
            ->getMock();

        $service->method('changeCurrentSessionProject')->willReturnCallback(function ($projectId): bool {
            $this->switched[] = (int) $projectId;
            if ($this->switchResult === 'ok') {
                session(['currentProject' => (int) $projectId]);
            }

            return $this->switchResult !== 'refused';
        });

        return $service;
    }
}
