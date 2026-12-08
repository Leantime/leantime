<?php

namespace Unit\app\Domain\Wiki\Tools;

use Laravel\Mcp\Request;
use Leantime\Domain\Wiki\Models\Article;
use Leantime\Domain\Wiki\Models\Wiki as WikiModel;
use Leantime\Domain\Wiki\Services\Wiki;
use Leantime\Domain\Wiki\Tools\AppendToDocTool;
use Leantime\Domain\Wiki\Tools\CreateDocTool;
use Leantime\Domain\Wiki\Tools\GetDocsTool;
use Leantime\Domain\Wiki\Tools\GetDocTool;
use Unit\TestCase;

/**
 * The doc tools wrap the Wiki service's @api methods. Permission, drafts and the article's real
 * project are the service's job.
 */
class DocToolsTest extends TestCase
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
            'getAllProjectWikis' => fn () => [$this->notebook(3, 'Wedding')],
            'getAllWikiHeadlines' => fn () => [$this->doc(41, 'Guest list'), $this->doc(42, 'Menu', parent: 41)],
        ]);

        $text = (string) (new GetDocsTool($wiki))->handle(new Request(['projectId' => 9]))->content();

        $this->assertStringContainsString('Notebook: Wedding (notebookId 3)', $text);
        $this->assertStringContainsString('- Guest list (id 41)', $text);
        $this->assertStringContainsString('- Menu (id 42, under doc 41)', $text);
    }

    public function test_get_doc_refuses_the_featured_fallback(): void
    {
        // getArticle() returns the featured doc when the id isn't found: that's not the doc asked for.
        $wiki = $this->make(Wiki::class, ['getArticle' => fn () => $this->doc(1, 'Welcome')]);

        $this->assertTrue((new GetDocTool($wiki))->handle(new Request(['projectId' => 9, 'id' => 41]))->isError());
    }

    public function test_create_doc_uses_the_first_notebook_and_publishes_by_default(): void
    {
        $created = null;
        $wiki = $this->make(Wiki::class, [
            'getAllProjectWikis' => fn () => [$this->notebook(3, 'Default')],
            'createArticle' => function (Article $article) use (&$created) {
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
            'getWiki' => fn () => $this->notebookIn(3, projectId: 12),
            'createArticle' => fn () => $this->fail('nothing may be created in another project'),
        ]);

        $response = (new CreateDocTool($wiki))->handle(new Request(['projectId' => 9, 'notebookId' => 3, 'title' => 'Guest list']));

        $this->assertTrue($response->isError());
    }

    public function test_append_passes_the_content_to_the_service(): void
    {
        $calls = [];
        $wiki = $this->make(Wiki::class, ['appendToArticle' => function (int $id, string $content) use (&$calls) {
            $calls[] = [$id, $content];

            return true;
        }]);

        $this->assertFalse((new AppendToDocTool($wiki))->handle(new Request(['id' => 41, 'content' => '<p>Ben</p>']))->isError());
        $this->assertTrue((new AppendToDocTool($wiki))->handle(new Request(['id' => 41, 'content' => ' ']))->isError());
        $this->assertSame([[41, '<p>Ben</p>']], $calls);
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
