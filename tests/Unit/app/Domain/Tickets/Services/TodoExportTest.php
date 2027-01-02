<?php

declare(strict_types=1);

namespace Unit\app\Domain\Tickets\Services;

use Codeception\Test\Feature\Stub;
use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Core\Db\Db;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Domain\Comments\Permissions\CommentsPermissions;
use Leantime\Domain\CsvImport\Services\FileReader;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Sprints\Models\Sprints as SprintModel;
use Leantime\Domain\Sprints\Services\Sprints as SprintService;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Leantime\Domain\Tickets\Repositories\TodoExport as TodoExportRepository;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Leantime\Domain\Tickets\Services\TodoExport;
use Leantime\Domain\Users\Permissions\UsersPermissions;
use Unit\TestCase;

/**
 * The to-do and comment files, written from a real (SQLite) database: which rows and columns they
 * hold, how values are written, and that nobody gets a project or comment they can't see.
 */
final class TodoExportTest extends TestCase
{
    use Stub;

    private const TZ = 'America/New_York';

    private SQLiteConnection $connection;

    /** @var array<string, array<int, int>|true> What the person may do: in these projects, or everywhere. */
    private array $granted;

    protected function setUp(): void
    {
        parent::setUp();

        session(['userdata' => ['id' => 7, 'role' => 'admin', 'name' => 'Admin'], 'usersettings.timezone' => self::TZ]);
        app()->forgetInstance(DateTimeHelper::class);

        $this->granted = [
            TicketsPermissions::VIEW => [3, 4],
            CommentsPermissions::VIEW => [3, 4],
            UsersPermissions::VIEW => true,
        ];

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->createTable('zp_projects', ['name']);
        $this->createTable('zp_user', ['firstname', 'lastname', 'username', 'source']);
        $this->createTable('zp_timesheets', ['ticketId', 'hours', 'workDate']);
        // MySQL compares text without regard to case.
        $this->createTable('zp_comment', ['module COLLATE NOCASE', 'moduleId', 'userId', 'commentParent', 'date', 'text']);
        $this->createTable('zp_tickets', ['projectId', 'headline', 'description', 'date', 'dateToFinish', 'priority', 'status', 'editFrom', 'editTo', 'editorId', 'planHours', 'hourRemaining', 'type', 'storypoints', 'sprint', 'tags', 'milestoneid', 'dependingTicketId']);

        $this->connection->table('zp_projects')->insert([['id' => 3, 'name' => 'Launch'], ['id' => 4, 'name' => 'Website'], ['id' => 5, 'name' => 'Private']]);
        $this->connection->table('zp_user')->insert([
            ['id' => 1, 'firstname' => 'Ada', 'lastname' => 'Byron', 'username' => 'ada@example.test'],
            ['id' => 2, 'firstname' => 'Former', 'lastname' => 'Member', 'username' => 'former@example.test'],
        ]);

        $this->todo(10, ['type' => 'milestone', 'headline' => 'Launch prep', 'tags' => '#1b75bb', 'status' => 4]);
        $this->todo(11, [
            'headline' => 'Write the plan', 'description' => '<p>Outline, <strong>dates</strong></p>', 'status' => 4, 'editorId' => '1',
            'storypoints' => '5', 'priority' => '2', 'tags' => 'planning,launch', 'sprint' => 6, 'milestoneid' => 10,
            'editFrom' => '2027-01-05 14:00:00', 'editTo' => '2027-01-05 22:00:00', 'dateToFinish' => '2027-01-09 04:59:59',
            'planHours' => 8, 'hourRemaining' => 2.5, 'date' => '2026-12-27 07:00:00',
        ]);
        $this->todo(12, ['type' => 'subtask', 'headline' => 'Outline', 'dependingTicketId' => 11, 'status' => 3, 'editorId' => '2']);
        $this->todo(13, ['headline' => 'Dropped idea', 'status' => -1]);
        $this->todo(20, ['projectId' => 4, 'headline' => 'New homepage', 'status' => 3]);
        $this->todo(30, ['projectId' => 5, 'headline' => 'Secret', 'status' => 3]);
        $this->connection->table('zp_timesheets')->insert([
            ['ticketId' => 11, 'hours' => 1.5, 'workDate' => '2027-01-05 05:00:00'],
            ['ticketId' => 11, 'hours' => 2, 'workDate' => '2027-01-06 05:00:00'],
            ['ticketId' => 11, 'hours' => 9, 'workDate' => null],
        ]);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance(DateTimeHelper::class);

        parent::tearDown();
    }

