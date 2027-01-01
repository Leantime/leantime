<?php

namespace Unit\app\Domain\Wiki\Services;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language;
use Leantime\Domain\Audit\Repositories\Audit as AuditRepository;
use Leantime\Domain\Wiki\Models\Article;
use Leantime\Domain\Wiki\Models\Wiki as WikiModel;
use Leantime\Domain\Wiki\Repositories\Wiki as WikiRepository;
use Leantime\Domain\Wiki\Services\Wiki as WikiService;
use Unit\TestCase;

/**
 * Unit tests for the Wiki service's project-scoped authorization. Wiki articles and notebooks are
 * project-scoped; mutations and single-entity reads authorize against the entity's REAL project
 * (entityScoped), closing the IDORs where the id alone identified the row.
 */
final class WikiServiceTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private function makeService(
        ?WikiRepository $wikiRepo = null,
        ?AuditRepository $auditRepo = null,
    ): WikiService {
        return new WikiService(
            $wikiRepo ?? $this->make(WikiRepository::class),
            $this->make(Language::class),
            $auditRepo ?? $this->make(AuditRepository::class),
        );
    }

    private function allowingPermissions(): PermissionService
    {
        return $this->make(PermissionService::class, ['authorize' => fn (): null => null]);
    }

    private function denyingPermissions(): PermissionService
    {
        return $this->make(PermissionService::class, [
            'authorize' => function (): never {
                throw new AuthorizationException;
            },
        ]);
    }

    // ---------------------------------------------------------------------
    // Reads: single-entity-by-id reads fence against the entity's project.
    // ---------------------------------------------------------------------

    public function test_get_wiki_is_denied_when_user_cannot_view_its_project(): void
    {
        $service = $this->makeService(wikiRepo: $this->make(WikiRepository::class, [
            'getWiki' => fn () => $this->make(WikiModel::class, ['id' => 3, 'projectId' => 9]),
        ]));
        $service->setPermissionService($this->denyingPermissions());

        $this->expectException(AuthorizationException::class);

        $service->getWiki(3);
    }

    public function test_get_wiki_returns_false_for_unknown_id_without_authorizing(): void
    {
        // A missing wiki short-circuits to false BEFORE authorize — no enumeration oracle.
        $authorizeCalls = 0;
        $service = $this->makeService(wikiRepo: $this->make(WikiRepository::class, [
            'getWiki' => fn (): bool => false,
        ]));
        $service->setPermissionService($this->make(PermissionService::class, [
            'authorize' => function () use (&$authorizeCalls): void {
                $authorizeCalls++;
            },
        ]));

        $this->assertFalse($service->getWiki(999));
        $this->assertSame(0, $authorizeCalls, 'A non-existent wiki must short-circuit before authorize');
    }

    public function test_get_all_wiki_headlines_is_denied_for_foreign_wiki(): void
    {
        $service = $this->makeService(wikiRepo: $this->make(WikiRepository::class, [
            'getWiki' => fn () => $this->make(WikiModel::class, ['id' => 3, 'projectId' => 9]),
        ]));
        $service->setPermissionService($this->denyingPermissions());

        $this->expectException(AuthorizationException::class);

        $service->getAllWikiHeadlines(3, 1);
    }

    // ---------------------------------------------------------------------
    // Drafts (#4056): only the author can open a draft until it is published.
    // ---------------------------------------------------------------------

    private function article(int $id, string $status, int $author): Article
    {
        $article = new Article;
        $article->id = $id;
        $article->status = $status;
        $article->author = $author;
        $article->projectId = 9;
        $article->created = '2026-11-01 10:00:00';

        return $article;
    }

    /**
     * A repository that holds one article (id 42) and no featured article.
     */
    private function repoWithArticle(Article $article): WikiRepository
    {
        return $this->make(WikiRepository::class, [
            'getArticle' => fn (int $id): Article|bool => $id === (int) $article->id ? $article : false,
            'getArticleProjectId' => fn (): int => 9,
        ]);
    }

    private function serviceWithAuditEvents(Article $article): WikiService
    {
        $service = $this->makeService(
            wikiRepo: $this->repoWithArticle($article),
            auditRepo: $this->make(AuditRepository::class, [
                'getEventsForEntity' => fn (): array => [
                    ['action' => 'article.title', 'date' => '2026-11-02 10:00:00', 'values' => '{"from":"a","to":"b"}'],
                ],
            ]),
        );
        $service->setPermissionService($this->allowingPermissions());

        return $service;
    }

    public function test_get_article_hides_another_users_draft(): void
    {
        session(['userdata.id' => 7, 'currentProject' => 9]);
        $service = $this->makeService(wikiRepo: $this->repoWithArticle($this->article(42, 'draft', 3)));
        $service->setPermissionService($this->allowingPermissions());

        $this->assertFalse($service->getArticle(42, 9));
        $this->assertFalse($service->setCurrentArticle(42, 7), 'The page (wiki/show) must not open it either');
    }

    public function test_get_article_returns_own_draft_to_its_author(): void
    {
        session(['userdata.id' => 3]);
        $draft = $this->article(42, 'draft', 3);
        $service = $this->makeService(wikiRepo: $this->repoWithArticle($draft));
        $service->setPermissionService($this->allowingPermissions());

        $this->assertSame($draft, $service->getArticle(42, 9));
    }

    public function test_get_article_returns_published_article_to_everyone(): void
    {
        session(['userdata.id' => 7]);
        $published = $this->article(42, 'published', 3);
        $service = $this->makeService(wikiRepo: $this->repoWithArticle($published));
        $service->setPermissionService($this->allowingPermissions());

        $this->assertSame($published, $service->getArticle(42, 9));
    }

    public function test_get_article_activity_is_empty_for_another_users_draft(): void
    {
        session(['userdata.id' => 7]);
        $service = $this->serviceWithAuditEvents($this->article(42, 'draft', 3));

        $this->assertSame([], $service->getArticleActivity(42));
    }

    public function test_get_article_activity_is_returned_for_own_draft_and_published_articles(): void
    {
        session(['userdata.id' => 3]);
        $ownDraftActivity = $this->serviceWithAuditEvents($this->article(42, 'draft', 3))->getArticleActivity(42);

        session(['userdata.id' => 7]);
        $publishedActivity = $this->serviceWithAuditEvents($this->article(42, 'published', 3))->getArticleActivity(42);

        $this->assertCount(1, $ownDraftActivity);
        $this->assertCount(1, $publishedActivity);
        $this->assertSame('article.title', $publishedActivity[0]['action']);
    }

    // ---------------------------------------------------------------------
    // By-id reads for the Docs save paths: the article's own project, never the session's, and
    // never another (featured) article.
    // ---------------------------------------------------------------------

    private const SESSION_PROJECT = 5;

    private const ARTICLE_PROJECT = 9;

    /** @var list<array{0: int, 1: int}> getArticle($id,) calls the repository saw */
    private array $articleReads = [];

    /** @var list<array{0: string, 1: int|null}> authorize($permission,) calls */
    private array $authorized = [];

    /**
     * Article 42 lives in ARTICLE_PROJECT. The session project has a featured article (77), the
     * one getArticle() falls back to when an id isn't found there.
     */
    private function twoProjectService(Article $article, bool $allow = true): WikiService
    {
        $featured = $this->article(77, 'published', 3);
        $featured->projectId = self::SESSION_PROJECT;

        $this->articleReads = [];
        $this->authorized = [];

        $service = $this->makeService(wikiRepo: $this->make(WikiRepository::class, [
            'getArticleProjectId' => fn (int $id): ?int => $id === (int) $article->id ? self::ARTICLE_PROJECT : null,
            'getArticle' => function (int $id, int $projectId) use ($article, $featured): Article|false {
                $this->articleReads[] = [$id, $projectId];
                if ($id === (int) $article->id && $projectId === self::ARTICLE_PROJECT) {
                    return $article;
                }

                return $id === -1 && $projectId === self::SESSION_PROJECT ? $featured : false;
            },
        ]));
        $service->setPermissionService($this->make(PermissionService::class, [
            'authorize' => function (string $permission, ?int $projectId = null) use ($allow): void {
                $this->authorized[] = [$permission, $projectId];
                if (! $allow) {
                    throw new AuthorizationException;
                }
            },
        ]));

        return $service;
    }

    public function test_get_editable_article_reads_from_the_articles_own_project(): void
    {
        session(['userdata.id' => 7, 'currentProject' => self::SESSION_PROJECT]);
        $article = $this->article(42, 'published', 3);
        $service = $this->twoProjectService($article);

        $this->assertSame($article, $service->getEditableArticle(42));
        $this->assertSame([[42, self::ARTICLE_PROJECT]], $this->articleReads);
        $this->assertSame([['wiki.edit', self::ARTICLE_PROJECT]], $this->authorized);
    }

    public function test_get_editable_article_does_not_fall_back_to_the_featured_article(): void
    {
        session(['userdata.id' => 7, 'currentProject' => self::SESSION_PROJECT]);
        $service = $this->twoProjectService($this->article(42, 'published', 3));

        $this->assertFalse($service->getEditableArticle(999));
        $this->assertSame([], $this->articleReads, 'An unknown id must not load any article');
        $this->assertSame([], $this->authorized);
    }

    public function test_get_editable_article_is_refused_without_edit_rights_in_its_project(): void
    {
        session(['userdata.id' => 7, 'currentProject' => self::SESSION_PROJECT]);
        $service = $this->twoProjectService($this->article(42, 'published', 3), allow: false);

        try {
            $service->getEditableArticle(42);
            $this->fail('Expected an AuthorizationException');
        } catch (AuthorizationException) {
            $this->assertSame([['wiki.edit', self::ARTICLE_PROJECT]], $this->authorized);
            $this->assertSame([], $this->articleReads, 'Nothing is loaded without edit rights');
        }
    }

    public function test_get_editable_article_refuses_another_users_draft(): void
    {
        session(['userdata.id' => 7, 'currentProject' => self::SESSION_PROJECT]);
        $service = $this->twoProjectService($this->article(42, 'draft', 3));

        $this->assertFalse($service->getEditableArticle(42));
    }

    public function test_get_article_by_id_reads_from_the_articles_own_project(): void
    {
        session(['userdata.id' => 7, 'currentProject' => self::SESSION_PROJECT]);
        $article = $this->article(42, 'published', 3);
        $service = $this->twoProjectService($article);

        $this->assertSame($article, $service->getArticleById(42));
        $this->assertSame([[42, self::ARTICLE_PROJECT]], $this->articleReads);
        $this->assertSame([['wiki.view', self::ARTICLE_PROJECT]], $this->authorized);
    }

    public function test_get_article_by_id_does_not_fall_back_to_the_featured_article(): void
    {
        session(['userdata.id' => 7, 'currentProject' => self::SESSION_PROJECT]);
        $service = $this->twoProjectService($this->article(42, 'published', 3));

        $this->assertFalse($service->getArticleById(999));
        $this->assertSame([], $this->articleReads);
    }

    public function test_get_article_by_id_is_refused_without_access_to_its_project(): void
    {
        session(['userdata.id' => 7, 'currentProject' => self::SESSION_PROJECT]);
        $service = $this->twoProjectService($this->article(42, 'published', 3), allow: false);

        $this->expectException(AuthorizationException::class);

        $service->getArticleById(42);
    }

    public function test_get_article_by_id_hides_another_users_draft(): void
    {
        session(['userdata.id' => 7, 'currentProject' => self::SESSION_PROJECT]);
        $service = $this->twoProjectService($this->article(42, 'draft', 3));

        $this->assertFalse($service->getArticleById(42));
    }

    // ---------------------------------------------------------------------
    // Mutations: authorize against the entity's real project before writing.
    // ---------------------------------------------------------------------

    public function test_create_article_is_denied_without_create_permission(): void
    {
        $service = $this->makeService(wikiRepo: $this->make(WikiRepository::class, [
            // createArticle resolves the project from the target wiki (canvasId) to authorize.
            'getWiki' => fn () => $this->make(WikiModel::class, ['id' => 3, 'projectId' => 9]),
            'createArticle' => function (): never {
                throw new \RuntimeException('create must not be reached when denied');
            },
        ]));
        $service->setPermissionService($this->denyingPermissions());

        $this->expectException(AuthorizationException::class);

        $article = new Article;
        $article->canvasId = 3;
        $service->createArticle($article);
    }

    public function test_create_article_fails_closed_when_canvas_is_not_a_wiki(): void
    {
        // canvasId does not resolve to a wiki -> refuse before authorize, never write (no falling
        // back to the session project, which would let a foreign/non-wiki canvasId be created).
        $created = false;
        $service = $this->makeService(wikiRepo: $this->make(WikiRepository::class, [
            'getWiki' => fn (): bool => false,
            'createArticle' => function () use (&$created): string {
                $created = true;

                return '1';
            },
        ]));
        $service->setPermissionService($this->allowingPermissions());

        $article = new Article;
        $article->canvasId = 999;

        $this->assertFalse($service->createArticle($article));
        $this->assertFalse($created, 'A non-wiki canvasId must never create an article');
    }

    public function test_update_article_is_denied_without_edit_permission(): void
    {
        $service = $this->makeService(wikiRepo: $this->make(WikiRepository::class, [
            'getArticleProjectId' => fn (): int => 9,
            'updateArticle' => function (): never {
                throw new \RuntimeException('update must not be reached when denied');
            },
        ]));
        $service->setPermissionService($this->denyingPermissions());

        $this->expectException(AuthorizationException::class);

        $article = new Article;
        $article->id = 42;
        $service->updateArticle($article);
    }

    public function test_create_wiki_is_denied_without_create_permission(): void
    {
        $service = $this->makeService(wikiRepo: $this->make(WikiRepository::class, [
            'createWiki' => function (): never {
                throw new \RuntimeException('create must not be reached when denied');
            },
        ]));
        $service->setPermissionService($this->denyingPermissions());

        $this->expectException(AuthorizationException::class);

        $wiki = new WikiModel;
        $wiki->projectId = 9;
        $service->createWiki($wiki);
    }

    public function test_update_article_returns_false_for_unknown_id_without_authorizing(): void
    {
        // FAIL CLOSED: zp_canvas_items is a shared table (one id sequence across all canvas types),
        // so an unresolved project (non-article / unknown id) must refuse BEFORE authorize and never
        // reach the repo write — otherwise a non-article id would overwrite a goal/SWOT/risk row.
        $authorizeCalls = 0;
        $service = $this->makeService(wikiRepo: $this->make(WikiRepository::class, [
            'getArticleProjectId' => fn (): null => null,
            'updateArticle' => function (): bool {
                throw new \RuntimeException('update must not run for an unresolved/non-article id');
            },
        ]));
        $service->setPermissionService($this->make(PermissionService::class, [
            'authorize' => function () use (&$authorizeCalls): void {
                $authorizeCalls++;
            },
        ]));

        $article = new Article;
        $article->id = 999;

        $this->assertFalse($service->updateArticle($article));
        $this->assertSame(0, $authorizeCalls, 'A non-article id must short-circuit before authorize');
    }

    public function test_update_wiki_returns_false_for_unknown_wiki_without_authorizing(): void
    {
        // FAIL CLOSED: zp_canvas is shared across canvas types, so a non-wiki / unknown id must
        // refuse BEFORE authorize and never reach the repo title write.
        $authorizeCalls = 0;
        $service = $this->makeService(wikiRepo: $this->make(WikiRepository::class, [
            'getWiki' => fn (): bool => false,
            'updateWiki' => function (): bool {
                throw new \RuntimeException('update must not run for a non-wiki id');
            },
        ]));
        $service->setPermissionService($this->make(PermissionService::class, [
            'authorize' => function () use (&$authorizeCalls): void {
                $authorizeCalls++;
            },
        ]));

        $wiki = new WikiModel;

        $this->assertFalse($service->updateWiki($wiki, 999));
        $this->assertSame(0, $authorizeCalls, 'A non-wiki id must short-circuit before authorize');
    }

    // ---------------------------------------------------------------------
    // Delete: new service methods that fence the previously controller->repo IDOR.
    // ---------------------------------------------------------------------

    public function test_delete_article_is_denied_and_does_not_delete_without_permission(): void
    {
        $service = $this->makeService(wikiRepo: $this->make(WikiRepository::class, [
            'getArticleProjectId' => fn (): int => 9,
            'delArticle' => function (): never {
                throw new \RuntimeException('delete must not be reached when denied');
            },
        ]));
        $service->setPermissionService($this->denyingPermissions());

        $this->expectException(AuthorizationException::class);

        $service->deleteArticle(42);
    }

    public function test_delete_article_deletes_and_audits_when_authorized(): void
    {
        $deletedId = null;
        $auditedAction = null;

        $service = $this->makeService(
            wikiRepo: $this->make(WikiRepository::class, [
                'getArticleProjectId' => fn (): int => 9,
                'getArticle' => fn (): Article => $this->article(42, 'published', 3),
                'hasSubArticles' => fn (): bool => false,
                'delArticle' => function ($id) use (&$deletedId): void {
                    $deletedId = $id;
                },
            ]),
            auditRepo: $this->make(AuditRepository::class, [
                // Accept the full storeEvent signature (variadic) — deleteArticle calls it with
                // several named args; only the action is asserted.
                'storeEvent' => function (string $action, ...$rest) use (&$auditedAction): void {
                    $auditedAction = $action;
                },
            ]),
        );
        $service->setPermissionService($this->allowingPermissions());

        $this->assertTrue($service->deleteArticle(42));
        $this->assertSame(42, $deletedId);
        $this->assertSame('article.delete', $auditedAction);
    }

    public function test_delete_article_returns_false_for_unknown_id_without_authorizing(): void
    {
        $authorizeCalls = 0;
        $service = $this->makeService(wikiRepo: $this->make(WikiRepository::class, [
            'getArticleProjectId' => fn (): null => null,
            'delArticle' => function (): never {
                throw new \RuntimeException('delete must not run for a non-existent article');
            },
        ]));
        $service->setPermissionService($this->make(PermissionService::class, [
            'authorize' => function () use (&$authorizeCalls): void {
                $authorizeCalls++;
            },
        ]));

        $this->assertFalse($service->deleteArticle(999));
        $this->assertSame(0, $authorizeCalls);
    }

    public function test_delete_wiki_is_denied_without_permission(): void
    {
        $service = $this->makeService(wikiRepo: $this->make(WikiRepository::class, [
            'getWiki' => fn () => $this->make(WikiModel::class, ['id' => 3, 'projectId' => 9]),
            'delWiki' => function (): never {
                throw new \RuntimeException('delete must not be reached when denied');
            },
        ]));
        $service->setPermissionService($this->denyingPermissions());

        $this->expectException(AuthorizationException::class);

        $service->deleteWiki(3);
    }

    public function test_get_article_project_id_authorizes_view_against_the_articles_own_project(): void
    {
        $authorizedProjectId = null;
        $service = $this->makeService(wikiRepo: $this->make(WikiRepository::class, [
            'getArticleProjectId' => fn (): int => 9,
        ]));
        $service->setPermissionService($this->make(PermissionService::class, [
            'authorize' => function ($permission, $projectId = null) use (&$authorizedProjectId): void {
                $authorizedProjectId = $projectId;
            },
        ]));

        $this->assertSame(9, $service->getArticleProjectId(42));
        $this->assertSame(9, $authorizedProjectId);
    }

    public function test_get_article_project_id_is_denied_when_user_cannot_view_the_project(): void
    {
        $service = $this->makeService(wikiRepo: $this->make(WikiRepository::class, [
            'getArticleProjectId' => fn (): int => 9,
        ]));
        $service->setPermissionService($this->denyingPermissions());

        $this->expectException(AuthorizationException::class);

        $service->getArticleProjectId(42);
    }

    public function test_get_article_project_id_returns_null_for_unknown_id(): void
    {
        $service = $this->makeService(wikiRepo: $this->make(WikiRepository::class, [
            'getArticleProjectId' => fn (): null => null,
        ]));
        $service->setPermissionService($this->denyingPermissions());

        $this->assertNull($service->getArticleProjectId(999));
    }

    // ---------------------------------------------------------------------
    // Drafts (#4056): what the user cannot open, they cannot change or delete either.
    // ---------------------------------------------------------------------

    public function test_update_article_refuses_another_users_draft(): void
    {
        session(['userdata.id' => 7]);
        $repo = $this->make(WikiRepository::class, [
            'getArticle' => fn (): Article => $this->article(42, 'draft', 3),
            'getArticleProjectId' => fn (): int => 9,
            'updateArticle' => fn (): never => $this->fail('another user\'s draft must not be overwritten'),
        ]);
        $service = $this->makeService(wikiRepo: $repo);
        $service->setPermissionService($this->allowingPermissions());

        $article = new Article;
        $article->id = 42;
        $article->title = 'Overwritten';

        $this->assertFalse($service->updateArticle($article));
    }

    public function test_update_article_saves_own_draft_and_published_articles(): void
    {
        foreach ([[3, 'draft'], [7, 'published'], [7, null]] as [$userId, $status]) {
            session(['userdata.id' => $userId]);
            $saved = false;
            $existing = $this->article(42, 'published', 3);
            $existing->status = $status;
            $repo = $this->make(WikiRepository::class, [
                'getArticle' => fn (): Article => $existing,
                'getArticleProjectId' => fn (): int => 9,
                'updateArticle' => function () use (&$saved): bool {
                    $saved = true;

                    return true;
                },
            ]);
            $service = $this->makeService(wikiRepo: $repo);
            $service->setPermissionService($this->allowingPermissions());

            $article = new Article;
            $article->id = 42;

            $this->assertTrue($service->updateArticle($article), "user $userId, status ".var_export($status, true));
            $this->assertTrue($saved);
        }
    }

    /**
     * appendToArticle() adds to the end and keeps what's there, with updateArticle()'s checks:
     * another person's draft and an unknown id are refused, and empty content writes nothing.
     */
    public function test_append_to_article_adds_to_the_end_with_the_update_checks(): void
    {
        session(['userdata.id' => 7]);
        $appended = [];
        $existing = $this->article(42, 'published', 3);
        $existing->title = 'Guest list';
        $existing->description = '<p>Ana</p>';
        $repo = $this->make(WikiRepository::class, [
            'getArticle' => fn (int $id): Article|false => $id === 42 ? $existing : false,
            'getArticleProjectId' => fn (int $id): ?int => $id === 42 ? 9 : null,
            // One UPDATE that only adds to the description, never a read-modify-write of the row.
            'appendToArticleDescription' => function (int $id, string $content) use (&$appended): bool {
                $appended[] = [$id, $content];

                return true;
            },
            'updateArticle' => fn (): never => $this->fail('the whole row must not be rewritten'),
        ]);
        $history = [];
        session(['currentProject' => 0]);
        $service = $this->makeService(wikiRepo: $repo, auditRepo: $this->make(AuditRepository::class, [
            'storeEvent' => function (string $action, $values, $entity, $entityId, $userId, $projectId) use (&$history): void {
                $history[] = [$action, $projectId];
            },
        ]));
        $service->setPermissionService($this->allowingPermissions());

        $this->assertTrue($service->appendToArticle(42, '<p>Ben</p>'));
        $this->assertSame([[42, '<p>Ben</p>']], $appended);
        $this->assertTrue($service->appendToArticle(42, "Cara\nDan"));
        $this->assertSame([42, '<p>Cara<br>Dan</p>'], $appended[1], 'plain text keeps its line breaks');
        $this->assertNotSame([], $history, 'the change is recorded in the history');
        $this->assertSame([9], array_values(array_unique(array_column($history, 1))), 'under the doc\'s own project, not the session\'s');
        $this->assertSame('<p>Ana</p>', $existing->description, 'the loaded article is not changed in place');

        $this->assertFalse($service->appendToArticle(42, '  '));
        $this->assertFalse($service->appendToArticle(99, '<p>Ben</p>'));

        $existing->status = 'draft';
        $this->assertFalse($service->appendToArticle(42, '<p>Ben</p>'));
        $this->assertCount(2, $appended, 'nothing more after the refusals');
    }

    /**
     * The docs tree only follows parents within a notebook, so a new doc's parent has to be a doc
     * the user can see in the same notebook.
     */
    public function test_a_new_doc_keeps_plain_text_formatting_and_editor_html(): void
    {
        session(['userdata.id' => 7]);
        $created = [];
        $repo = $this->make(WikiRepository::class, [
            'getWiki' => fn (int $id) => $this->make(WikiModel::class, ['id' => $id, 'projectId' => 9]),
            'createArticle' => function (Article $article) use (&$created): string {
                $created[] = $article->description;

                return '50';
            },
        ]);
        $service = $this->makeService(wikiRepo: $repo, auditRepo: $this->make(AuditRepository::class, ['storeEvent' => fn (): null => null]));
        $service->setPermissionService($this->allowingPermissions());

        foreach (["Packing list\n- tent\n- stove", '<p>From the editor</p>'] as $description) {
            $doc = new Article;
            $doc->canvasId = 3;
            $doc->title = 'Trip';
            $doc->description = $description;
            $service->createArticle($doc);
        }

        $this->assertStringContainsString('<li>tent</li>', $created[0]);
        $this->assertSame('<p>From the editor</p>', $created[1]);
    }

    public function test_create_article_refuses_a_parent_from_another_notebook(): void
    {
        session(['userdata.id' => 7]);
        $parent = $this->article(41, 'published', 7);
        $parent->canvasId = 3;
        $created = [];
        $repo = $this->make(WikiRepository::class, [
            'getWiki' => fn (int $id) => $this->make(WikiModel::class, ['id' => $id, 'projectId' => 9]),
            'getArticleProjectId' => fn (): int => 9,
            'getArticle' => fn (int $id): Article|false => $id === 41 ? $parent : false,
            'createArticle' => function (Article $article) use (&$created): string {
                $created[] = $article->title;

                return '50';
            },
        ]);
        $service = $this->makeService(wikiRepo: $repo, auditRepo: $this->make(AuditRepository::class, ['storeEvent' => fn (): null => null]));
        $service->setPermissionService($this->allowingPermissions());

        $sameNotebook = new Article;
        $sameNotebook->canvasId = 3;
        $sameNotebook->parent = 41;
        $sameNotebook->title = 'Menu';
        $this->assertSame('50', $service->createArticle($sameNotebook));

        $otherNotebook = clone $sameNotebook;
        $otherNotebook->canvasId = 4;
        $otherNotebook->title = 'Lost';
        $negative = clone $sameNotebook;
        $negative->parent = -1;
        $negative->title = 'Nowhere';
        foreach ([$otherNotebook, $negative] as $article) {
            try {
                $service->createArticle($article);
                $this->fail('Expected the parent of '.$article->title.' to be refused.');
            } catch (ValidationException) {
            }
        }
        $this->assertSame(['Menu'], $created);
    }

    public function test_delete_article_refuses_another_users_draft(): void
    {
        session(['userdata.id' => 7]);
        $repo = $this->make(WikiRepository::class, [
            'getArticle' => fn (): Article => $this->article(42, 'draft', 3),
            'getArticleProjectId' => fn (): int => 9,
            'delArticle' => fn (): never => $this->fail('another user\'s draft must not be deleted'),
        ]);
        $service = $this->makeService(wikiRepo: $repo);
        $service->setPermissionService($this->allowingPermissions());

        $this->assertFalse($service->deleteArticle(42));
    }

    public function test_is_article_visible_to_current_user_follows_the_draft_rule(): void
    {
        session(['userdata.id' => 7]);

        $visibility = function (?Article $article): bool {
            $service = $this->makeService(wikiRepo: $this->make(WikiRepository::class, [
                'getArticle' => fn (): Article|false => $article ?? false,
                'getArticleProjectId' => fn (): ?int => $article ? 9 : null,
            ]));

            return $service->isArticleVisibleToCurrentUser(42);
        };

        $templateArticle = $this->article(42, 'published', 3);
        $templateArticle->status = null;

        $this->assertFalse($visibility($this->article(42, 'draft', 3)), 'another user\'s draft');
        $this->assertTrue($visibility($this->article(42, 'draft', 7)), 'own draft');
        $this->assertTrue($visibility($this->article(42, 'published', 3)), 'published');
        $this->assertTrue($visibility($templateArticle), 'no status (created from a template)');
        $this->assertFalse($visibility(null), 'unknown id');
    }

    /**
     * A doc with sub-docs isn't deleted: they'd be left without a parent, outside the docs tree.
     */
    public function test_delete_article_refuses_a_doc_with_sub_docs(): void
    {
        $service = $this->makeService(wikiRepo: $this->make(WikiRepository::class, [
            'getArticleProjectId' => fn (): int => 9,
            'getArticle' => fn (): Article => $this->article(42, 'published', 3),
            'hasSubArticles' => fn (): bool => true,
            'delArticle' => fn (): never => $this->fail('a doc with sub-docs must not be deleted'),
        ]));
        $service->setPermissionService($this->allowingPermissions());

        try {
            $service->deleteArticle(42);
            $this->fail('Expected the delete to be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('id', $e->getErrorData());
        }
    }

    /**
     * editArticle() changes only the given fields, keeps the rest, records the change, and has
     * updateArticle()'s checks.
     */
    public function test_edit_article_changes_only_the_given_fields(): void
    {
        session(['userdata.id' => 7]);
        $existing = $this->docIn(42, canvasId: 3, parent: 0, title: 'Guest list', description: '<p>Ana</p>', tags: 'wedding');
        $saved = [];
        $history = [];
        $service = $this->makeService(
            wikiRepo: $this->make(WikiRepository::class, [
                'getArticleProjectId' => fn (int $id): ?int => $id === 42 ? 9 : null,
                'getArticle' => fn (int $id): Article|false => $id === 42 ? $existing : false,
                'updateArticle' => fn (): never => $this->fail('the whole row must not be rewritten'),
                'updateArticleFields' => function (int $id, array $fields) use (&$saved): bool {
                    $saved[] = $fields;

                    return true;
                },
            ]),
            auditRepo: $this->make(AuditRepository::class, [
                'storeEvent' => function (string $action, ...$rest) use (&$history): void {
                    $history[] = $action;
                },
            ]),
        );
        $service->setPermissionService($this->allowingPermissions());

        $this->assertTrue($service->editArticle(42, ['title' => ' Guests ', 'status' => 'draft']));
        $this->assertSame(['title' => 'Guests', 'status' => 'draft'], $saved[0], 'only the given columns are written');
        $this->assertSame(['article.title', 'article.status'], $history, 'no false history for empty icon or tags');
        $this->assertSame('Guest list', $existing->title, 'the loaded article is not changed in place');

        $this->assertFalse($service->editArticle(99, ['title' => 'Nope']), 'unknown id');

        foreach ([['title' => '  '], ['status' => 'archived']] as $bad) {
            try {
                $service->editArticle(42, $bad);
                $this->fail('Expected '.json_encode($bad).' to be refused');
            } catch (ValidationException $e) {
                $this->assertNotSame([], $e->getErrorData());
            }
        }
        $this->assertCount(1, $saved);

        $existing->status = 'draft';
        $existing->author = 3;
        $this->assertFalse($service->editArticle(42, ['title' => 'Mine now']), 'another user\'s draft');
    }

    /**
     * A doc can move to the top level or under another doc in its notebook, never into another
     * notebook or below itself.
     */
    public function test_edit_article_moves_only_within_its_notebook_and_not_below_itself(): void
    {
        session(['userdata.id' => 7]);
        $docs = [
            42 => $this->docIn(42, canvasId: 3, parent: 0),
            43 => $this->docIn(43, canvasId: 3, parent: 42),
            44 => $this->docIn(44, canvasId: 3, parent: 0),
            50 => $this->docIn(50, canvasId: 8, parent: 0),
        ];
        $parents = [];
        $service = $this->makeService(
            wikiRepo: $this->make(WikiRepository::class, [
                'getArticleProjectId' => fn (int $id): ?int => isset($docs[$id]) ? 9 : null,
                'getArticle' => fn (int $id): Article|false => $docs[$id] ?? false,
                'updateArticleFields' => function (int $id, array $fields) use (&$parents): bool {
                    $parents[] = $fields['parent'];

                    return true;
                },
            ]),
            auditRepo: $this->make(AuditRepository::class, ['storeEvent' => fn (): null => null]),
        );
        $service->setPermissionService($this->allowingPermissions());

        $this->assertTrue($service->editArticle(42, ['parent' => 44]));
        $this->assertTrue($service->editArticle(43, ['parent' => 0]));
        $this->assertSame([44, 0], $parents);

        foreach ([[42, 50, 'another notebook'], [42, 43, 'its own sub-doc'], [42, 42, 'itself'], [42, 999, 'unknown doc']] as [$id, $parent, $case]) {
            try {
                $service->editArticle($id, ['parent' => $parent]);
                $this->fail("Expected a move under {$case} to be refused");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('parent', $e->getErrorData(), $case);
            }
        }
        $this->assertCount(2, $parents);
    }

    /**
     * The cycle check walks all the way up: a sub-doc 150 levels down is still refused, and a
     * loop already in the data doesn't hang the walk.
     */
    public function test_edit_article_refuses_a_deep_descendant_and_a_loop_in_the_data(): void
    {
        session(['userdata.id' => 7]);
        $docs = [42 => $this->docIn(42, canvasId: 3, parent: 0)];
        for ($id = 43; $id < 193; $id++) {
            $docs[$id] = $this->docIn($id, canvasId: 3, parent: $id - 1);
        }
        $docs[300] = $this->docIn(300, canvasId: 3, parent: 301);
        $docs[301] = $this->docIn(301, canvasId: 3, parent: 300);
        $service = $this->makeService(wikiRepo: $this->make(WikiRepository::class, [
            'getArticleProjectId' => fn (int $id): ?int => isset($docs[$id]) ? 9 : null,
            'getArticle' => fn (int $id): Article|false => $docs[$id] ?? false,
            'updateArticleFields' => fn (): never => $this->fail('no cycle may be saved'),
        ]));
        $service->setPermissionService($this->allowingPermissions());

        foreach ([192, 300] as $parent) {
            try {
                $service->editArticle(42, ['parent' => $parent]);
                $this->fail("Expected a move under {$parent} to be refused");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('parent', $e->getErrorData());
            }
        }
    }

    public function test_edit_article_returns_false_when_the_doc_was_deleted_meanwhile(): void
    {
        session(['userdata.id' => 7]);
        $service = $this->makeService(
            wikiRepo: $this->make(WikiRepository::class, [
                'getArticleProjectId' => fn (): int => 9,
                'getArticle' => fn (): Article => $this->docIn(42, canvasId: 3, parent: 0),
                'updateArticleFields' => fn (): bool => false,
            ]),
            auditRepo: $this->make(AuditRepository::class, ['storeEvent' => fn (): never => $this->fail('no history for a doc that is gone')]),
        );
        $service->setPermissionService($this->allowingPermissions());

        $this->assertFalse($service->editArticle(42, ['title' => 'Guests']));
    }

    /**
     * editArticle() is @api: values of the wrong kind, unknown fields and an empty change are
     * refused before anything is read or written.
     */
    public function test_edit_article_refuses_values_of_the_wrong_kind(): void
    {
        session(['userdata.id' => 7]);
        $service = $this->makeService(wikiRepo: $this->make(WikiRepository::class, [
            'getArticleProjectId' => fn (): int => 9,
            'getArticle' => fn (): Article => $this->docIn(42, canvasId: 3, parent: 0),
            'updateArticleFields' => fn (): never => $this->fail('nothing may be written'),
        ]));
        $service->setPermissionService($this->allowingPermissions());

        foreach ([
            [['parent' => 'abc'], 'parent'],
            [['parent' => null], 'parent'],
            [['parent' => '12.9'], 'parent'],
            [['parent' => -1], 'parent'],
            [['title' => ['Guests']], 'title'],
            [['description' => 42], 'description'],
            [['content' => '<p>x</p>'], 'changes'],
            [[], 'changes'],
        ] as [$changes, $key]) {
            try {
                $service->editArticle(42, $changes);
                $this->fail('Expected '.json_encode($changes).' to be refused');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($key, $e->getErrorData(), json_encode($changes));
            }
        }
    }

    private function docIn(int $id, int $canvasId, int $parent, string $title = 'Doc', string $description = '', string $tags = ''): Article
    {
        $doc = $this->article($id, 'published', 7);
        $doc->canvasId = $canvasId;
        $doc->parent = $parent;
        $doc->title = $title;
        $doc->description = $description;
        $doc->tags = $tags;

        return $doc;
    }
}
