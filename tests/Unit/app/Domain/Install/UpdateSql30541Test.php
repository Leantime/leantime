<?php

namespace Unit\app\Domain\Install;

use Illuminate\Database\SQLiteConnection;
use Leantime\Domain\Install\Repositories\Install;
use Unit\TestCase;

/**
 * Migration 30541 removes replies orphaned before comment deletion cascaded, including legacy
 * nested replies one pass at a time, without touching intact threads.
 */
class UpdateSql30541Test extends TestCase
{
    private SQLiteConnection $connection;

    private Install $installer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->connection->statement('CREATE TABLE zp_comment (id INTEGER PRIMARY KEY, commentParent INTEGER, module TEXT, moduleId INTEGER)');

        $this->installer = (new \ReflectionClass(Install::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Install::class, 'connection'))->setValue($this->installer, $this->connection);
    }

    private function addComment(int $id, ?int $parent, string $module = 'ticket', int $moduleId = 7): void
    {
        $this->connection->table('zp_comment')->insert([
            'id' => $id, 'commentParent' => $parent, 'module' => $module, 'moduleId' => $moduleId,
        ]);
    }

    private function remainingCommentIds(): array
    {
        return array_map('intval', $this->connection->table('zp_comment')->orderBy('id')->pluck('id')->all());
    }

    public function test_removes_orphaned_replies_and_their_legacy_nested_descendants(): void
    {
        $this->addComment(1, null);
        $this->addComment(2, 1);
        $this->addComment(3, 2);
        $this->addComment(4, 99);
        $this->addComment(5, 4);
        $this->addComment(6, 5);
        $this->addComment(7, 0);

        $this->assertTrue($this->installer->update_sql_30541());

        $this->assertSame([1, 2, 3, 7], $this->remainingCommentIds());
    }

    public function test_is_idempotent_when_the_comment_tree_is_clean(): void
    {
        $this->addComment(1, null);
        $this->addComment(2, 1);

        $this->assertTrue($this->installer->update_sql_30541());
        $this->assertTrue($this->installer->update_sql_30541());

        $this->assertSame([1, 2], $this->remainingCommentIds());
    }

    public function test_removes_orphans_in_batches_until_none_are_left(): void
    {
        for ($id = 1; $id <= 501; $id++) {
            $this->addComment($id, 9000 + $id);
        }
        $this->addComment(600, null);

        $this->assertTrue($this->installer->update_sql_30541());

        $this->assertSame([600], $this->remainingCommentIds());
    }

    public function test_missing_comment_table_is_a_no_op(): void
    {
        $this->connection->statement('DROP TABLE zp_comment');

        $this->assertTrue($this->installer->update_sql_30541());
    }

    public function test_removes_replies_whose_parent_survives_on_another_entity(): void
    {
        $this->addComment(1, null);
        // Legacy corruption: a reply pointing at a comment on a different ticket.
        $this->addComment(2, 1, moduleId: 8);
        // Its own descendant is intact within ticket 8, but becomes orphaned with it.
        $this->addComment(3, 2, moduleId: 8);
        // Cross-module corruption: a project comment pointing at the ticket comment.
        $this->addComment(4, 1, module: 'project', moduleId: 9);
        // An intact ticket-8 thread must survive.
        $this->addComment(5, null, moduleId: 8);
        $this->addComment(6, 5, moduleId: 8);

        $this->assertTrue($this->installer->update_sql_30541());

        $this->assertSame([1, 5, 6], $this->remainingCommentIds());
    }

    public function test_keeps_replies_whose_parent_matches_their_entity(): void
    {
        $this->addComment(1, null);
        $this->addComment(2, 1);
        $this->addComment(3, null, module: 'project', moduleId: 9);
        $this->addComment(4, 3, module: 'project', moduleId: 9);

        $this->assertTrue($this->installer->update_sql_30541());

        $this->assertSame([1, 2, 3, 4], $this->remainingCommentIds());
    }
}
