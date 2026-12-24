<?php

namespace Unit\app\Domain\Wiki\Repositories;

use Illuminate\Database\SQLiteConnection;
use Leantime\Domain\Wiki\Repositories\Wiki;
use Unit\TestCase;

/**
 * hasSubArticles() against a real (in-memory) database: only docs in the same notebook count, so a
 * doc in another notebook or project that names this one as parent can't block deleting it.
 */
final class SubArticlesTest extends TestCase
{
    private Wiki $wiki;

    protected function setUp(): void
    {
        parent::setUp();

        $connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $connection->statement('CREATE TABLE zp_canvas_items (id INTEGER PRIMARY KEY, canvasId INTEGER, parent INTEGER, box VARCHAR(50), status VARCHAR(20), author INTEGER)');
        $connection->table('zp_canvas_items')->insert([
            ['id' => 42, 'canvasId' => 3, 'parent' => 0, 'box' => 'article', 'status' => 'published', 'author' => 1],
            ['id' => 43, 'canvasId' => 3, 'parent' => 42, 'box' => 'article', 'status' => 'draft', 'author' => 2],
            ['id' => 44, 'canvasId' => 3, 'parent' => 0, 'box' => 'article', 'status' => 'published', 'author' => 1],
            ['id' => 50, 'canvasId' => 8, 'parent' => 44, 'box' => 'article', 'status' => 'published', 'author' => 3],
            ['id' => 51, 'canvasId' => 3, 'parent' => 44, 'box' => 'goal', 'status' => null, 'author' => 3],
        ]);

        $this->wiki = (new \ReflectionClass(Wiki::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Wiki::class, 'dbConnection'))->setValue($this->wiki, $connection);
    }

    public function test_only_sub_docs_in_the_same_notebook_count(): void
    {
        $this->assertTrue($this->wiki->hasSubArticles(42, 3), 'another author\'s draft below it counts');
        $this->assertFalse($this->wiki->hasSubArticles(44, 3), 'a doc in notebook 8 naming it as parent, and a non-doc item, don\'t');
    }
}
