<?php

namespace Unit\app\Domain\Tickets\Repositories;

use Carbon\CarbonImmutable;
use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Domain\Tickets\Repositories\Tickets;
use Unit\TestCase;

/**
 * getScheduledTasks() must select every to-do whose schedule overlaps the requested range,
 * including one that starts before the range and ends after it.
 *
 * Runs against a real in-memory SQLite database.
 */
final class ScheduledTasksOverlapTest extends TestCase
{
    private const USER_ID = 7;

    private Tickets $tickets;

    private SQLiteConnection $connection;

    /** @var callable|null */
    private $previousFormatDateTimeForDbMacro;

    protected function setUp(): void
    {
        parent::setUp();

        session(['userdata' => ['id' => self::USER_ID, 'clientId' => 0]]);
        $this->previousFormatDateTimeForDbMacro = CarbonImmutable::getMacro('formatDateTimeForDb');
        CarbonImmutable::macro(
            'formatDateTimeForDb',
            (new CarbonMacros('UTC', 'en-US', 'Y-m-d', 'H:i'))->formatDateTimeForDb()
        );

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:', null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]));
        $this->createSchema($this->connection);
        $this->seedTickets($this->connection);

        $this->tickets = (new \ReflectionClass(Tickets::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Tickets::class, 'connection'))->setValue($this->tickets, $this->connection);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::macro('formatDateTimeForDb', $this->previousFormatDateTimeForDbMacro);
        session()->forget('userdata');

        parent::tearDown();
    }

    public function test_scheduled_tasks_are_selected_by_range_overlap(): void
    {
        $scheduledTasks = $this->tickets->getScheduledTasks(
            CarbonImmutable::parse('2026-11-24 00:00:00', 'UTC'),
            CarbonImmutable::parse('2026-11-24 23:59:59', 'UTC'),
            self::USER_ID
        );

        $ids = array_map(intval(...), array_column($scheduledTasks, 'id'));
        sort($ids);

        $this->assertSame([1, 2, 5, 7, 8], $ids);
    }

    public function test_epoch_schedule_dates_are_not_confused_with_legacy_sentinels(): void
    {
        $ticket = $this->baseTicket();

        $this->connection->table('zp_tickets')->insert([
            ['id' => 11, 'headline' => 'Epoch start and end', 'editFrom' => '1970-01-01 00:00:00', 'editTo' => '1970-01-01 01:00:00'] + $ticket,
            ['id' => 12, 'headline' => 'Epoch start without end', 'editFrom' => '1970-01-01 12:00:00', 'editTo' => null] + $ticket,
            ['id' => 13, 'headline' => 'Legacy sentinel start', 'editFrom' => '1969-12-31 00:00:00', 'editTo' => null] + $ticket,
            ['id' => 14, 'headline' => 'Zero start with epoch end', 'editFrom' => '0000-00-00 00:00:00', 'editTo' => '1970-01-01 12:00:00'] + $ticket,
            ['id' => 15, 'headline' => 'Epoch start with legacy sentinel end', 'editFrom' => '1970-01-01 14:00:00', 'editTo' => '1969-12-31 00:00:00'] + $ticket,
        ]);

        $scheduledTasks = $this->tickets->getScheduledTasks(
            CarbonImmutable::parse('1970-01-01 00:00:00', 'UTC'),
            CarbonImmutable::parse('1970-01-01 23:59:59', 'UTC'),
            self::USER_ID
        );

        $ids = array_map(intval(...), array_column($scheduledTasks, 'id'));
        sort($ids);

        $this->assertSame([11, 12, 15], $ids);
    }

    private function createSchema(SQLiteConnection $connection): void
    {
        $connection->statement('CREATE TABLE zp_tickets (
            id INTEGER PRIMARY KEY, headline TEXT, type TEXT, description TEXT, projectId INTEGER,
            status INTEGER, date TEXT, sprint INTEGER, storypoints INTEGER, sortindex INTEGER,
            dateToFinish TEXT, priority TEXT, tags TEXT, editorId TEXT, dependingTicketId INTEGER,
            milestoneid INTEGER, planHours INTEGER, editFrom TEXT, editTo TEXT, hourRemaining INTEGER
        )');
        $connection->statement('CREATE TABLE zp_projects (
            id INTEGER PRIMARY KEY, clientId INTEGER, psettings TEXT
        )');
        $connection->statement('CREATE TABLE zp_user (
            id INTEGER PRIMARY KEY, role TEXT
        )');
        $connection->statement('CREATE TABLE zp_relationuserproject (
            id INTEGER PRIMARY KEY, userId INTEGER, projectId INTEGER
        )');
        $connection->statement('CREATE TABLE zp_entity_relationship (
            id INTEGER PRIMARY KEY, entityA INTEGER, entityAType TEXT, entityB INTEGER,
            entityBType TEXT, relationship TEXT
        )');
    }

    private function seedTickets(SQLiteConnection $connection): void
    {
        $connection->table('zp_projects')->insert([
            'id' => 1, 'clientId' => 0, 'psettings' => 'restricted',
        ]);
        $connection->table('zp_user')->insert([
            'id' => self::USER_ID, 'role' => '20',
        ]);
        $connection->table('zp_relationuserproject')->insert([
            'userId' => self::USER_ID, 'projectId' => 1,
        ]);

        $ticket = $this->baseTicket();

        $connection->table('zp_tickets')->insert([
            ['id' => 1, 'headline' => 'Spans the requested day', 'editFrom' => '2026-11-20 09:00:00', 'editTo' => '2026-12-02 17:00:00'] + $ticket,
            ['id' => 2, 'headline' => 'Fully inside the requested day', 'editFrom' => '2026-11-24 10:00:00', 'editTo' => '2026-11-24 11:00:00'] + $ticket,
            ['id' => 3, 'headline' => 'Ends before the requested day', 'editFrom' => '2026-11-20 09:00:00', 'editTo' => '2026-11-21 17:00:00'] + $ticket,
            ['id' => 4, 'headline' => 'Starts after the requested day', 'editFrom' => '2026-11-25 09:00:00', 'editTo' => '2026-11-26 17:00:00'] + $ticket,
            ['id' => 5, 'headline' => 'Only start inside the requested day', 'editFrom' => '2026-11-24 12:00:00', 'editTo' => null] + $ticket,
            ['id' => 6, 'headline' => 'Unscheduled', 'editFrom' => null, 'editTo' => null] + $ticket,
            ['id' => 7, 'headline' => 'Empty end date', 'editFrom' => '2026-11-24 13:00:00', 'editTo' => ''] + $ticket,
            ['id' => 8, 'headline' => 'Zero end date', 'editFrom' => '2026-11-24 14:00:00', 'editTo' => '0000-00-00 00:00:00'] + $ticket,
            ['id' => 9, 'headline' => 'Zero dates only', 'editFrom' => '0000-00-00 00:00:00', 'editTo' => '0000-00-00 00:00:00'] + $ticket,
            ['id' => 10, 'headline' => 'Empty dates only', 'editFrom' => '', 'editTo' => ''] + $ticket,
        ]);
    }

    private function baseTicket(): array
    {
        return [
            'type' => 'task', 'description' => '', 'projectId' => 1, 'status' => 3,
            'date' => '2026-11-01 00:00:00', 'sprint' => 0, 'storypoints' => 0,
            'sortindex' => 0, 'dateToFinish' => null, 'priority' => '', 'tags' => '',
            'editorId' => (string) self::USER_ID, 'dependingTicketId' => 0, 'milestoneid' => 0,
            'planHours' => 0, 'hourRemaining' => 0,
        ];
    }
}
