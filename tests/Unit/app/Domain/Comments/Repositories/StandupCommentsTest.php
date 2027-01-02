<?php

namespace Unit\app\Domain\Comments\Repositories;

use Illuminate\Database\SQLiteConnection;
use Leantime\Domain\Comments\Repositories\Comments;
use Unit\TestCase;

/**
 * The comment reads behind getStandup and getProjectUpdates: the latest comment per to-do, and the
 * project updates posted within a period.
 *
 * Runs against a real in-memory SQLite database whose module column compares case-insensitively,
 * like MySQL's default collation.
 */
final class StandupCommentsTest extends TestCase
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
        $this->connection->statement('CREATE TABLE zp_user (id INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT)');
        $this->connection->table('zp_user')->insert(['id' => 1, 'firstname' => 'Ada', 'lastname' => 'Lovelace']);

        $this->comments = (new \ReflectionClass(Comments::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Comments::class, 'db'))->setValue($this->comments, $this->connection);
    }

    private function addComment(int $id, string $module, int $moduleId, string $date, int $parent = 0): void
    {
        $this->connection->table('zp_comment')->insert([
            'id' => $id, 'module' => $module, 'text' => "comment $id", 'date' => $date,
            'moduleId' => $moduleId, 'userId' => 1, 'commentParent' => $parent, 'status' => 'green',
        ]);
    }

    public function test_the_latest_comment_ignores_a_newer_row_whose_module_differs_only_in_case(): void
    {
        $this->addComment(1, 'ticket', 5, '2026-11-20 10:00:00');
        $this->addComment(2, 'TICKET', 5, '2026-11-21 10:00:00');

        $latest = $this->comments->getLatestComments('ticket', [5]);

        $this->assertSame(1, (int) $latest[5]['id']);
    }

    public function test_several_newer_rows_with_a_different_case_are_all_skipped(): void
    {
        $this->addComment(1, 'ticket', 5, '2026-11-20 10:00:00');
        $this->addComment(2, 'Ticket', 5, '2026-11-21 10:00:00');
        $this->addComment(3, 'TICKET', 5, '2026-11-22 10:00:00');
        $this->addComment(4, 'TICKET', 6, '2026-11-22 10:00:00');
        $this->addComment(5, 'ticket', 7, '2026-11-22 10:00:00');

        $latest = $this->comments->getLatestComments('ticket', [5, 6, 7]);

        // To-do 6 has no real 'ticket' comment at all.
        $ids = array_map(fn (array $row): int => (int) $row['id'], $latest);
        ksort($ids);
        $this->assertSame([5 => 1, 7 => 5], $ids);
    }

    public function test_the_latest_comment_includes_replies_and_is_keyed_by_entity(): void
    {
        $this->addComment(1, 'ticket', 5, '2026-11-20 10:00:00');
        $this->addComment(2, 'ticket', 5, '2026-11-21 10:00:00', parent: 1);
        $this->addComment(3, 'ticket', 6, '2026-11-19 10:00:00');

        $latest = $this->comments->getLatestComments('ticket', [5, 6, 7]);

        $this->assertSame([5 => 2, 6 => 3], array_map(fn (array $row): int => (int) $row['id'], $latest));
        $this->assertSame('Ada', $latest[5]['firstname']);
    }

    public function test_project_updates_are_read_for_the_period_only(): void
    {
        $this->addComment(1, 'project', 4, '2026-11-01 09:00:00');
        $this->addComment(2, 'project', 4, '2026-11-24 09:00:00');
        $this->addComment(3, 'project', 4, '2026-11-25 09:00:00');
        $this->addComment(4, 'project', 4, '2026-11-25 10:00:00', parent: 3);
        $this->addComment(5, 'PROJECT', 4, '2026-11-25 11:00:00');
        $this->addComment(6, 'project', 9, '2026-11-25 09:00:00');

        $updates = $this->comments->getCommentsBetween('project', 4, '2026-11-24 00:00:00', '2026-11-25 23:59:59');

        $this->assertSame([3, 2], array_map(fn (array $row): int => (int) $row['id'], $updates));
        $this->assertSame('Lovelace', $updates[0]['lastname']);
    }
}
