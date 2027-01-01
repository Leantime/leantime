<?php

namespace Unit\app\Domain\Wiki\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Wiki\Models\Article;
use Leantime\Domain\Wiki\Models\Wiki as WikiModel;
use Leantime\Domain\Wiki\Services\Wiki;
use Leantime\Domain\Wiki\Tools\AppendToDocTool;
use Leantime\Domain\Wiki\Tools\CreateDocTool;
use Leantime\Domain\Wiki\Tools\DeleteDocTool;
use Leantime\Domain\Wiki\Tools\EditDocTool;
use Leantime\Domain\Wiki\Tools\GetDocsTool;
use Leantime\Domain\Wiki\Tools\GetDocTool;
use Unit\TestCase;

/**
 * The doc tools wrap the Wiki service's @api methods. Permission, drafts and the article's real
 * project are the service's job.
 */
final class DocToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    protected function setUp(): void
    {
        parent::setUp();
        session(['userdata.id' => 5]);
    }

    public function test_docs_are_listed_by_notebook(): void
    {
        $wiki = $this->make(Wiki::class, [
            'getAllProjectWikis' => fn (): array => [$this->notebook(3, 'Wedding')],
            'getAllWikiHeadlines' => fn (): array => [$this->doc(41, 'Guest list'), $this->doc(42, 'Menu', parent: 41)],
        ]);

        $text = (string) (new GetDocsTool($wiki))->handle(new Request(['projectId' => 9]))->content();

        $this->assertStringContainsString('Notebook: Wedding (notebookId 3)', $text);
        $this->assertStringContainsString('- Guest list (id 41)', $text);
        $this->assertStringContainsString('- Menu (id 42, under doc 41)', $text);
    }

    public function test_get_doc_refuses_the_featured_fallback(): void
    {
        // getArticle() returns the featured doc when the id isn't found: that's not the doc asked for.
        $wiki = $this->make(Wiki::class, ['getArticle' => fn (): Article => $this->doc(1, 'Welcome')]);

        $this->assertTrue((new GetDocTool($wiki))->handle(new Request(['projectId' => 9, 'id' => 41]))->isError());
    }

    public function test_create_doc_uses_the_first_notebook_and_publishes_by_default(): void
    {
        $created = null;
        $wiki = $this->make(Wiki::class, [
            'getAllProjectWikis' => fn (): array => [$this->notebook(3, 'Default')],
            'createArticle' => function (Article $article) use (&$created): string {
                $created = $article;

                return '41';
            },
        ]);

        $text = (string) (new CreateDocTool($wiki))->handle(new Request(['projectId' => 9, 'title' => 'Packing list', 'content' => '<ul><li>Tent</li></ul>']))->content();

        $this->assertSame(3, $created->canvasId);
        $this->assertSame('published', $created->status);
        $this->assertSame('<ul><li>Tent</li></ul>', $created->description);
        $this->assertStringContainsString('ID: 41', $text);
    }

    public function test_create_doc_refuses_a_notebook_from_another_project(): void
    {
        $wiki = $this->make(Wiki::class, [
            'getWiki' => fn (): WikiModel => $this->notebookIn(3, projectId: 12),
            'createArticle' => fn (): never => $this->fail('nothing may be created in another project'),
        ]);

        $response = (new CreateDocTool($wiki))->handle(new Request(['projectId' => 9, 'notebookId' => 3, 'title' => 'Guest list']));

        $this->assertTrue($response->isError());
    }

    public function test_append_passes_the_content_to_the_service(): void
    {
        $calls = [];
        $wiki = $this->make(Wiki::class, ['appendToArticle' => function (int $id, string $content) use (&$calls): bool {
            $calls[] = [$id, $content];

            return true;
        }]);

        $this->assertFalse((new AppendToDocTool($wiki))->handle(new Request(['id' => 41, 'content' => '<p>Ben</p>']))->isError());
        $this->assertTrue((new AppendToDocTool($wiki))->handle(new Request(['id' => 41, 'content' => ' ']))->isError());
        $this->assertSame([[41, '<p>Ben</p>']], $calls);
    }

    public function test_edit_doc_passes_only_the_given_fields(): void
    {
        $calls = [];
        $wiki = $this->make(Wiki::class, ['editArticle' => function (int $id, array $changes) use (&$calls): bool {
            $calls[] = [$id, $changes];

            return $id === 41;
        }]);
        $tool = new EditDocTool($wiki);

        $this->assertSame('Saved doc 41.', (string) $tool->handle(new Request(['id' => 41, 'title' => 'Guests', 'content' => '<p>Ana, Ben</p>', 'parentId' => 0]))->content());
        $this->assertSame([41, ['title' => 'Guests', 'description' => '<p>Ana, Ben</p>', 'parent' => 0]], $calls[0]);

        $this->assertTrue($tool->handle(new Request(['id' => 99, 'title' => 'Nope']))->isError(), 'unknown or not editable');
        $this->assertSame('Give at least one of title, content, tags, status or parentId.', (string) $tool->handle(new Request(['id' => 41]))->content());
        $this->assertTrue($tool->handle(new Request(['id' => 'forty-one', 'title' => 'x']))->isError());
        $this->assertTrue($tool->handle(new Request(['id' => 41, 'content' => ['<p>a</p>']]))->isError());
        $this->assertTrue($tool->handle(new Request(['id' => 41, 'parentId' => -1]))->isError());
        $this->assertCount(2, $calls, 'bad input never reaches the service');
    }

    public function test_edit_and_delete_return_the_services_refusal(): void
    {
        $refusal = new ValidationException(['id' => ['This doc has sub-docs. Move or delete them first.']], 'This doc has sub-docs. Move or delete them first.');
        $wiki = $this->make(Wiki::class, [
            'deleteArticle' => fn (): never => throw $refusal,
            'editArticle' => fn (): never => throw new ValidationException(['parent' => ['The parent doc has to be another doc in the same notebook.']], 'The parent doc has to be another doc in the same notebook.'),
        ]);

        $deleted = (new DeleteDocTool($wiki))->handle(new Request(['id' => 41, 'confirm' => true]));
        $this->assertTrue($deleted->isError());
        $this->assertSame('This doc has sub-docs. Move or delete them first.', (string) $deleted->content());

        $moved = (new EditDocTool($wiki))->handle(new Request(['id' => 41, 'parentId' => 50]));
        $this->assertTrue($moved->isError());
        $this->assertStringStartsWith('The parent doc has to be', (string) $moved->content());
    }

    public function test_delete_doc_needs_confirm_and_says_what_happened(): void
    {
        $deleted = [];
        $wiki = $this->make(Wiki::class, ['deleteArticle' => function (int $id) use (&$deleted): bool {
            $deleted[] = $id;

            return $id === 41;
        }]);
        $tool = new DeleteDocTool($wiki);

        foreach ([['id' => 41], ['id' => 41, 'confirm' => 'true'], ['id' => 41, 'confirm' => false]] as $unconfirmed) {
            $response = $tool->handle(new Request($unconfirmed));
            $this->assertTrue($response->isError());
            $this->assertStringStartsWith('Nothing was deleted.', (string) $response->content());
        }
        $this->assertSame([], $deleted);

        $this->assertSame('Deleted doc 41.', (string) $tool->handle(new Request(['id' => 41, 'confirm' => true]))->content());
        $this->assertTrue($tool->handle(new Request(['id' => 99, 'confirm' => true]))->isError());
        $this->assertStringContainsString('Nothing is deleted without confirm: true.', $tool->description());
    }

    public function test_doc_edit_and_delete_descriptions_state_facts_without_naming_tools(): void
    {
        $wiki = $this->make(Wiki::class);
        foreach ([new EditDocTool($wiki), new DeleteDocTool($wiki)] as $tool) {
            $schema = json_encode($tool->toArray());
            $this->assertDoesNotMatchRegularExpression('/\b(get|create|edit|appendTo|delete)Docs?\b/', $tool->description());
            $this->assertStringNotContainsString('getDocs', $schema);
            $this->assertStringNotContainsString('appendToDoc', $schema);
        }
    }

    private function notebook(int $id, string $title): WikiModel
    {
        $notebook = new WikiModel;
        $notebook->id = $id;
        $notebook->title = $title;

        return $notebook;
    }

    private function notebookIn(int $id, int $projectId): WikiModel
    {
        $notebook = $this->notebook($id, 'Notebook');
        $notebook->projectId = $projectId;

        return $notebook;
    }

    private function doc(int $id, string $title, int $parent = 0): Article
    {
        $doc = new Article;
        $doc->id = $id;
        $doc->title = $title;
        $doc->parent = $parent;
        $doc->status = 'published';

        return $doc;
    }
}
