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
use Leantime\Domain\Wiki\Services\Wiki as WikiService;
use Unit\TestCase;

/**
 * A comment on a doc is added to that doc, with the doc itself (and so its own project) handed to
 * the comment service, even when another tab opened a different project.
 */
final class ShowCommentTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var list<array{0: string, 1: int, 2: mixed}> addComment($module,,) */
    private array $comments = [];

    /** @var list<int> */
    private array $deleted = [];

    /** @var list<array{0: string, 1: int}> */
    private array $edited = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->comments = [];
        $this->deleted = [];
        $this->edited = [];
        session(['currentProject' => 5, 'userdata.id' => 3]);
    }

    protected function tearDown(): void
    {
        unset($_GET['id']);
        $_POST = [];

        parent::tearDown();
    }

    private function postComment(\Closure $getArticleById, array $post = ['comment' => '1']): void
    {
        app()->instance(WikiService::class, $this->make(WikiService::class, [
            'getArticleById' => $getArticleById,
            'getArticle' => function (): never {
                throw new \RuntimeException('commenting must not look the article up through the session project');
            },
        ]));
        app()->instance(CommentService::class, $this->make(CommentService::class, [
            'addComment' => function ($values, $module, $entityId, $entity): int {
                $this->comments[] = [$module, $entityId, $entity];

                return 1;
            },
            'editComment' => function (array $values, int $id): bool {
                $this->edited[] = [$values['text'], $id];

                return true;
            },
            'deleteComment' => function ($id): bool {
                $this->deleted[] = $id;

                return true;
            },
        ]));
        app()->instance(TicketService::class, $this->make(TicketService::class));
        // The page may also ask for the project service (#4357's openForPageLoad); a plain stub
        // keeps this test the same with or without it.
        app()->instance(ProjectService::class, $this->make(ProjectService::class));

        $language = $this->createMock(Language::class);
        $language->method('__')->willReturnArgument(0);

        $_GET['id'] = '42';
        $_POST = $post;
        (new Show($this->createMock(IncomingRequest::class), $this->createMock(Template::class), $language))->post([]);
    }

    public function test_comment_is_added_to_the_doc_with_its_own_project(): void
    {
        $article = new Article;
        $article->id = 42;
        $article->projectId = 9;

        $this->postComment(fn (int $id): Article|bool => $id === 42 ? $article : false);

        $this->assertCount(1, $this->comments);
        $this->assertSame(['article', 42], [$this->comments[0][0], $this->comments[0][1]]);
        $this->assertSame(9, $this->comments[0][2]->projectId);
    }

    public function test_no_comment_without_access_to_the_doc(): void
    {
        $this->postComment(function (): never {
            throw new AuthorizationException;
        });

        $this->assertSame([], $this->comments);
    }

    public function test_a_comment_is_deleted_only_on_a_doc_the_user_can_open(): void
    {
        $this->postComment(function (): never {
            throw new AuthorizationException;
        }, ['delComment' => '17']);
        $this->assertSame([], $this->deleted);

        $article = new Article;
        $article->id = 42;
        $article->projectId = 9;
        $this->postComment(fn (): Article => $article, ['delComment' => '17']);
        $this->assertSame([17], $this->deleted);
    }

    public function test_an_edited_comment_is_changed_and_none_is_added(): void
    {
        $article = new Article;
        $article->id = 42;
        $article->projectId = 9;

        $this->postComment(fn (): Article => $article, ['comment' => '1', 'text' => 'Friday', 'father' => '12', 'edit-comment-helper' => '14']);

        $this->assertSame([['Friday', 14]], $this->edited);
        $this->assertSame([], $this->comments);
    }
}
