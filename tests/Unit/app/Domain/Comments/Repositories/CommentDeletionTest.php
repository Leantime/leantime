<?php

namespace Unit\app\Domain\Comments\Repositories;

use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Domain\Comments\Repositories\Comments;
use Leantime\Domain\Tickets\Repositories\Tickets;
use Unit\TestCase;

/**
 * Deleting a comment must remove its thread: the Discussion section only reads replies through
 * their top-level comment, while the ticket card count counts every comment row for the ticket.
 *
 * Runs against a real in-memory SQLite database.
 */
final class CommentDeletionTest extends TestCase
{
    private SQLiteConnection $connection;

    private Comments $comments;

    private Tickets $tickets;

    protected function setUp(): void
    {
        parent::setUp();

        session(['userdata' => ['id' => 1, 'clientId' => -1]]);

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->connection->statement('CREATE TABLE zp_comment (
            id INTEGER PRIMARY KEY, module TEXT, text TEXT, date TEXT, moduleId INTEGER,
            userId INTEGER, commentParent INTEGER, status TEXT
        )');
        $this->connection->statement('CREATE TABLE zp_user (
            id INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT, profileId TEXT, modified TEXT, role TEXT
        )');
        $this->connection->statement('CREATE TABLE zp_projects (
            id INTEGER PRIMARY KEY, name TEXT, psettings TEXT, state INTEGER, clientId INTEGER
        )');
        $this->connection->statement('CREATE TABLE zp_relationuserproject (projectId INTEGER, userId INTEGER)');
        $this->connection->statement('CREATE TABLE zp_tickets (
            id INTEGER PRIMARY KEY, headline TEXT, description TEXT, date TEXT, sprint INTEGER,
            storypoints TEXT, sortindex INTEGER, dateToFinish TEXT, projectId INTEGER, priority TEXT,
            status INTEGER, tags TEXT, userId INTEGER, editorId TEXT, dependingTicketId INTEGER, milestoneid INTEGER,
            planHours TEXT, editFrom TEXT, editTo TEXT, hourRemaining TEXT, type TEXT, modified TEXT
        )');
        $this->connection->statement('CREATE TABLE zp_clients (id INTEGER PRIMARY KEY, name TEXT)');
        $this->connection->statement('CREATE TABLE zp_sprints (id INTEGER PRIMARY KEY, name TEXT)');
        $this->connection->statement('CREATE TABLE zp_timesheets (ticketId INTEGER, hours REAL)');
        $this->connection->statement('CREATE TABLE zp_file (moduleId INTEGER, module TEXT)');

        $this->connection->table('zp_user')->insert([
            'id' => 1, 'firstname' => 'Ada', 'lastname' => 'Lovelace', 'profileId' => null,
            'modified' => null, 'role' => 'manager',
        ]);
        $this->connection->table('zp_projects')->insert([
            'id' => 9, 'name' => 'Project', 'psettings' => '', 'state' => 0, 'clientId' => 1,
        ]);
        $this->connection->table('zp_relationuserproject')->insert(['projectId' => 9, 'userId' => 1]);
        $this->connection->table('zp_tickets')->insert([
            'id' => 7, 'headline' => 'Ticket', 'type' => 'task', 'projectId' => 9, 'status' => 3,
            'userId' => 1, 'editorId' => '1', 'dependingTicketId' => 0, 'milestoneid' => null,
            'dateToFinish' => null, 'modified' => null, 'date' => '2026-12-01 10:00:00',
        ]);

        $this->comments = (new \ReflectionClass(Comments::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Comments::class, 'db'))->setValue($this->comments, $this->connection);

        $this->tickets = (new \ReflectionClass(Tickets::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Tickets::class, 'connection'))->setValue($this->tickets, $this->connection);
        (new \ReflectionProperty(Tickets::class, 'dbHelper'))->setValue($this->tickets, new DatabaseHelper($this->connection));
    }

    private function addComment(int $id, int $parent = 0, int $ticketId = 7): void
    {
        $this->connection->table('zp_comment')->insert([
            'id' => $id, 'module' => 'ticket', 'text' => "comment $id", 'date' => "2026-12-01 10:0$id:00",
            'moduleId' => $ticketId, 'userId' => 1, 'commentParent' => $parent, 'status' => '',
        ]);
    }

    private function remainingCommentIds(): array
    {
        return array_map(intval(...), $this->connection->table('zp_comment')->orderBy('id')->pluck('id')->all());
    }

    private function kanbanCommentCount(): int
    {
        $tickets = $this->tickets->getAllBySearchCriteria(['currentProject' => 9], limit: 10);
        if (! is_array($tickets)) {
            return -1;
        }

        $ticket = array_values(array_filter($tickets, fn (array $row): bool => (int) $row['id'] === 7))[0] ?? [];

        return (int) ($ticket['commentCount'] ?? -1);
    }