    public function test_a_to_do_has_every_column(): void
    {
        $this->assertSame([
            'ID' => '11',
            'Type' => 'task',
            'Parent ID' => '',
            'Milestone ID' => '10',
            'Milestone' => 'Launch prep',
            'Project' => 'Launch',
            'Title' => 'Write the plan',
            'Description' => '<p>Outline, <strong>dates</strong></p>',
            'Status' => 'In Progress',
            'Status type' => 'INPROGRESS',
            'Assigned to' => 'Ada Byron',
            'Assigned to email' => 'ada@example.test',
            'Effort' => '5',
            'Priority' => '2',
            'Tags' => 'planning,launch',
            'Sprint' => 'Sprint 1',
            'Sprint start' => '2027-01-04',
            'Sprint end' => '2027-01-17',
            'Start' => '2027-01-05T09:00:00-05:00',
            'End' => '2027-01-05T17:00:00-05:00',
            'Due date' => '2027-01-08',
            'Planned hours' => '8',
            'Hours left' => '2.5',
            'Logged hours' => '3.5',
            'Created on' => '2026-12-27T02:00:00-05:00',
            'Color' => '',
        ], $this->todos()[11]);
    }

    public function test_the_milestones_subtasks_and_archived_to_dos_are_in_it(): void
    {
        $rows = $this->todos();

        $this->assertSame([10, 11, 12, 13, 20], array_keys($rows));
        $this->assertSame(['milestone', '', '#1b75bb'], [$rows[10]['Type'], $rows[10]['Tags'], $rows[10]['Color']], 'a milestone keeps its colour in its tags');
        $this->assertSame(['subtask', '11'], [$rows[12]['Type'], $rows[12]['Parent ID']]);
        $this->assertSame(['Archived', 'DONE'], [$rows[13]['Status'], $rows[13]['Status type']]);
    }

    public function test_nothing_set_is_an_empty_cell(): void
    {
        $this->todo(14, ['headline' => 'Bare', 'status' => 99, 'type' => '', 'priority' => '', 'storypoints' => '0', 'editorId' => '-1', 'sprint' => 0, 'milestoneid' => 0, 'dependingTicketId' => 0, 'editFrom' => '0000-00-00 00:00:00', 'dateToFinish' => '1969-12-31 00:00:00']);

        $filled = array_filter($this->todos()[14], fn (string $cell): bool => $cell !== '');

        $this->assertSame(['ID' => '14', 'Type' => 'task', 'Project' => 'Launch', 'Title' => 'Bare', 'Logged hours' => '0'], $filled);
    }

    public function test_a_due_date_with_a_time_keeps_it(): void
    {
        $this->todo(14, ['dateToFinish' => '2027-01-08 20:30:00']);
        $this->todo(15, ['dateToFinish' => '2027-01-08 05:00:00']);
        $this->todo(16, ['dateToFinish' => '2027-01-09 04:59:00']);
        $this->todo(17, ['dateToFinish' => '2027-01-08 22:59:59']);
        $this->todo(18, ['dateToFinish' => '2027-01-09 18:29:59']);
        $this->todo(19, ['dateToFinish' => '2027-01-08 18:14:59']);
        $this->todo(22, ['dateToFinish' => '2027-01-08 20:30:59']);

        $rows = $this->todos();

        $this->assertSame('2027-01-08T15:30:00-05:00', $rows[14]['Due date']);
        $this->assertSame('2027-01-08T00:00:00-05:00', $rows[15]['Due date'], 'midnight is a time');
        $this->assertSame('2027-01-08T23:59:00-05:00', $rows[16]['Due date'], 'only the last second of a day is a day');
        $this->assertSame('2027-01-08', $rows[17]['Due date'], 'a day set in Berlin, as shown in New York');
        $this->assertSame('2027-01-09', $rows[18]['Due date'], 'a day set in Kolkata, as shown in New York');
        $this->assertSame('2027-01-08', $rows[19]['Due date'], 'a day set in Kathmandu, as shown in New York');
        $this->assertSame('2027-01-08T15:30:59-05:00', $rows[22]['Due date'], 'no day ends there anywhere');
    }

    public function test_a_sprint_the_project_cannot_use_is_left_out(): void
    {
        $this->todo(21, ['projectId' => 4, 'sprint' => 6]);

        $row = $this->todos()[21];

        $this->assertSame(['', '', ''], [$row['Sprint'], $row['Sprint start'], $row['Sprint end']]);
    }

    public function test_a_row_that_cannot_be_written_is_an_error(): void
    {
        $write = new \ReflectionMethod(TodoExport::class, 'write');
        $file = fopen(__FILE__, 'rb');

        $this->expectException(\RuntimeException::class);
        @$write->invoke(null, $file, [['ID']]);
    }

