<?php

namespace Unit\app\Domain\Notifications\Repositories;

use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Domain\Notifications\Repositories\Notifications as NotificationsRepository;
use Unit\TestCase;

/**
 * latestByEntity() over a real zp_notifications table (in-memory SQLite): for each entity asked
 * about, the newest datetime among the user's READ rows and among the UNREAD ones, and nothing for
 * entities with no notification at all.
 */
final class NotificationsRepositoryTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private SQLiteConnection $connection;

    private NotificationsRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->connection->statement('CREATE TABLE zp_notifications (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            userId INTEGER NOT NULL,
            read INTEGER NULL,
            type VARCHAR(45) NULL,
            module VARCHAR(45) NULL,
            moduleId INTEGER NULL,
            datetime DATETIME NULL,
            url VARCHAR(255) NULL,
            authorId INTEGER NULL,
            message TEXT NULL
        )');

        $this->repo = new NotificationsRepository(
            $this->make(DbCore::class, ['getConnection' => fn (): SQLiteConnection => $this->connection]),
        );
    }

    private function insert(int $userId, ?int $read, string $module, int $moduleId, string $datetime): void
    {
        $this->connection->table('zp_notifications')->insert([
            'userId' => $userId,
            'read' => $read,
            'type' => 'projectUpdate',
            'module' => $module,
            'moduleId' => $moduleId,
            'datetime' => $datetime,
            'url' => 'https://app.example.com/',
            'authorId' => 9,
            'message' => 'm',
        ]);
    }

    public function test_returns_the_newest_read_and_unread_datetimes_per_entity_and_skips_the_rest(): void
    {
        $this->insert(2, 1, 'tickets', 12, '2026-10-30 10:00:00');
        $this->insert(2, 1, 'tickets', 12, '2026-10-30 11:00:00'); // newest read
        $this->insert(2, 0, 'tickets', 12, '2026-10-30 12:00:00'); // newest unread
        $this->insert(2, null, 'comments', 77, '2026-10-30 10:00:00'); // legacy NULL = unread
        $this->insert(2, 1, 'comments', 78, '2026-10-30 10:00:00'); // read, but not asked about
        $this->insert(3, 1, 'tickets', 13, '2026-10-30 10:00:00'); // another user

        $result = $this->repo->latestByEntity(2, [
            ['module' => 'tickets', 'moduleId' => 12],
            ['module' => 'comments', 'moduleId' => 77],
            ['module' => 'tickets', 'moduleId' => 13],
        ]);

        ksort($result);
        $this->assertSame([
            'comments:77' => ['read' => null, 'unread' => '2026-10-30 10:00:00'],
            'tickets:12' => ['read' => '2026-10-30 11:00:00', 'unread' => '2026-10-30 12:00:00'],
        ], $result);
    }

    public function test_identifiers_are_quoted_by_the_grammar(): void
    {
        $this->connection->enableQueryLog();

        $this->repo->latestByEntity(2, [['module' => 'tickets', 'moduleId' => 12]]);

        $sql = $this->connection->getQueryLog()[0]['query'];
        $this->assertStringContainsString('"moduleId"', $sql, 'camelCase columns are created quoted; PostgreSQL folds unquoted ones to lower case');
        $this->assertStringContainsString('"read"', $sql);
        $this->assertStringContainsString('"datetime"', $sql);
        $this->assertStringContainsString('as "lastRead"', $sql);
        $this->assertStringContainsString('as "lastUnread"', $sql);
        $this->assertDoesNotMatchRegularExpression('/(?<=[\s(,])(moduleId|lastRead|lastUnread|datetime)(?=[\s),])/', $sql, 'no bare camelCase identifier anywhere');
    }

    public function test_a_large_backlog_is_asked_in_bounded_chunks_and_merged(): void
    {
        $count = NotificationsRepository::ENTITY_QUERY_CHUNK * 2 + 50;
        $entities = [];
        for ($i = 1; $i <= $count; $i++) {
            $entities[] = ['module' => 'tickets', 'moduleId' => $i];
        }
        // Rows for the first, a middle and the last entity, each landing in a different chunk.
        $this->insert(2, 1, 'tickets', 1, '2026-10-30 10:00:00');
        $this->insert(2, 0, 'tickets', NotificationsRepository::ENTITY_QUERY_CHUNK + 1, '2026-10-30 10:00:00');
        $this->insert(2, 1, 'tickets', $count, '2026-10-30 10:00:00');
        $this->connection->enableQueryLog();

        $result = $this->repo->latestByEntity(2, $entities);

        $this->assertCount(3, $this->connection->getQueryLog(), 'three chunks, three queries; SQLite caps the expression depth at 1000');
        foreach ($this->connection->getQueryLog() as $query) {
            $this->assertLessThanOrEqual(NotificationsRepository::ENTITY_QUERY_CHUNK, substr_count($query['query'], '"moduleId" = ?'));
        }
        ksort($result);
        $this->assertSame([
            'tickets:1' => ['read' => '2026-10-30 10:00:00', 'unread' => null],
            'tickets:'.(NotificationsRepository::ENTITY_QUERY_CHUNK + 1) => ['read' => null, 'unread' => '2026-10-30 10:00:00'],
            'tickets:'.$count => ['read' => '2026-10-30 10:00:00', 'unread' => null],
        ], $result, 'results from every chunk are merged');
    }

    public function test_no_entities_means_no_query_and_an_empty_result(): void
    {
        $this->connection->enableQueryLog();

        $this->assertSame([], $this->repo->latestByEntity(2, []));
        $this->assertSame([], $this->connection->getQueryLog());
    }

    public function test_duplicate_entities_are_asked_once(): void
    {
        $this->insert(2, 1, 'tickets', 12, '2026-10-30 10:00:00');
        $this->connection->enableQueryLog();

        $result = $this->repo->latestByEntity(2, [
            ['module' => 'tickets', 'moduleId' => 12],
            ['module' => 'tickets', 'moduleId' => '12'],
        ]);

        $this->assertSame(['tickets:12' => ['read' => '2026-10-30 10:00:00', 'unread' => null]], $result);
        $this->assertCount(1, $this->connection->getQueryLog());
        $this->assertSame(1, substr_count($this->connection->getQueryLog()[0]['query'], '"moduleId" = ?'), 'one pair in the WHERE, not two');
    }

    public function test_mention_records_stay_out_of_the_inbox_its_count_and_the_digest_but_stop_a_second_notice(): void
    {
        $this->connection->statement('CREATE TABLE zp_user (id INTEGER PRIMARY KEY, firstname VARCHAR(100) NULL, lastname VARCHAR(100) NULL, profileId VARCHAR(100) NULL, modified DATETIME NULL)');
        $this->repo->addNotifications([
            // The batch notice Eve sees.
            ['userId' => 2, 'read' => '0', 'type' => 'mention', 'module' => 'tickets', 'moduleId' => null, 'message' => 'Ada mentioned you in 2 imported to-dos', 'datetime' => '2026-11-30 10:00:00', 'url' => 'u', 'authorId' => 9],
            // A record per to-do, read from the start.
            ['userId' => 2, 'read' => '1', 'type' => NotificationsRepository::MENTION_RECORD, 'module' => 'tickets', 'moduleId' => 12, 'message' => 'm', 'datetime' => '2026-11-30 10:00:00', 'url' => 'u', 'authorId' => 9],
            ['userId' => 2, 'read' => '1', 'type' => NotificationsRepository::MENTION_RECORD, 'module' => 'tickets', 'moduleId' => 13, 'message' => 'm', 'datetime' => '2026-11-30 10:00:00', 'url' => 'u', 'authorId' => 9],
        ]);
        // An ordinary mention of to-do 14, unread.
        $this->repo->addNotifications([['userId' => 2, 'read' => '0', 'type' => 'mention', 'module' => 'tickets', 'moduleId' => 14, 'message' => 'Ada mentioned you', 'datetime' => '2026-11-30 11:00:00', 'url' => 'u', 'authorId' => 9]]);

        $inbox = $this->repo->getAllNotifications(2);
        $this->assertSame(['mention', 'mention'], array_column($inbox, 'type'), 'the inbox shows the notice and the ordinary mention only');
        $this->assertSame(2, $this->repo->getUnreadCount(2));
        $this->assertSame([], $this->repo->latestByEntity(2, [['module' => 'tickets', 'moduleId' => 12]]), 'a record says nothing about what Eve has seen: her digest keeps to-do 12');

        $mentioned = $this->repo->mentionedItems('tickets', [2, 3], [12, 13, 14, 15]);
        sort($mentioned[2]);
        $this->assertSame([2 => [12, 13, 14]], $mentioned, 'records and ordinary mentions both count as told');
    }

    public function test_a_batch_of_10000_notifications_is_saved_in_bounded_inserts(): void
    {
        $notifications = [];
        for ($i = 1; $i <= 10000; $i++) {
            $notifications[] = ['userId' => 2, 'read' => '1', 'type' => NotificationsRepository::MENTION_RECORD, 'module' => 'tickets', 'moduleId' => $i, 'message' => 'm', 'datetime' => '2026-11-30 10:00:00', 'url' => 'u', 'authorId' => 9];
        }
        $this->connection->enableQueryLog();

        $this->assertTrue($this->repo->addNotifications($notifications));

        // One INSERT would need 90,000 placeholders: more than SQLite (32,766), MySQL or PostgreSQL (65,535) take.
        $inserts = array_filter($this->connection->getQueryLog(), fn (array $q): bool => str_starts_with(strtolower($q['query']), 'insert'));
        $this->assertCount(intdiv(10000, NotificationsRepository::INSERT_CHUNK), $inserts);
        foreach ($inserts as $insert) {
            $this->assertLessThanOrEqual(NotificationsRepository::INSERT_CHUNK * 9, count($insert['bindings']));
        }
        $this->assertSame(10000, $this->connection->table('zp_notifications')->count());
    }
}