    public function test_deleting_a_top_level_comment_deletes_its_replies_and_updates_the_card_count(): void
    {
        $this->addComment(1);
        $this->addComment(2, parent: 1);
        $this->addComment(3, parent: 1);
        $this->addComment(4, ticketId: 8);

        $this->assertSame([1], array_map(intval(...), array_column($this->comments->getComments('ticket', 7), 'id')));
        $this->assertSame([2, 3], array_map(intval(...), array_column($this->comments->getReplies(1), 'id')));
        $this->assertSame(3, $this->kanbanCommentCount());

        $this->assertTrue($this->comments->deleteComment(1));

        $this->assertSame([], $this->comments->getComments('ticket', 7));
        $this->assertSame([], $this->comments->getReplies(1));
        $this->assertSame(0, $this->kanbanCommentCount());
        $this->assertSame([4], $this->remainingCommentIds());
    }

    public function test_replies_of_several_comments_come_grouped_by_comment(): void
    {
        $this->addComment(1);
        $this->addComment(2);
        $this->addComment(3);
        $this->addComment(4, parent: 2);
        $this->addComment(5, parent: 1);
        $this->addComment(6, parent: 2);

        $replies = $this->comments->getRepliesOf([1, 2, 3]);

        $this->assertSame([4, 6], array_map(intval(...), array_column($replies[2], 'id')));
        $this->assertSame($this->comments->getReplies(1), $replies[1]);
        $this->assertArrayNotHasKey(3, $replies);
        $this->assertSame([], $this->comments->getReplies(3));
        $this->assertSame([], $this->comments->getRepliesOf([]));
    }

    public function test_deleting_a_comment_deletes_legacy_nested_descendants(): void
    {
        $this->addComment(1);
        $this->addComment(2, parent: 1);
        $this->addComment(3, parent: 2);
        $this->addComment(4);

        $this->assertTrue($this->comments->deleteComment(1));

        $this->assertSame([4], $this->remainingCommentIds());
        $this->assertSame(1, $this->kanbanCommentCount());
    }

    public function test_deleting_a_reply_keeps_its_parent_but_deletes_its_descendants(): void
    {
        $this->addComment(1);
        $this->addComment(2, parent: 1);
        $this->addComment(3, parent: 2);

        $this->assertTrue($this->comments->deleteComment(2));

        $this->assertSame([1], $this->remainingCommentIds());
        $this->assertSame(1, $this->kanbanCommentCount());
    }

    public function test_deleting_a_missing_comment_returns_false_and_changes_nothing(): void
    {
        $this->addComment(1);
        $this->addComment(2, parent: 1);

        $this->assertFalse($this->comments->deleteComment(99));
        $this->assertSame([1, 2], $this->remainingCommentIds());
    }

    public function test_deleting_a_comment_leaves_rows_pointing_at_it_from_other_entities_alone(): void
    {
        $this->addComment(1);
        $this->addComment(2, parent: 1);
        // Legacy corruption from before parents were validated: a reply pointing across entities.
        $this->addComment(3, parent: 1, ticketId: 8);
        $this->connection->table('zp_comment')->insert([
            'id' => 4, 'module' => 'project', 'text' => 'cross-module', 'date' => '2026-12-01 10:04:00',
            'moduleId' => 9, 'userId' => 1, 'commentParent' => 1, 'status' => '',
        ]);

        $this->assertTrue($this->comments->deleteComment(1));

        $this->assertSame([3, 4], $this->remainingCommentIds());
    }

    public function test_a_reply_is_not_stored_when_its_parent_is_missing(): void
    {
        $result = $this->comments->addComment([
            'text' => 'reply', 'userId' => 1, 'date' => '2026-12-01 10:00:00',
            'moduleId' => 7, 'commentParent' => 99, 'status' => '',
        ], 'ticket');

        $this->assertFalse($result);
        $this->assertSame([], $this->remainingCommentIds());
    }

    public function test_a_reply_is_stored_when_its_parent_exists(): void
    {
        $this->addComment(1);

        $result = $this->comments->addComment([
            'text' => 'reply', 'userId' => 1, 'date' => '2026-12-01 10:01:00',
            'moduleId' => 7, 'commentParent' => 1, 'status' => '',
        ], 'ticket');

        $this->assertSame('2', $result);
        $this->assertSame([1, 2], $this->remainingCommentIds());
    }

    public function test_deleting_a_comment_deletes_a_branched_deep_thread(): void
    {
        // Canvas replies are not always flattened, so branches can sit several levels deep.
        $this->addComment(1);
        $this->addComment(2, parent: 1);
        $this->addComment(3, parent: 1);
        $this->addComment(4, parent: 2);
        $this->addComment(5, parent: 4);
        $this->addComment(6, parent: 3);
        $this->addComment(7, ticketId: 8);

        $this->assertTrue($this->comments->deleteComment(1));

        $this->assertSame([7], $this->remainingCommentIds());
    }
}