    public function test_fractions_come_out_as_stored(): void
    {
        $this->todo(14, ['storypoints' => 0.001, 'planHours' => 1.125, 'hourRemaining' => 0.333]);
        $this->connection->table('zp_timesheets')->insert([['ticketId' => 14, 'hours' => 0.1, 'workDate' => '2027-01-05'], ['ticketId' => 14, 'hours' => 0.225, 'workDate' => '2027-01-06']]);

        $row = $this->todos()[14];

        $this->assertSame(['0.001', '1.125', '0.333', '0.325'], [$row['Effort'], $row['Planned hours'], $row['Hours left'], $row['Logged hours']]);
    }

    public function test_text_that_a_spreadsheet_would_run_is_protected(): void
    {
        $this->todo(14, ['headline' => '=HYPERLINK("https://example.test")', 'description' => '@SUM(A1)', 'tags' => '-1+1', 'status' => 8]);
        $this->comment(1, 14, 1, '+1 from me');

        $row = $this->todos()[14];

        $this->assertSame(["'=HYPERLINK(\"https://example.test\")", "'@SUM(A1)", "'-1+1"], [$row['Title'], $row['Description'], $row['Tags']]);
        $this->assertSame(["'=1+1", "'=2+2"], [$row['Status'], $row['Status type']], "a project's own status");
        $this->assertSame("'+1 from me", $this->comments()[1]['Text']);
    }

    public function test_a_project_whose_to_dos_the_person_may_not_view_is_left_out(): void
    {
        $this->granted[TicketsPermissions::VIEW] = [4];

        $this->assertSame([20], array_keys($this->todos()));
    }

    public function test_everyone_s_email_is_in_the_file(): void
    {
        $this->assertSame(['Former Member', 'former@example.test'], [$this->todos()[12]['Assigned to'], $this->todos()[12]['Assigned to email']]);
    }

    public function test_the_login_of_an_api_key_isnt_in_the_file(): void
    {
        $this->connection->table('zp_user')->insert(['id' => 3, 'firstname' => 'Sync', 'lastname' => '', 'username' => 'part-of-the-key', 'source' => 'api']);
        $this->todo(14, ['headline' => 'Synced', 'editorId' => '3', 'status' => 3]);
        $this->comment(1, 11, 3, 'Synced too');

        $this->assertSame(['Sync', ''], [$this->todos()[14]['Assigned to'], $this->todos()[14]['Assigned to email']]);
        $this->assertSame(['Sync', ''], [$this->comments()[1]['Author'], $this->comments()[1]['Author email']]);
    }

    /** @dataProvider files */
    public function test_without_the_right_to_see_everyone_there_is_no_file(string $file): void
    {
        $this->granted[UsersPermissions::VIEW] = [];

        $this->expectException(AuthorizationException::class);
        $this->service()->$file();
    }

    /** @return array<string, array{string}> */
    public static function files(): array
    {
        return ['to-dos' => ['todos'], 'comments' => ['comments']];
    }

    public function test_the_comments_have_their_replies_and_authors(): void
    {
        $this->comment(1, 11, 1, '<p>First draft</p>');
        $this->comment(2, 11, 2, 'Thanks', parent: 1);
        $this->comment(3, 11, 1, 'On a project', module: 'project');
        $this->comment(4, 30, 1, 'Secret');
        $this->comment(5, 11, 1, 'Another module', module: 'TICKET');

        $rows = $this->comments();

        $this->assertSame([1, 2], array_keys($rows));
        $this->assertSame([
            'To-do ID' => '11', 'Comment ID' => '1', 'Reply to' => '', 'Author' => 'Ada Byron',
            'Author email' => 'ada@example.test', 'Date' => '2027-01-05T05:00:00-05:00', 'Text' => '<p>First draft</p>',
        ], $rows[1]);
        $this->assertSame(['1', 'Former Member', 'former@example.test'], [$rows[2]['Reply to'], $rows[2]['Author'], $rows[2]['Author email']]);
    }

    public function test_comments_need_the_right_to_view_them(): void
    {
        $this->comment(1, 11, 1, 'Launch');
        $this->comment(2, 20, 1, 'Website');
        $this->granted[CommentsPermissions::VIEW] = [4];

        $this->assertSame([2], array_keys($this->comments()));
    }

    public function test_a_project_larger_than_one_batch_comes_out_whole(): void
    {
        foreach (range(1001, 2100) as $id) {
            $this->todo($id, ['projectId' => 4]);
        }

        $this->assertCount(1105, $this->todos());
    }

