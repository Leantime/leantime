<?php

namespace Unit\app\Domain\Wiki\Controllers;

use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Comments\Services\Comments as CommentService;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Leantime\Domain\Wiki\Controllers\Show;
use Leantime\Domain\Wiki\Models\Article;
use Leantime\Domain\Wiki\Models\Wiki as WikiModel;
use Leantime\Domain\Wiki\Services\Wiki as WikiService;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * A docs link (/wiki/show/<id>) opens the doc from its own project. Opened as a page from another
 * project, it switches to that project and reloads once. Windows and background requests never
 * switch. Nothing on the page is read from, or remembered in, the project that was open before.
 * A docs space link (?setWiki=<id>) follows the same rule.
 */
final class ShowOpenByIdTest extends TestCase
{
    /** The project open before. */
    private const OPEN_PROJECT = 5;

    /** Doc 223 lives in space 8 of project 4. */
    private const DOC_PROJECT = 4;

    private const DOC_ID = 223;

    private const SPACE_ID = 8;

    /** What getArticleById() returns: the doc, false (missing or another user's draft), or 'denied' (no view access). */
    private Article|false|string $article;

    /** What changeCurrentSessionProject() does: 'ok' switches, 'refused' returns false, 'stuck' returns true without switching. */
    private string $switchResult = 'ok';

    /** @var list<int> */
    private array $switched = [];

    /** @var list<string> Service calls that read the page's data, with the project or space they used. */
    private array $reads = [];

    /** @var list<string> Calls that would fall back to another doc or space (session-project lookups). */
    private array $fallbacks = [];

    /** @var array<string, mixed> */
    private array $assigned = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        $_GET = [];
        $_POST = [];
        session([
            'currentProject' => self::OPEN_PROJECT,
            'currentWiki' => 21,
            'lastArticle' => 210,
            'userdata.id' => 2,
            'usersettings.id' => 2,
        ]);

        $article = new Article;
        $article->id = self::DOC_ID;
        $article->title = 'Launch checklist';
        $article->canvasId = self::SPACE_ID;
        $article->projectId = self::DOC_PROJECT;
        $this->article = $article;

