<?php

namespace Unit\app\Domain\Wiki\Hxcontrollers;

use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Domain\Wiki\Hxcontrollers\ArticleContent;
use Leantime\Domain\Wiki\Models\Article;
use Leantime\Domain\Wiki\Services\Wiki as WikiService;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * The inline editor's save (autosave, title, icon, status) saves to the article it was opened on,
 * read by id from the article's own project. Another tab may have opened a different project: the
 * session project must not decide which article is saved, and an unknown id must never fall back
 * to that project's featured article.
 */
final class ArticleContentTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const SESSION_PROJECT = 5;

    private const ARTICLE_PROJECT = 9;

    /** @var list<array{0: Article, 1: Article|null}> updateArticle() calls */
    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->saved = [];
        session(['currentProject' => self::SESSION_PROJECT, 'userdata.id' => 3]);
    }

    private function article(): Article
    {
        $article = new Article;
        $article->id = 42;
        $article->title = 'Launch plan';
        $article->description = '<p>Old text</p>';
        $article->canvasId = 11;
        $article->tags = 'plan';
        $article->data = 'far fa-file-alt';
        $article->status = 'published';
        $article->milestoneId = 6;
        $article->parent = 40;
        $article->sortindex = 2;
        $article->projectId = self::ARTICLE_PROJECT;

        return $article;
    }

    /**
     * @param  \Closure(int): (Article|false)  $getEditableArticle
     * @param  array<string, string>  $post
     */
    private function save(\Closure $getEditableArticle, array $post = ['description' => '<p>New text</p>']): Response
    {
        $wikiService = $this->make(WikiService::class, [
            'getEditableArticle' => $getEditableArticle,
            // The session-scoped lookup (with its featured-article fallback) must not be used.
            'getArticle' => function (): never {
                throw new \RuntimeException('save must not look the article up through the session project');
            },
            'updateArticle' => function (Article $article, ?Article $existing = null): bool {
                $this->saved[] = [$article, $existing];

                return true;
            },
        ]);

        $request = IncomingRequest::create('/hx/wiki/articleContent/save?articleId=42', 'POST', $post);
        $language = $this->createMock(Language::class);
        $language->method('__')->willReturnArgument(0);

        $controller = (new \ReflectionClass(ArticleContent::class))->newInstanceWithoutConstructor();
        foreach (['incomingRequest' => $request, 'language' => $language] as $property => $value) {
            $reflection = new \ReflectionProperty(ArticleContent::class, $property);
            $reflection->setValue($controller, $value);
        }
        $controller->init($wikiService);

        return $controller->save();
    }

    public function test_saves_to_the_article_when_another_project_is_current(): void
    {
        $requested = [];
        $response = $this->save(function (int $id) use (&$requested): Article {
            $requested[] = $id;

            return $this->article();
        });

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertTrue(json_decode((string) $response->getContent(), true)['success']);
        $this->assertSame([42], $requested);
        $this->assertCount(1, $this->saved);

        [$saved, $existing] = $this->saved[0];
        $this->assertSame(42, $saved->id);
        $this->assertSame('<p>New text</p>', $saved->description);
        // Every field the editor didn't send is kept from this article, not from another one.
        $this->assertSame('Launch plan', $saved->title);
        $this->assertSame(11, $saved->canvasId);
        $this->assertSame('plan', $saved->tags);
        $this->assertSame('far fa-file-alt', $saved->data);
        $this->assertSame('published', $saved->status);
        $this->assertSame(6, $saved->milestoneId);
        $this->assertSame(40, $saved->parent);
        $this->assertSame(42, $existing->id);
    }

    public function test_a_missing_article_is_refused_and_nothing_is_saved(): void
    {
        $response = $this->save(fn (): bool => false);

        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        $this->assertFalse(json_decode((string) $response->getContent(), true)['success']);
        $this->assertSame([], $this->saved);
    }

    public function test_no_edit_rights_is_refused_and_nothing_is_saved(): void
    {
        $response = $this->save(function (): never {
            throw new AuthorizationException;
        });

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        $this->assertFalse(json_decode((string) $response->getContent(), true)['success']);
        $this->assertSame([], $this->saved);
    }
}