    public function test_a_batch_of_another_module_does_not_end_the_file(): void
    {
        foreach (range(1, 500) as $id) {
            $this->comment($id, 11, 1, 'Another module', module: 'Ticket');
        }
        $this->comment(501, 11, 1, 'The last one');

        $this->assertSame([501], array_keys($this->comments()));
    }

    public function test_the_importer_reads_the_file(): void
    {
        $this->todo(14, ['headline' => 'Quotes "here", commas; and a \\ backslash"', 'description' => "<p>Two\nlines — é</p>"]);

        $csv = (string) stream_get_contents($this->service()->todos());
        $this->assertStringStartsWith("\xEF\xBB\xBFID,", $csv);

        $table = app()->make(FileReader::class)->readText($csv);

        $this->assertSame(TodoExport::TODO_HEADINGS, $table->headers);
        $this->assertCount(6, $table->rows);
        $this->assertSame('Quotes "here", commas; and a \\ backslash"', $table->rows[4]['Title']);
        $this->assertSame("<p>Two\nlines — é</p>", $table->rows[4]['Description']);
    }

    /** @param array<int, string> $columns */
    private function createTable(string $table, array $columns): void
    {
        $this->connection->statement('CREATE TABLE '.$table.' (id INTEGER PRIMARY KEY, '.implode(' NULL, ', $columns).' NULL)');
    }

    /** @param array<string, mixed> $values */
    private function todo(int $id, array $values): void
    {
        $this->connection->table('zp_tickets')->insert($values + ['id' => $id, 'projectId' => 3, 'headline' => 'To-do '.$id, 'status' => 3, 'type' => 'task']);
    }

    private function comment(int $id, int $todoId, int $userId, string $text, int $parent = 0, string $module = 'ticket'): void
    {
        $this->connection->table('zp_comment')->insert(['id' => $id, 'module' => $module, 'moduleId' => $todoId, 'userId' => $userId, 'commentParent' => $parent, 'date' => '2027-01-05 10:00:00', 'text' => $text]);
    }

    /** @return array<int, array<string, string>> The to-do file's rows by to-do id. */
    private function todos(): array
    {
        return self::rows($this->service()->todos(), 'ID');
    }

    /** @return array<int, array<string, string>> The comment file's rows by comment id. */
    private function comments(): array
    {
        return self::rows($this->service()->comments(), 'Comment ID');
    }

    /**
     * @param  resource  $file
     * @return array<int, array<string, string>>
     */
    private static function rows($file, string $idColumn): array
    {
        fseek($file, 3);
        $headings = fgetcsv($file, escape: '');
        $rows = [];
        while (($cells = fgetcsv($file, escape: '')) !== false) {
            $row = array_combine($headings, $cells);
            $rows[(int) $row[$idColumn]] = $row;
        }

        return $rows;
    }

    private function service(): TodoExport
    {
        $db = $this->createMock(Db::class);
        $db->method('getConnection')->willReturn($this->connection);

        $tickets = $this->createMock(TicketService::class);
        $tickets->method('getStatusLabels')->willReturn([
            3 => ['name' => 'New', 'statusType' => 'NEW'],
            8 => ['name' => '=1+1', 'statusType' => '=2+2'],
            4 => ['name' => 'In Progress', 'statusType' => 'INPROGRESS'],
            // As a project's own statuses get it back when they leave it out.
            -1 => ['name' => 'status.archived', 'statusType' => 'DONE'],
        ]);

        $projects = $this->createMock(ProjectService::class);
        $projects->method('getAccessibleProjectIds')->with(null, 'all')->willReturn([3, 4]);

        $can = fn (string $permission, ?int $projectId = null): bool => ($this->granted[$permission] ?? []) === true
            || in_array($projectId, $this->granted[$permission] ?? [], true);

        $sprint = new SprintModel;
        $sprint->id = 6;
        $sprint->name = 'Sprint 1';
        $sprint->startDate = '2027-01-04 05:00:00';
        $sprint->endDate = '2027-01-18 04:59:59';
        $sprints = $this->createMock(SprintService::class);
        $sprints->method('getAllSprints')->willReturnCallback(fn ($projectId): array => (int) $projectId === 3 ? [$sprint] : []);

        $service = new TodoExport(new TodoExportRepository($db, new DatabaseHelper($this->connection)), $tickets, $projects, $sprints);
        $service->setPermissionService($this->make(PermissionService::class, [
            'currentUserCan' => $can,
            'authorize' => function (string $permission, ?int $projectId = null) use ($can): void {
                if (! $can($permission, $projectId)) {
                    throw new AuthorizationException;
                }
            },
        ]));

        return $service;
    }
}