        $this->switchResult = 'ok';
        $this->switched = [];
        $this->reads = [];
        $this->fallbacks = [];
        $this->assigned = [];
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        parent::tearDown();
    }

    public function test_a_doc_link_from_another_project_switches_and_reloads_once(): void
    {
        $response = $this->open('/wiki/show/223?projectId=5');

        $this->assertSame([self::DOC_PROJECT], $this->switched);
        $this->assertSame(self::DOC_PROJECT, (int) session('currentProject'));
        $this->assertInstanceOf(RedirectResponse::class, $response);
        // Without ?projectId=: the middleware would switch back to it and the two would loop.
        $this->assertSame(BASE_URL.'/wiki/show/223', $response->getTargetUrl());
        // Nothing was read before the reload: no spaces (which creates a default one), no headlines.
        $this->assertSame([], $this->reads);
        $this->assertSame([], $this->fallbacks);

        // The reload is already in the doc's project: it shows the doc and doesn't switch again.
        $this->switched = [];
        $reload = $this->open('/wiki/show/223');

        $this->assertSame([], $this->switched);
        $this->assertSame(Response::HTTP_OK, $reload->getStatusCode());
        $this->assertSame('wiki.show', $reload->getContent());
        $this->assertSame(self::DOC_ID, $this->assigned['currentArticle']->id);
        $this->assertSame(['spaces:4', 'headlines:8', 'space:8', 'comments:223', 'milestones:4'], $this->reads);
        // Docs reopens this doc next time, in its own project.
        $this->assertSame(self::DOC_ID, (int) session('lastArticle'));
        $this->assertSame(self::SPACE_ID, (int) session('currentWiki'));
        $this->assertSame([], $this->fallbacks);
    }

    public function test_no_access_shows_not_found_and_switches_nothing(): void
    {
        $this->article = 'denied';

        $response = $this->open('/wiki/show/223');

        $this->assertNotFound($response);
    }

    public function test_a_missing_doc_shows_not_found_and_switches_nothing(): void
    {
        // Also another user's draft. There is no fallback to the open project's featured doc.
        $this->article = false;

        $response = $this->open('/wiki/show/223');

        $this->assertNotFound($response);
    }

    public function test_windows_and_background_requests_never_switch(): void
    {
        // The page reads and saves the open project's docs, so another project's doc isn't shown
        // without switching: not found, as before, and the open project's docs stay as they were.
        foreach (['HTTP_HX_REQUEST' => 'true', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'] as $header => $value) {
            $response = $this->open('/wiki/show/223', server: [$header => $value]);

            $this->assertSame([], $this->switched, $header);
            $this->assertSame(self::OPEN_PROJECT, (int) session('currentProject'), $header);
            $this->assertSame(BASE_URL.'/errors/error404', $response->getTargetUrl(), $header);
            $this->assertSame([], $this->reads, $header);
            $this->assertSame(210, (int) session('lastArticle'), $header);
            $this->assertSame(21, (int) session('currentWiki'), $header);
        }
        $this->assertSame([], $this->fallbacks);
    }

    public function test_a_window_shows_a_doc_from_the_open_project(): void
    {
        session(['currentProject' => self::DOC_PROJECT]);

        $response = $this->open('/wiki/show/223', server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

        $this->assertSame([], $this->switched);
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(['spaces:4', 'headlines:8', 'space:8', 'comments:223', 'milestones:4'], $this->reads);
    }

    public function test_a_post_never_switches(): void
    {
        // Posting a comment from the doc page. The comment form is handled by post(), which never
        // switches the project.
        $_GET = ['id' => (string) self::DOC_ID];
        $_POST = ['comment' => '1', 'text' => 'Looks good'];

        $this->controller('/wiki/show/223', 'POST')->post(['id' => (string) self::DOC_ID]);

        $this->assertSame([], $this->switched);
        $this->assertSame(self::OPEN_PROJECT, (int) session('currentProject'));
    }

    public function test_no_switch_when_the_doc_is_in_the_open_project(): void
    {
        session(['currentProject' => self::DOC_PROJECT]);

        $response = $this->open('/wiki/show/223');

        $this->assertSame([], $this->switched);
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(self::DOC_ID, (int) session('lastArticle'));
        $this->assertSame(self::SPACE_ID, (int) session('currentWiki'));
    }

    public function test_a_failed_switch_never_reloads_the_page(): void
    {
        foreach (['refused', 'stuck'] as $result) {
            $this->switchResult = $result;
            $this->switched = [];

            $response = $this->open('/wiki/show/223');

            $this->assertSame([self::DOC_PROJECT], $this->switched, $result);
            // Not the same page again (that could loop): not found, as before this change.
            $this->assertSame(BASE_URL.'/errors/error404', $response->getTargetUrl(), $result);
            $this->assertSame([], $this->reads, $result);
            // The project still open keeps its own last doc and space.
            $this->assertSame(210, (int) session('lastArticle'), $result);
            $this->assertSame(21, (int) session('currentWiki'), $result);
        }
    }

    public function test_a_space_link_from_another_project_switches_and_reloads_once(): void
    {
        $response = $this->open('/wiki/show?setWiki=8&projectId=5', query: ['setWiki' => '8']);

        $this->assertSame([self::DOC_PROJECT], $this->switched);
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(BASE_URL.'/wiki/show?setWiki=8', $response->getTargetUrl());
        // The space wasn't made current, and its first doc wasn't looked up, in the old project.
        $this->assertSame(['space:8'], $this->reads);
        $this->assertSame([], $this->fallbacks);

        // The reload opens the space and goes to its first doc.
        $this->switched = [];
        $this->reads = [];
        $reload = $this->open('/wiki/show?setWiki=8', query: ['setWiki' => '8']);

        $this->assertSame([], $this->switched);
        $this->assertSame(BASE_URL.'/wiki/show/223', $reload->getTargetUrl());
        $this->assertSame(['space:8', 'setCurrentSpace:8', 'firstDoc:8'], $this->reads);
    }

    public function test_a_space_link_in_a_window_neither_switches_nor_opens_the_space_here(): void
    {
        $response = $this->open('/wiki/show?setWiki=8', server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], query: ['setWiki' => '8']);

        $this->assertSame([], $this->switched);
        $this->assertSame(BASE_URL.'/errors/error404', $response->getTargetUrl());
        $this->assertSame(['space:8'], $this->reads);
        // The open project's docs keep their last doc and space.
        $this->assertSame(210, (int) session('lastArticle'));
        $this->assertSame(21, (int) session('currentWiki'));
    }

    private function assertNotFound(Response $response): void
    {
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(BASE_URL.'/errors/error404', $response->getTargetUrl());
        $this->assertSame([], $this->switched);
        $this->assertSame(self::OPEN_PROJECT, (int) session('currentProject'));
        $this->assertSame([], $this->reads);
        $this->assertSame([], $this->fallbacks);
    }

    /**
     * GET a docs URL. A doc id in the path goes in as the route's id.
     *
     * @param  array<string, string>  $server  Extra request headers.
     * @param  array<string, string>  $query  What the page reads from $_GET.
     */
    private function open(string $uri, array $server = [], array $query = []): Response
    {
        $_GET = $query;
        $params = preg_match('#/wiki/show/(\d+)#', $uri, $m) ? ['id' => $m[1]] : [];

        return $this->controller($uri, 'GET', $server)->get($params);
    }

    /**
     * @param  array<string, string>  $server
     */
    private function controller(string $uri, string $method, array $server = []): Show
    {
        $request = IncomingRequest::create($uri, $method, [], [], [], $server);
        app()->instance('request', $request);

        $controller = (new \ReflectionClass(Show::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($controller, 'incomingRequest'))->setValue($controller, $request);
        (new \ReflectionProperty($controller, 'tpl'))->setValue($controller, $this->template());
        $language = $this->createMock(Language::class);
        $language->method('__')->willReturnArgument(0);
        (new \ReflectionProperty($controller, 'language'))->setValue($controller, $language);

        $controller->init($this->wikiService(), $this->commentService(), $this->ticketService(), $this->projectService());

        return $controller;
    }

    private function wikiService(): WikiService&MockObject
    {
        $space = new WikiModel;
        $space->id = self::SPACE_ID;
        $space->title = 'Default';
        $space->projectId = self::DOC_PROJECT;

        $wiki = $this->createMock(WikiService::class);
        $wiki->method('getArticleById')->willReturnCallback(function (): Article|false|string {
            if ($this->article === 'denied') {
                throw new AuthorizationException;
            }

            return $this->article;
        });
        $wiki->method('getAllProjectWikis')->willReturnCallback(function ($projectId) use ($space): array {
            $this->reads[] = 'spaces:'.$projectId;

            return [$space];
        });
        $wiki->method('getAllWikiHeadlines')->willReturnCallback(function ($wikiId): array {
            $this->reads[] = 'headlines:'.$wikiId;

            return [];
        });
        $wiki->method('getWiki')->willReturnCallback(function ($id) use ($space): WikiModel|false {
            $this->reads[] = 'space:'.$id;

            return (int) $id === self::SPACE_ID ? $space : false;
        });
        $wiki->method('clearWikiCache')->willReturnCallback(function (): void {
            session()->forget('lastArticle');
            session()->forget('currentWiki');
        });
        $wiki->method('setCurrentWiki')->willReturnCallback(function ($id): bool {
            $this->reads[] = 'setCurrentSpace:'.$id;
            session(['currentWiki' => $id]);

            return true;
        });
        $wiki->method('getDefaultArticleForWiki')->willReturnCallback(function ($wikiId): Article|false|string {
            $this->reads[] = 'firstDoc:'.$wikiId;

            return $this->article;
        });
        // Lookups in the session's project, which fall back to its featured doc.
        $wiki->method('getArticle')->willReturnCallback(function (?int $id, $projectId = null): bool {
            $this->fallbacks[] = 'getArticle:'.$id;

            return false;
        });
        $wiki->method('setCurrentArticle')->willReturnCallback(function ($id): bool {
            $this->fallbacks[] = 'setCurrentArticle:'.$id;

            return false;
        });

        return $wiki;
    }

    private function commentService(): CommentService&MockObject
    {
        $comments = $this->createMock(CommentService::class);
        $comments->method('getComments')->willReturnCallback(function ($module, $id): array {
            $this->reads[] = 'comments:'.$id;

            return [];
        });

        return $comments;
    }

    private function ticketService(): TicketService&MockObject
    {
        $tickets = $this->createMock(TicketService::class);
        $tickets->method('getAllMilestones')->willReturnCallback(function ($criteria): array {
            $this->reads[] = 'milestones:'.$criteria['currentProject'];

            return [];
        });

        return $tickets;
    }

    /**
     * The real service (so the real openForPageLoad() runs), with only the session switch replaced.
     */
    private function projectService(): ProjectService&MockObject
    {
        $projects = $this->getMockBuilder(ProjectService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['changeCurrentSessionProject'])
            ->getMock();

        $projects->method('changeCurrentSessionProject')->willReturnCallback(function ($projectId): bool {
            $this->switched[] = (int) $projectId;
            if ($this->switchResult === 'ok') {
                session(['currentProject' => (int) $projectId]);
            }

            return $this->switchResult !== 'refused';
        });

        return $projects;
    }

    private function template(): Template&MockObject
    {
        $tpl = $this->createMock(Template::class);
        $tpl->method('assign')->willReturnCallback(function (string $name, $value) use ($tpl) {
            $this->assigned[$name] = $value;

            return $tpl;
        });
        $tpl->method('display')->willReturnCallback(fn (string $template, string $layout = 'app', int $responseCode = 200): Response => new Response($template, $responseCode));

        return $tpl;
    }
}
