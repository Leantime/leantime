<?php

namespace Unit\app\Domain\Wiki\Controllers;

use Leantime\Core\Auth\Permissions\PermissionEnforcer;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Leantime\Domain\Wiki\Controllers\ArticleDialog;
use Leantime\Domain\Wiki\Models\Article;
use Leantime\Domain\Wiki\Services\Wiki as WikiService;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * The doc edit window reads and saves the article by its id, from the article's own project. With
 * another project open in another tab, it must not show or overwrite that project's featured
 * article, and its parent list and milestones come from the article's own notebook and project.
 */
final class ArticleDialogTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const SESSION_PROJECT = 5;

    private const SESSION_WIKI = 21;

    private const ARTICLE_PROJECT = 9;

    private const ARTICLE_WIKI = 11;

    /** @var list<Article> */
    private array $saved = [];

    /** @var list<array<string, mixed>> */
    private array $milestonesAdded = [];

    /** @var array<string, mixed> */
    private array $lookups = [];

    /** Whether the user may view docs in the session's project (false when Docs is off there). */
    private bool $mayViewSessionProject = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->saved = [];
        $this->milestonesAdded = [];
        $this->lookups = [];
        session([
            'currentProject' => self::SESSION_PROJECT,
            'currentWiki' => self::SESSION_WIKI,
            'userdata.id' => 3,
        ]);
    }

    protected function tearDown(): void
    {
        unset($_GET['id'], $_POST['removeMilestone']);

        parent::tearDown();
    }

    private function article(): Article
    {
        $article = new Article;
        $article->id = 42;
        $article->title = 'Launch plan';
        $article->canvasId = self::ARTICLE_WIKI;
        $article->projectId = self::ARTICLE_PROJECT;
        $article->milestoneId = 6;
        $article->parent = 40;
        $article->status = 'published';

        return $article;
    }

    /**
     * @param  \Closure(int): (Article|false)  $lookup  Both by-id lookups (view and edit)
     */
    private function controller(\Closure $lookup): ArticleDialog
    {
        $wikiService = $this->make(WikiService::class, [
            'getArticleById' => $lookup,
            'getEditableArticle' => $lookup,
            // The session-scoped lookup (with its featured-article fallback) must not be used.
            'getArticle' => function (): never {
                throw new \RuntimeException('the window must not look the article up through the session project');
            },
            'getAllWikiHeadlines' => function ($wikiId): array {
                $this->lookups['headlinesWiki'] = $wikiId;

                return [];
            },
            'updateArticle' => function (Article $article): bool {
                $this->saved[] = $article;

                return true;
            },
        ]);
        $ticketService = $this->make(TicketService::class, [
            'getAllMilestones' => function (array $criteria): array {
                $this->lookups['milestonesProject'] = $criteria['currentProject'];

                return [];
            },
            'quickAddMilestone' => function (array $params): int {
                $this->milestonesAdded[] = $params;

                return 77;
            },
        ]);
        app()->instance(WikiService::class, $wikiService);
        app()->instance(TicketService::class, $ticketService);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturnCallback(
            fn (string $permission, ?int $projectId = null): bool => $projectId === self::SESSION_PROJECT && $this->mayViewSessionProject
        );
        app()->instance(PermissionService::class, $permissions);

        $tpl = $this->createMock(Template::class);
        $tpl->method('displayPartial')->willReturn(new Response('dialog'));
        $language = $this->createMock(Language::class);
        $language->method('__')->willReturnArgument(0);

        return new ArticleDialog($this->createMock(IncomingRequest::class), $tpl, $language);
    }

    /** @return array<string, string> */
    private function form(array $extra = []): array
    {
        return $extra + [
            'title' => 'Launch plan v2',
            'articleIcon' => 'far fa-file-alt',
            'tags' => 'plan',
            'status' => 'published',
            'parent' => '40',
            'description' => '<p>New text</p>',
            'milestoneId' => '6',
        ];
    }

    public function test_the_window_uses_the_articles_own_notebook_and_project(): void
    {
        $response = $this->controller(fn (int $id): Article|bool => $id === 42 ? $this->article() : false)->get(['id' => '42']);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(self::ARTICLE_WIKI, $this->lookups['headlinesWiki']);
        $this->assertSame(self::ARTICLE_PROJECT, $this->lookups['milestonesProject']);
    }

    public function test_the_window_for_a_new_article_still_uses_the_session(): void
    {
        $this->controller(fn (): bool => false)->get([]);

        $this->assertSame(self::SESSION_WIKI, $this->lookups['headlinesWiki']);
        $this->assertSame(self::SESSION_PROJECT, $this->lookups['milestonesProject']);
    }

    public function test_the_window_opens_and_saves_a_doc_when_docs_is_off_in_the_sessions_project(): void
    {
        $this->mayViewSessionProject = false;
        $controller = $this->controller(fn (int $id): Article|bool => $id === 42 ? $this->article() : false);
        $enforcer = new PermissionEnforcer(app(PermissionService::class));

        $enforcer->enforce($controller, 'get');
        $this->assertSame(Response::HTTP_OK, $controller->get(['id' => '42'])->getStatusCode());

        $_GET['id'] = '42';
        $enforcer->enforce($controller, 'post');
        $controller->post($this->form());
        $this->assertCount(1, $this->saved);
    }

    public function test_a_new_article_needs_docs_rights_in_the_sessions_project(): void
    {
        $this->mayViewSessionProject = false;
        $controller = $this->controller(fn (): bool => false);

        foreach ([fn () => $controller->get([]), fn () => $controller->post($this->form())] as $request) {
            try {
                $request();
                $this->fail('A new article must be refused without docs rights in the current project.');
            } catch (AuthorizationException) {
                $this->assertSame([], $this->lookups);
            }
        }
    }

    public function test_the_window_for_a_missing_article_goes_to_the_404_page(): void
    {
        $response = $this->controller(fn (): bool => false)->get(['id' => '999']);

        $this->assertStringEndsWith('/errors/error404', (string) $response->headers->get('Location'));
    }

    public function test_saving_updates_the_article_when_another_project_is_current(): void
    {
        $_GET['id'] = '42';
        $response = $this->controller(fn (int $id): Article|bool => $id === 42 ? $this->article() : false)->post($this->form());

        $this->assertCount(1, $this->saved);
        $this->assertSame(42, $this->saved[0]->id);
        $this->assertSame('Launch plan v2', $this->saved[0]->title);
        $this->assertSame('<p>New text</p>', $this->saved[0]->description);
        $this->assertStringEndsWith('/wiki/articleDialog/42', (string) $response->headers->get('Location'));
    }

    public function test_a_new_milestone_from_the_window_goes_into_the_articles_project(): void
    {
        $_GET['id'] = '42';
        $this->controller(fn (): Article => $this->article())->post($this->form(['newMilestone' => 'Launch']));

        $this->assertCount(1, $this->milestonesAdded);
        $this->assertSame(self::ARTICLE_PROJECT, $this->milestonesAdded[0]['projectId']);
        $this->assertSame(77, $this->saved[0]->milestoneId);
    }

    public function test_saving_a_missing_article_writes_nothing(): void
    {
        $_GET['id'] = '999';
        $response = $this->controller(fn (): bool => false)->post($this->form(['newMilestone' => 'Launch']));

        $this->assertSame([], $this->saved);
        $this->assertSame([], $this->milestonesAdded);
        $this->assertStringEndsWith('/errors/error404', (string) $response->headers->get('Location'));
    }

    public function test_saving_without_edit_rights_writes_nothing(): void
    {
        $_GET['id'] = '42';
        $response = $this->controller(function (): never {
            throw new AuthorizationException;
        })->post($this->form(['newMilestone' => 'Launch']));

        $this->assertSame([], $this->saved);
        $this->assertSame([], $this->milestonesAdded);
        $this->assertStringEndsWith('/errors/error404', (string) $response->headers->get('Location'));
    }

    public function test_removing_the_milestone_of_a_missing_article_writes_nothing(): void
    {
        $_GET['id'] = '999';
        $_POST['removeMilestone'] = '6';
        $this->controller(fn (): bool => false)->post([]);

        $this->assertSame([], $this->saved);
    }

    public function test_removing_the_milestone_changes_only_this_article(): void
    {
        $_GET['id'] = '42';
        $_POST['removeMilestone'] = '6';
        $this->controller(fn (int $id): Article|bool => $id === 42 ? $this->article() : false)->post([]);

        $this->assertCount(1, $this->saved);
        $this->assertSame(42, $this->saved[0]->id);
        $this->assertSame('', $this->saved[0]->milestoneId);
    }
}
