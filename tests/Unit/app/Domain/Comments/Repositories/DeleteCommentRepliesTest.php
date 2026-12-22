<?php

namespace Unit\app\Domain\Comments\Repositories;

use Illuminate\Database\SQLiteConnection;
use Leantime\Domain\Comments\Repositories\Comments;
use Unit\TestCase;

/**
 * Deleting a comment deletes the replies to it. Comment lists show replies only under their
 * parent, so replies left behind were never shown again, but they still counted and came back
 * from the API with a parent that no longer exists.
 *
 * Runs against a real in-memory SQLite database.
 */
class DeleteCommentRepliesTest extends TestCase
{
    private SQLiteConnection $connection;

    private Comments $comments;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->connection->statement('CREATE TABLE zp_comment (
            id INTEGER PRIMARY KEY, module TEXT COLLATE NOCASE, text TEXT, date TEXT, moduleId INTEGER,
            userId INTEGER, commentParent INTEGER, status TEXT
        )');

        // To-do 5: comment 1 with replies 2 and 3 (3 is an older, deeper reply to 2), comment 4
        // on its own. To-do 6: comment 7 with reply 8, and old row 9 on to-do 6 that points at
        // comment 1. Idea 5: old row 10 that points at comment 1. Row 11 is module "TICKET" on item 5,
        // a different module that a case-insensitive column (as MySQL's default collation) still matches.
        foreach ([[1, 5, 0], [2, 5, 1], [3, 5, 2], [4, 5, 0], [7, 6, 0], [8, 6, 7], [9, 6, 1], [10, 5, 1, 'idea'], [11, 5, 1, 'TICKET']] as $row) {
            [$id, $moduleId, $parent] = $row;
            $this->connection->table('zp_comment')->insert([
                'id' => $id, 'module' => $row[3] ?? 'ticket', 'text' => "comment $id", 'date' => '2026-12-01 10:00:00',
                'moduleId' => $moduleId, 'userId' => 1, 'commentParent' => $parent, 'status' => '',
            ]);
        }

        $this->comments = (new \ReflectionClass(Comments::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Comments::class, 'db'))->setValue($this->comments, $this->connection);
    }

    /**
     * @return array<int, int>
     */
    private function remainingIds(): array
    {
        return $this->connection->table('zp_comment')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function test_deleting_a_comment_deletes_its_replies(): void
    {
        $this->assertTrue($this->comments->deleteComment(1));

        $this->assertSame([4, 7, 8, 9, 10, 11], $this->remainingIds());
        $leftOnTodo = $this->connection->table('zp_comment')->where('moduleId', 5)->get()->filter(fn ($row) => $row->module === 'ticket');
        $this->assertCount(1, $leftOnTodo, 'Only comment 4 is left on to-do 5.');
    }

    public function test_deleting_a_reply_keeps_its_parent_and_siblings(): void
    {
        $this->assertTrue($this->comments->deleteComment(2));

        $this->assertSame([1, 4, 7, 8, 9, 10, 11], $this->remainingIds());
    }

    public function test_deleting_a_comment_without_replies_deletes_only_it(): void
    {
        $this->assertTrue($this->comments->deleteComment(4));

        $this->assertSame([1, 2, 3, 7, 8, 9, 10, 11], $this->remainingIds());
    }

    public function test_an_unknown_comment_deletes_nothing(): void
    {
        $this->assertFalse($this->comments->deleteComment(99));
        $this->assertFalse($this->comments->deleteComment(0));

        $this->assertSame([1, 2, 3, 4, 7, 8, 9, 10, 11], $this->remainingIds());
    }

    public function test_replies_on_another_entity_are_not_deleted(): void
    {
        $this->comments->deleteComment(1);

        // Rows 9 (to-do 6) and 10 (an idea) point at comment 1 but belong to other entities.
        $this->assertContains(9, $this->remainingIds());
        $this->assertContains(10, $this->remainingIds());
        $this->assertContains(11, $this->remainingIds(), 'A reply under another module name stays.');
    }
}
