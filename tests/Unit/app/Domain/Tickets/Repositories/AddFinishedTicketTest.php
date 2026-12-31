<?php

namespace Unit\app\Domain\Tickets\Repositories;

use Carbon\CarbonImmutable;
use Illuminate\Database\SQLiteConnection;
use Leantime\Domain\Tickets\Repositories\TicketHistory;
use Leantime\Domain\Tickets\Repositories\Tickets;
use Unit\TestCase;

/**
 * addTicket() for a to-do that is added as finished: it gets a status row in the history, which is
 * what the standup and the counts of finished to-dos read. Runs on an in-memory SQLite database.
 */
final class AddFinishedTicketTest extends TestCase
{
    private const FROM = '2026-12-30 00:00:00';

    private const TO = '2026-12-30 23:59:59';

    private SQLiteConnection $connection;

    private Tickets $tickets;

    private TicketHistory $history;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-30 19:00:00', 'UTC'));

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->connection->statement('CREATE TABLE zp_tickets (
            id INTEGER PRIMARY KEY, headline TEXT, type TEXT, description TEXT, projectId INTEGER,
            status INTEGER, date TEXT, dateToFinish TEXT, sprint INTEGER, storypoints INTEGER,
            priority TEXT, hourRemaining INTEGER, planHours INTEGER, tags TEXT, editorId TEXT,
            editFrom TEXT, editTo TEXT, acceptanceCriteria TEXT, outcomeImpact TEXT, dependingTicketId INTEGER,
            milestoneid INTEGER, sortindex INTEGER, kanbanSortIndex INTEGER, modified TEXT, userId INTEGER
        )');
        $this->connection->statement('CREATE TABLE zp_tickethistory (
            id INTEGER PRIMARY KEY, userId INTEGER NULL, ticketId INTEGER, changeType TEXT,
            changeValue TEXT, dateModified TEXT
        )');

        $this->tickets = (new \ReflectionClass(Tickets::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Tickets::class, 'connection'))->setValue($this->tickets, $this->connection);
        $this->history = (new \ReflectionClass(TicketHistory::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(TicketHistory::class, 'db'))->setValue($this->history, $this->connection);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array<string, mixed> A to-do of project 2 in status 0, assigned to user 4, added by user 9.
     */
    private function values(): array
    {
        return [
            'headline' => 'Call the print shop', 'type' => 'task', 'description' => '', 'projectId' => 2,
            'status' => 0, 'date' => '2026-12-30 19:00:00', 'dateToFinish' => '', 'sprint' => '',
            'storypoints' => '', 'priority' => '', 'hourRemaining' => '', 'planHours' => '', 'tags' => '',
            'editorId' => 4, 'editFrom' => '', 'editTo' => '', 'acceptanceCriteria' => '', 'userId' => 9,
        ];
    }

    public function test_a_to_do_added_as_finished_is_in_the_status_changes_of_that_day(): void
    {
        $id = $this->tickets->addTicket($this->values(), finishedNow: true);

        $this->assertSame(
            [['ticketId' => $id, 'changeValue' => '0', 'dateModified' => '2026-12-30 19:00:00', 'userId' => 9]],
            $this->history->getStatusChangesInProject(2, self::FROM, self::TO)
        );
        $this->assertSame([$id], $this->tickets->getTicketIdsWithStatusChangesFor(4, self::FROM, self::TO), 'the assignee');
        $this->assertSame([$id], $this->tickets->getTicketIdsWithStatusChangesFor(9, self::FROM, self::TO), 'who added it');
    }

    public function test_without_the_flag_nothing_goes_into_the_history(): void
    {
        $this->assertGreaterThan(0, $this->tickets->addTicket($this->values()));

        $this->assertSame(0, $this->connection->table('zp_tickethistory')->count());
    }

    public function test_a_failed_history_row_leaves_no_to_do_behind(): void
    {
        $this->connection->statement("CREATE TRIGGER fail_history BEFORE INSERT ON zp_tickethistory
            BEGIN SELECT RAISE(ABORT, 'history insert failed'); END");

        try {
            $this->tickets->addTicket($this->values(), finishedNow: true);
            $this->fail('The forced history failure must surface');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('history insert failed', $e->getMessage());
        }

        $this->assertSame(0, $this->connection->table('zp_tickets')->count());
    }
}
