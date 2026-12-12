<?php

namespace Unit\app\Domain\Connector\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Language;
use Leantime\Domain\Connector\Models\ImportResult;
use Leantime\Domain\Connector\Services\Connector;
use Leantime\Domain\Connector\Services\ReviewedRows;
use Leantime\Domain\Connector\Services\ReviewFixes;
use Leantime\Domain\CsvImport\Models\ImportTable;
use Leantime\Domain\Goalcanvas\Repositories\Goalcanvas;
use Leantime\Domain\Ideas\Repositories\Ideas;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Users\Services\Users;
use Unit\TestCase;

/**
 * To-do imports: what is sent to the ticket service per row, and how failed rows are reported.
 */
class ConnectorTicketImportTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /**
     * A Language stub that returns "key|arg1|..." once sprintf'd, so messages can be asserted
     * by key and arguments. One-argument messages get one placeholder (sprintf throws on
     * missing arguments).
     */
    private function language(): Language
    {
        $noArgument = ['notification.import_choose_project'];
        // notification.import_reserved_column and the rest take three.

        $oneArgument = ['notification.import_row_save_uncertain', 'notification.import_row_id_not_found', 'notification.import_column_required', 'notification.import_row_project_empty'];

        $twoArguments = ['notification.import_mapped_twice', 'notification.import_row_not_an_email', 'notification.import_row_unknown_email', 'notification.import_row_unknown_person', 'notification.import_row_person_ambiguous', 'notification.import_row_unknown_project', 'notification.import_row_unknown_board'];

        return $this->make(Language::class, [
            // A cell message takes the same arguments as its row message.
            '__' => fn (string $index, string $default = '') => match (true) {
                in_array($index, $noArgument, true) => $index,
                in_array(str_replace('import_cell_', 'import_row_', $index), $oneArgument, true) => $index.'|%1$s',
                in_array(str_replace('import_cell_', 'import_row_', $index), $twoArguments, true) => $index.'|%1$s|%2$s',
                default => $index.'|%1$s|%2$s|%3$s',
            },
        ]);
    }

    /**
     * A stored to-do or milestone.
     */
    private function ticket(int $id, string $type): TicketModel
    {
        $ticket = new TicketModel;
        $ticket->id = $id;
        $ticket->type = $type;

        return $ticket;
    }

    /**
     * @param  array<int, array{0: string, 1: array<string, mixed>}>  $calls
     * @param  array<string, mixed>  $ticketOverrides  Extra stubbed Tickets service methods.
     * @param  array<string, mixed>  $projectOverrides  Stubbed Projects service methods.
     */
    private function connector(array &$calls, array $ticketOverrides = [], array $projectOverrides = [], array $userOverrides = [], array $goalOverrides = [], array $ideaOverrides = [], array $ticketRepoOverrides = []): Connector
    {
        $tickets = $this->make(Tickets::class, array_merge([
            'updateTicket' => function ($values) use (&$calls) {
                $calls[] = ['update', $values];

                return true;
            },
            'addTicket' => function ($values) use (&$calls) {
                $calls[] = ['add', $values];

                return 1;
            },
            'getTicketTypes' => fn () => ['task', 'subtask', 'story', 'bug'],
            // Every Id names a to-do the person can see, unless a test says otherwise.
            'getTicket' => fn ($id) => $this->ticket((int) $id, 'task'),
        ], $ticketOverrides));

        return new Connector(
            $this->make(Users::class, $userOverrides),
            $this->make(Projects::class, $projectOverrides),
            $tickets,
            $this->make(TicketRepository::class, array_merge([
                // To-dos the rows update are in project 9, unless a test says otherwise.
                'getProjectIdsOfTickets' => fn (array $ids) => array_fill_keys(array_map('intval', $ids), 9),
            ], $ticketRepoOverrides)),
            $this->make(Goalcanvas::class, $goalOverrides),
            $this->make(Ideas::class, $ideaOverrides),
            $this->language(),
        );
    }

    public function test_unresolved_status_is_omitted_and_resolved_status_is_kept(): void
    {
        $calls = [];
        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'State', 'leantimeField' => 'status'],
            ['sourceField' => 'Due', 'leantimeField' => 'dateToFinish'],
            ['sourceField' => 'Created', 'leantimeField' => 'date'],
        ];
        $base = ['Due' => '', 'Created' => '', 'projectId' => 9, 'editorId' => 1];
        $values = [
            // Existing ticket, status name did not resolve (parseTickets left it null).
            $base + ['ID' => '5', 'Title' => 'Existing', 'State' => 'Unknown', 'status' => null],
            // New ticket, status did not resolve.
            $base + ['ID' => '', 'Title' => 'New', 'State' => 'Unknown', 'status' => null],
            // Existing ticket with a resolved status.
            $base + ['ID' => '6', 'Title' => 'Resolved', 'State' => 'Doing', 'status' => 11],
        ];

        $result = $this->connector($calls)->importValues($fields, $values, 'tickets');

        $this->assertInstanceOf(ImportResult::class, $result);
        $this->assertTrue($result->isSuccessful());
        $this->assertSame(3, $result->imported);
        $this->assertSame('update', $calls[0][0]);
        $this->assertArrayNotHasKey('status', $calls[0][1], 'the stored status of an existing ticket is kept');
        $this->assertSame('add', $calls[1][0]);
        $this->assertArrayNotHasKey('status', $calls[1][1], 'a new ticket gets its project NEW status');
        $this->assertArrayNotHasKey('id', $calls[1][1], 'a blank id is not sent when adding');
        $this->assertSame(11, $calls[2][1]['status']);
    }

    public function test_a_new_to_do_gets_the_creation_date_of_the_file(): void
    {
        $calls = [];
        $fields = [
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Created', 'leantimeField' => 'date'],
        ];
        $base = ['projectId' => 9, 'editorId' => 1];

        $this->connector($calls)->importValues($fields, [
            $base + ['Title' => 'Old one', 'Created' => '2024-03-15 09:30'],
            $base + ['Title' => 'No date', 'Created' => ''],
        ], 'tickets');

        $this->assertSame(dtHelper()->parseUserDateTime('2024-03-15 09:30')->formatDateTimeForDb(), $calls[0][1]['date'], 'in the stored format (UTC), for the to-do service to keep');
        $this->assertArrayNotHasKey('date', $calls[1][1], 'without one, the to-do service uses the import day');
    }

    public function test_mapped_type_is_used_and_defaults_to_task(): void
    {
        $calls = [];
        $fields = [
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Issue Type', 'leantimeField' => 'type'],
        ];
        $values = [
            ['Summary' => 'A bug', 'Issue Type' => 'Bug', 'projectId' => 9, 'editorId' => 1],
            ['Summary' => 'No type', 'Issue Type' => '', 'projectId' => 9, 'editorId' => 1],
        ];

        $this->connector($calls)->importValues($fields, $values, 'tickets');

        $this->assertSame('bug', $calls[0][1]['type']);
        $this->assertSame('task', $calls[1][1]['type']);
    }

    public function test_milestone_work_dates_are_read_like_a_to_dos(): void
    {
        $calls = [];
        $this->connector($calls)->importValues(
            [
                ['sourceField' => 'Title', 'leantimeField' => 'headline'],
                ['sourceField' => 'Start', 'leantimeField' => 'editFrom'],
                ['sourceField' => 'End', 'leantimeField' => 'editTo'],
            ],
            [['Title' => 'Launch', 'Start' => '2026-11-25T09:00:00.000Z', 'End' => '2026-11-26', 'projectId' => 9, 'editorId' => 1]],
            'milestones'
        );

        $milestone = $calls[0][1];
        $this->assertInstanceOf(CarbonImmutable::class, $milestone['editFrom'], 'a time with fractions of a second reaches the ticket service already read');
        $this->assertSame('2026-11-25 09:00', $milestone['editFrom']->setTimezone('UTC')->format('Y-m-d H:i'));
        $this->assertSame(dtHelper()->parseUserDateTime('2026-11-26')->formatDateForUser(), $milestone['editTo']);
    }

    public function test_a_time_that_names_its_timezone_is_read_in_that_timezone(): void
    {
        $timezone = session('usersettings.timezone');
        session(['usersettings.timezone' => 'America/New_York']);
        app()->forgetInstance(\Leantime\Core\Support\DateTimeHelper::class);

        try {
            $calls = [];
            $this->connector($calls)->importValues(
                [
                    ['sourceField' => 'Title', 'leantimeField' => 'headline'],
                    ['sourceField' => 'Start', 'leantimeField' => 'editFrom'],
                    ['sourceField' => 'Due', 'leantimeField' => 'dateToFinish'],
                ],
                [
                    ['Title' => 'Zulu', 'Start' => '2026-11-25T09:00:00Z', 'Due' => '2026-11-26T02:00:00Z', 'projectId' => 9, 'editorId' => 1],
                    ['Title' => 'Compact', 'Start' => '20261125T090000Z', 'Due' => '', 'projectId' => 9, 'editorId' => 1],
                    ['Title' => 'Offset', 'Start' => '2026-11-25T09:00:00+02:00', 'Due' => '', 'projectId' => 9, 'editorId' => 1],
                    ['Title' => 'Local', 'Start' => '2026-11-25 09:00', 'Due' => '', 'projectId' => 9, 'editorId' => 1],
                ],
                'tickets'
            );

            $utc = fn (int $row) => $calls[$row][1]['editFrom']->setTimezone('UTC')->format('Y-m-d H:i');
            $this->assertSame('2026-11-25 09:00', $utc(0), '09:00Z is 09:00 UTC, not 09:00 in New York');
            $this->assertSame('2026-11-25 09:00', $utc(1), 'the compact form too');
            $this->assertSame('2026-11-25 07:00', $utc(2), 'an offset is honoured');
            $this->assertSame('2026-11-25 14:00', $utc(3), 'a time without a timezone is the person\'s own');
            $this->assertSame(
                dtHelper()->parseUserDateTime('2026-11-25')->formatDateForUser(),
                $calls[0][1]['dateToFinish'],
                '02:00 UTC on the 26th is still the 25th in New York'
            );
        } finally {
            session(['usersettings.timezone' => $timezone]);
            app()->forgetInstance(\Leantime\Core\Support\DateTimeHelper::class);
        }
    }

    public function test_work_dates_come_from_their_own_columns_and_unmapped_dates_are_left_out(): void
    {
        $calls = [];
        $mapped = [
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Due', 'leantimeField' => 'dateToFinish'],
            ['sourceField' => 'Start', 'leantimeField' => 'editFrom'],
            ['sourceField' => 'End', 'leantimeField' => 'editTo'],
        ];
        $values = [
            ['Title' => 'Planned', 'Due' => '2026-12-05', 'Start' => '2026-11-25T09:00:00Z', 'End' => ' ', 'projectId' => 9, 'editorId' => 1],
            ['Title' => 'Whole days', 'Due' => '', 'Start' => '2026-11-25', 'End' => '2026-11-26', 'projectId' => 9, 'editorId' => 1],
            ['Title' => 'Compact', 'Due' => '', 'Start' => '20261125T090000Z', 'End' => '', 'projectId' => 9, 'editorId' => 1],
        ];

        $this->connector($calls)->importValues($mapped, $values, 'tickets');

        $start = $calls[0][1]['editFrom'];
        $this->assertInstanceOf(CarbonImmutable::class, $start, 'a cell with a time keeps it');
        $this->assertSame('2026-11-25 09:00', $start->setTimezone('UTC')->format('Y-m-d H:i'), 'Edit From is its own value, not the due date');
        $this->assertArrayNotHasKey('editTo', $calls[0][1], 'a blank Edit To is left out');

        // Date-only cells go to the ticket service as dates, so it applies start / end of day
        // instead of the current time of day.
        $this->assertIsString($calls[1][1]['editFrom']);
        $this->assertSame(dtHelper()->parseUserDateTime('2026-11-26')->formatDateForUser(), $calls[1][1]['editTo']);

        $compact = $calls[2][1]['editFrom'];
        $this->assertInstanceOf(CarbonImmutable::class, $compact, 'a compact ISO 8601 time (20261125T090000Z) is a time too');
        $this->assertSame('2026-11-25 09:00', $compact->setTimezone('UTC')->format('Y-m-d H:i'), 'the parsed time is passed on, not a day boundary');

        $calls = [];
        $this->connector($calls)->importValues(
            [['sourceField' => 'ID', 'leantimeField' => 'id'], ['sourceField' => 'Title', 'leantimeField' => 'headline']],
            [['ID' => '12', 'Title' => 'Renamed', 'projectId' => 9, 'editorId' => 1]],
            'tickets'
        );

        $this->assertSame('update', $calls[0][0]);
        foreach (['dateToFinish', 'editFrom', 'editTo'] as $unmapped) {
            $this->assertArrayNotHasKey($unmapped, $calls[0][1], "an unmapped {$unmapped} keeps the stored value");
        }
    }

    public function test_a_failed_row_after_a_blank_row_is_reported_with_its_own_row_number(): void
    {
        $calls = [];
        $connector = $this->connector($calls, [
            'addTicket' => fn ($values) => $values['headline'] === '' ? ['msg' => 'notifications.ticket_save_error_no_headline', 'type' => 'error'] : 7,
        ]);

        $fields = [['sourceField' => 'Title', 'leantimeField' => 'headline']];
        // Row 2 is fine, row 3 was blank (the file reader skipped it), row 4 fails.
        $values = [
            ['Title' => 'Fine', 'projectId' => 9, 'editorId' => 1, ImportTable::ROW_KEY => '2'],
            ['Title' => '', 'projectId' => 9, 'editorId' => 1, ImportTable::ROW_KEY => '4'],
        ];

        $result = $connector->importValues($fields, $values, 'tickets');

        $this->assertSame([4], array_column($result->failures, 'row'));
    }

    public function test_failed_rows_are_reported_with_their_row_number_and_do_not_stop_the_import(): void
    {
        $calls = [];
        $connector = $this->connector($calls, [
            'addTicket' => function ($values) use (&$calls) {
                $calls[] = ['add', $values];

                return match ($values['headline']) {
                    '' => ['msg' => 'notifications.ticket_save_error_no_headline', 'type' => 'error'],
                    'Throws' => throw new \RuntimeException('Ben Ortiz is not on the team'),
                    'False' => false,
                    default => 7,
                };
            },
        ]);

        $fields = [['sourceField' => 'Title', 'leantimeField' => 'headline']];
        $values = [
            ['Title' => 'Fine', 'projectId' => 9, 'editorId' => 1],
            ['Title' => '', 'projectId' => 9, 'editorId' => 1],
            ['Title' => 'Throws', 'projectId' => 9, 'editorId' => 1],
            ['Title' => 'False', 'projectId' => 9, 'editorId' => 1],
            ['Title' => 'Also fine', 'projectId' => 9, 'editorId' => 1],
        ];

        $result = $connector->importValues($fields, $values, 'tickets');

        $this->assertCount(5, $calls, 'every row is attempted');
        $this->assertSame(2, $result->imported);
        $this->assertSame(3, $result->failedCount());
        $this->assertSame(3, $result->failures[0]['row'], 'the second record is spreadsheet row 3');
        $this->assertStringStartsWith('notifications.ticket_save_error_no_headline', $result->failures[0]['message']);
        $this->assertSame(4, $result->failures[1]['row']);
        $this->assertSame('notification.import_row_save_uncertain|Ben Ortiz is not on the team', $result->failures[1]['message'], 'a thrown error may come after the save, so the person is told to check first');
        $this->assertSame(5, $result->failures[2]['row']);
        $this->assertStringStartsWith('notification.import_row_not_saved', $result->failures[2]['message']);
    }

    public function test_update_errors_are_reported(): void
    {
        $calls = [];
        $connector = $this->connector($calls, [
            'updateTicket' => fn () => ['msg' => 'notifications.ticket_save_error_no_access', 'type' => 'error'],
        ]);

        $result = $connector->importValues(
            [['sourceField' => 'ID', 'leantimeField' => 'id'], ['sourceField' => 'Title', 'leantimeField' => 'headline']],
            [['ID' => '12', 'Title' => 'Not mine', 'projectId' => 9, 'editorId' => 1]],
            'tickets'
        );

        $this->assertFalse($result->isSuccessful());
        $this->assertSame(0, $result->imported);
    }

    public function test_review_flags_unknown_types_every_bad_date_column_and_assignees_off_the_team(): void
    {
        $calls = [];
        $connector = $this->connector(
            $calls,
            ['getStatusLabels' => fn () => []],
            [
                'getAllProjects' => fn () => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name) => $name === 'Website' ? 9 : false,
                'isUserAssignedToProject' => fn (int $userId, int $projectId) => $userId !== 2,
            ],
            ['getUserByEmail' => fn ($email) => ['id' => $email === 'ben@example.com' ? 2 : 1]],
        );

        $fields = [
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Assignee', 'leantimeField' => 'editorId'],
            ['sourceField' => 'Type', 'leantimeField' => 'type'],
            ['sourceField' => 'Created', 'leantimeField' => 'date'],
            ['sourceField' => 'Due', 'leantimeField' => 'dateToFinish'],
        ];
        $values = [
            ['Title' => 'One', 'Project' => 'Website', 'Assignee' => 'ada@example.com', 'Type' => 'Story', 'Created' => '2026-11-01', 'Due' => '2026-12-01'],
            ['Title' => 'Two', 'Project' => 'Website', 'Assignee' => 'ben@example.com', 'Type' => 'Epic', 'Created' => '2026-11-01', 'Due' => '01/Dec/26 9:00 AM'],
            ['Title' => 'Three', 'Project' => 'Website', 'Assignee' => 'ada@example.com', 'Type' => 'Subtask', 'Created' => '', 'Due' => ''],
        ];

        $flags = $connector->parseValues($fields, $values, 'tickets');
        $joined = implode("\n", $flags);

        $this->assertStringContainsString('notification.import_row_invalid_type|3|Epic|task, story, bug', $joined);
        $this->assertStringContainsString('notification.import_row_invalid_type|4|Subtask|', $joined, 'subtasks need a parent');
        $this->assertStringContainsString('notification.import_row_invalid_date|3|Due|01/Dec/26 9:00 AM', $joined, 'the second date column is checked too');
        $this->assertStringContainsString('notification.import_row_assignee_not_on_team|3|ben@example.com|Website', $joined);
        $this->assertStringNotContainsString('|2|', $joined, 'the valid first row is not flagged');
    }

    public function test_the_review_flags_an_impossible_date_instead_of_rolling_it_over(): void
    {
        $calls = [];
        $connector = $this->connector(
            $calls,
            ['getStatusLabels' => fn () => []],
            [
                'getAllProjects' => fn () => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name) => 9,
                'isUserAssignedToProject' => fn () => true,
            ],
            ['getUserByEmail' => fn ($email) => ['id' => 1]],
        );

        $fields = [
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Due', 'leantimeField' => 'dateToFinish'],
        ];
        $values = [
            ['Title' => 'One', 'Project' => 'Website', 'Due' => '2026-02-28 09:00:00'],
            ['Title' => 'Two', 'Project' => 'Website', 'Due' => '2026-02-31 09:00:00'],
            ['Title' => 'Three', 'Project' => 'Website', 'Due' => '2026-02-31T09:00:00Z'],
            ['Title' => 'Four', 'Project' => 'Website', 'Due' => '2026-11-25 25:00:00'],
        ];

        $joined = implode("\n", $connector->parseValues($fields, $values, 'tickets'));

        // Without the check, 31 February is read as 3 March and hour 25 as the next day.
        $this->assertStringContainsString('notification.import_row_invalid_date|3|Due|2026-02-31 09:00:00', $joined);
        $this->assertStringContainsString('notification.import_row_invalid_date|4|Due|2026-02-31T09:00:00Z', $joined);
        $this->assertStringContainsString('notification.import_row_invalid_date|5|Due|2026-11-25 25:00:00', $joined);
        $this->assertStringNotContainsString('|2|', $joined, '28 February is a real date');
    }

    public function test_a_column_named_0_is_checked_like_any_other(): void
    {
        $calls = [];
        $connector = $this->connector(
            $calls,
            ['getStatusLabels' => fn () => []],
            [
                'getAllProjects' => fn () => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name) => 9,
                'isUserAssignedToProject' => fn () => true,
            ],
            ['getUserByEmail' => fn ($email) => ['id' => 1]],
        );

        // "0" is a column heading like any other, though PHP reads the string "0" as false.
        $fields = [
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => '0', 'leantimeField' => 'type'],
        ];
        $values = [
            ['Title' => 'One', 'Project' => 'Website', '0' => 'Story'],
            ['Title' => 'Two', 'Project' => 'Website', '0' => 'Spaceship'],
        ];

        $joined = implode("\n", $connector->parseValues($fields, $values, 'tickets'));

        $this->assertStringContainsString('notification.import_row_invalid_type|3|Spaceship|', $joined);
        $this->assertStringNotContainsString('|2|', $joined);
    }

    public function test_a_users_email_column_named_0_is_still_checked(): void
    {
        $calls = [];
        $connector = $this->connector($calls, [], [], ['getUserByEmail' => fn () => false]);

        $fields = [
            ['sourceField' => '0', 'leantimeField' => 'user'],
            ['sourceField' => 'First', 'leantimeField' => 'firstname'],
            ['sourceField' => 'Role', 'leantimeField' => 'role'],
            ['sourceField' => 'Invite', 'leantimeField' => 'sendInvite'],
        ];
        $values = [['0' => 'not-an-email', 'First' => 'Ada', 'Role' => 'wizard', 'Invite' => 'maybe']];

        $joined = implode("\n", $connector->parseValues($fields, $values, 'users'));

        $this->assertStringContainsString('notification.import_row_not_an_email|2|not-an-email', $joined);
        $this->assertStringContainsString('notification.import_row_invalid_role|2|wizard|', $joined);
        $this->assertStringContainsString('notification.import_row_yes_or_no|2|maybe|', $joined);
    }

    public function test_a_users_import_updates_invites_adds_and_carries_on_after_a_failed_row(): void
    {
        $saves = [];
        $calls = [];
        $connector = $this->connector($calls, [], [], [
            'getUser' => fn ($id) => ['id' => (int) $id, 'user' => 'old@example.com', 'firstname' => 'Old', 'role' => 20, 'status' => 'a'],
            'editUser' => function ($values, $id) use (&$saves) {
                $saves[] = ['edit', $values, $id];

                return true;
            },
            'createUserInvite' => function ($values) use (&$saves) {
                $saves[] = ['invite', $values];

                return '41';
            },
            'addUser' => function ($values) use (&$saves) {
                $saves[] = ['add', $values];
                if ($values['firstname'] === 'Broken') {
                    throw new \RuntimeException('The email is taken');
                }

                return 42;
            },
        ]);

        $fields = [
            ['sourceField' => 'Email', 'leantimeField' => 'user'],
            ['sourceField' => 'First', 'leantimeField' => 'firstname'],
            ['sourceField' => 'Role', 'leantimeField' => 'role'],
            ['sourceField' => 'Invite', 'leantimeField' => 'sendInvite'],
        ];
        // As the review leaves them: id resolved from the email, sendInvite read as true/false,
        // the role as its key.
        $values = [
            ['Email' => 'ada@example.com', 'First' => 'Ada', 'Role' => 30, 'Invite' => 'no', 'id' => 5, 'sendInvite' => false],
            ['Email' => 'ben@example.com', 'First' => 'Ben', 'Role' => 20, 'Invite' => 'yes', 'sendInvite' => true],
            ['Email' => 'taken@example.com', 'First' => 'Broken', 'Role' => 20, 'Invite' => 'no', 'sendInvite' => false],
            ['Email' => 'cy@example.com', 'First' => 'Cy', 'Role' => 20, 'Invite' => 'no', 'sendInvite' => false],
        ];

        $result = $connector->importValues($fields, $values, 'users');

        $this->assertSame(['edit', 'invite', 'add', 'add'], array_column($saves, 0), 'a known email is updated, the rest invited or added; the row after a failure is still saved');
        $this->assertSame(3, $result->imported);
        $this->assertSame([['row' => 4, 'message' => 'notification.import_row_save_uncertain|The email is taken']], $result->failures);

        [, $edited, $editedId] = $saves[0];
        $this->assertSame(5, $editedId);
        $this->assertSame(['ada@example.com', 'Ada', 30, 'a'], [$edited['user'], $edited['firstname'], $edited['role'], $edited['status']], 'the file\'s values over the stored user; what the file lacks stays');

        foreach (array_slice($saves, 1) as [$how, $saved]) {
            $this->assertArrayNotHasKey('sendInvite', $saved, $how.': sendInvite only decides how the user is created');
            $this->assertArrayNotHasKey('id', $saved, $how.': the id comes from the email, not the file');
            $this->assertSame(['csvImport', 1], [$saved['source'], $saved['notifications']]);
        }
        $this->assertArrayNotHasKey('status', $saves[1][1], 'an invite sets its own status');
        $this->assertSame('a', $saves[3][1]['status'], 'an added user is active');
        $this->assertNotEmpty($saves[3][1]['password'], 'and gets a random password');
    }

    public function test_the_review_looks_up_each_person_status_and_team_once(): void
    {
        $calls = [];
        $lookups = [];
        $connector = $this->connector(
            $calls,
            [],
            [
                'getAllProjects' => fn () => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name) => 9,
                'isUserAssignedToProject' => function (int $userId, int $projectId) use (&$lookups) {
                    $lookups[] = 'team '.$userId;

                    return true;
                },
            ],
            ['getUserByEmail' => function ($email) use (&$lookups) {
                $lookups[] = 'user '.$email;

                return $email === 'ada@example.com' ? ['id' => 1] : false;
            }],
            [],
            [],
            ['getStatusIdByName' => function ($name, $projectId) use (&$lookups) {
                $lookups[] = 'status '.$name;

                return $name === 'Done' ? 0 : false;
            }],
        );

        $fields = [
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Assignee', 'leantimeField' => 'editorId'],
            ['sourceField' => 'Status', 'leantimeField' => 'status'],
        ];
        $row = fn (string $title, string $email, string $status) => ['Title' => $title, 'Project' => 'Website', 'Assignee' => $email, 'Status' => $status];
        $flags = $connector->parseValues($fields, [
            $row('One', 'ada@example.com', 'Done'),
            $row('Two', 'ada@example.com', 'Done'),
            $row('Three', 'nobody@example.com', 'Waiting'),
            $row('Four', 'nobody@example.com', 'Waiting'),
            $row('Five', 'ada@example.com', 'Done'),
        ], 'tickets');

        $this->assertSame(
            ['user ada@example.com', 'user nobody@example.com', 'status Done', 'status Waiting', 'team 1'],
            $lookups,
            'a large file names the same people and statuses on many rows: each is looked up once'
        );
        $this->assertSame(2, substr_count(implode("\n", $flags), 'notification.import_row_unknown_email'), 'every row is still checked');
    }

    public function test_a_flagged_review_leaves_nothing_to_import(): void
    {
        // An earlier clean review of another file left rows waiting.
        session(['serValues' => serialize([['Title' => 'Old']]), 'serFields' => serialize([['sourceField' => 'Title', 'leantimeField' => 'headline']]), 'serImportToken' => 'earlier']);

        $calls = [];
        $flags = $this->connector($calls)->parseValues(
            [['sourceField' => 'Title', 'leantimeField' => 'headline']],
            [['Title' => 'No project column']],
            'tickets'
        );

        $this->assertNotEmpty($flags);
        $this->assertNull(session('serValues'), 'rows the review rejected are not stored for the import step');
        $this->assertNull(session('serImportToken'));
    }

    public function test_an_id_that_matches_nothing_is_reported_instead_of_counted(): void
    {
        $calls = [];
        $edited = [];
        $connector = $this->connector(
            $calls,
            [],
            [
                'getProject' => fn (int $id) => $id === 3 ? ['id' => 3] : false,
                'editProject' => function ($values, $id) use (&$edited) {
                    $edited[] = ['project', $id];
                },
            ],
            [],
            [
                'getSingleCanvasItem' => fn (int $id) => match ($id) {
                    20 => ['canvasId' => 5, 'box' => 'goal'],
                    21 => ['canvasId' => 5, 'box' => 'idea'],
                    default => false,
                },
                'editCanvasItem' => function ($values) use (&$edited) {
                    $edited[] = ['goal', $values['itemId']];
                },
            ],
            [
                'getSingleCanvasItem' => fn (int $id) => $id === 30 ? ['canvasId' => 7] : false,
                'editCanvasItem' => function ($values) use (&$edited) {
                    $edited[] = ['idea', $values['itemId']];
                },
            ],
        );

        $projects = $connector->importValues(
            [['sourceField' => 'ID', 'leantimeField' => 'id'], ['sourceField' => 'Name', 'leantimeField' => 'name']],
            [['ID' => '3', 'Name' => 'Kept'], ['ID' => '404', 'Name' => 'Missing'], ['ID' => '3.9', 'Name' => 'Not a whole number']],
            'projects'
        );
        $this->assertSame(1, $projects->imported);
        $this->assertSame([
            ['row' => 3, 'message' => 'notification.import_row_id_not_found|404'],
            ['row' => 4, 'message' => 'notification.import_row_id_not_found|3.9'],
        ], $projects->failures, '3.9 is not project 3');

        $goalFields = [['sourceField' => 'ID', 'leantimeField' => 'itemId'], ['sourceField' => 'Board', 'leantimeField' => 'canvasId']];
        $goals = $connector->importValues($goalFields, [
            ['ID' => '20', 'Board' => '5'],   // a goal on that board
            ['ID' => '21', 'Board' => '5'],   // not a goal
            ['ID' => '20', 'Board' => '6'],   // a goal, but on another board
            ['ID' => '0', 'Board' => '5'],    // not an id
            ['ID' => '20.5', 'Board' => '5'], // not goal 20
        ], 'goals');
        $this->assertSame(1, $goals->imported);
        $this->assertSame([3, 4, 5, 6], array_column($goals->failures, 'row'));

        $ideas = $connector->importValues($goalFields, [['ID' => '30', 'Board' => '7'], ['ID' => '30', 'Board' => '8'], ['ID' => '3e1', 'Board' => '7']], 'ideas');
        $this->assertSame(1, $ideas->imported);
        $this->assertSame([3, 4], array_column($ideas->failures, 'row'), '3e1 is not idea 30');

        $this->assertSame([['project', 3], ['goal', '20'], ['idea', '30']], $edited, 'only items that exist on the named board are edited');
    }

    public function test_a_mistyped_id_is_reported_and_never_adds_a_new_item(): void
    {
        $added = [];
        $calls = [];
        $record = function (string $what, mixed $id = 1) use (&$added) {
            return function () use (&$added, $what, $id) {
                $added[] = $what;

                return $id;
            };
        };
        $connector = $this->connector(
            $calls,
            ['addTicket' => $record('ticket'), 'getTicket' => fn () => false],
            ['addProject' => $record('project'), 'getProject' => fn () => false],
            [],
            ['addCanvasItem' => $record('goal', '1'), 'getSingleCanvasItem' => fn () => false],
            ['addCanvasItem' => $record('idea', '1'), 'getSingleCanvasItem' => fn () => false],
        );
        // Not blank, so meant to name an item, but no Id: each row fails instead of adding a copy.
        $mistyped = ['#12', '12a', 'abc'];
        $rows = fn (string $idColumn, array $more) => array_map(fn ($id) => [$idColumn => $id] + $more, $mistyped);

        $results = [
            'tickets' => $connector->importValues([['sourceField' => 'ID', 'leantimeField' => 'id'], ['sourceField' => 'Title', 'leantimeField' => 'headline']], $rows('ID', ['Title' => 'T']), 'tickets'),
            'milestones' => $connector->importValues([['sourceField' => 'ID', 'leantimeField' => 'id'], ['sourceField' => 'Title', 'leantimeField' => 'headline']], $rows('ID', ['Title' => 'M']), 'milestones'),
            'projects' => $connector->importValues([['sourceField' => 'ID', 'leantimeField' => 'id'], ['sourceField' => 'Name', 'leantimeField' => 'name']], $rows('ID', ['Name' => 'P']), 'projects'),
            'goals' => $connector->importValues([['sourceField' => 'ID', 'leantimeField' => 'itemId'], ['sourceField' => 'Board', 'leantimeField' => 'canvasId']], $rows('ID', ['Board' => '5']), 'goals'),
            'ideas' => $connector->importValues([['sourceField' => 'ID', 'leantimeField' => 'itemId'], ['sourceField' => 'Board', 'leantimeField' => 'canvasId']], $rows('ID', ['Board' => '7']), 'ideas'),
        ];

        $this->assertSame([], $added, 'no mistyped Id adds an item');
        foreach ($results as $entity => $result) {
            $this->assertSame(0, $result->imported, $entity);
            $this->assertSame(array_map(fn ($id) => 'notification.import_row_id_not_found|'.$id, $mistyped), array_column($result->failures, 'message'), $entity);
        }

        // A blank Id is a new item.
        $connector->importValues([['sourceField' => 'ID', 'leantimeField' => 'id'], ['sourceField' => 'Title', 'leantimeField' => 'headline']], [['ID' => ' ', 'Title' => 'New']], 'tickets');
        $this->assertSame(['ticket'], $added);
    }

    public function test_a_to_do_or_milestone_id_must_name_one_of_its_kind(): void
    {
        $calls = [];
        $connector = $this->connector($calls, [
            'getTicket' => fn ($id) => match ((int) $id) {
                12 => $this->ticket(12, 'task'),
                40 => $this->ticket(40, 'milestone'),
                default => false,   // doesn't exist, or the person can't see it
            },
        ]);
        $fields = [['sourceField' => 'ID', 'leantimeField' => 'id'], ['sourceField' => 'Title', 'leantimeField' => 'headline']];

        $todos = $connector->importValues($fields, [
            ['ID' => '12', 'Title' => 'A to-do'],
            ['ID' => '404', 'Title' => 'Missing'],
            ['ID' => '40', 'Title' => 'A milestone'],
            ['ID' => '0', 'Title' => 'Not an id'],
            ['ID' => '12.9', 'Title' => 'Not to-do 12'],
        ], 'tickets');
        $this->assertSame(1, $todos->imported);
        $this->assertSame([
            ['row' => 3, 'message' => 'notification.import_row_id_not_found|404'],
            ['row' => 4, 'message' => 'notification.import_row_id_not_found|40'],
            ['row' => 5, 'message' => 'notification.import_row_id_not_found|0'],
            ['row' => 6, 'message' => 'notification.import_row_id_not_found|12.9'],
        ], $todos->failures, 'a milestone is never turned into a to-do, and 12.9 is not to-do 12');

        $milestones = $connector->importValues($fields, [
            ['ID' => '40', 'Title' => 'A milestone'],
            ['ID' => '12', 'Title' => 'A to-do'],
        ], 'milestones');
        $this->assertSame(1, $milestones->imported);
        $this->assertSame([3], array_column($milestones->failures, 'row'), 'a to-do is never turned into a milestone');

        $this->assertSame(['12', '40'], array_map(fn ($call) => (string) $call[1]['id'], $calls), 'only Ids of the right kind are updated');
    }

    public function test_an_update_that_keeps_an_assignee_who_left_the_team_is_not_flagged(): void
    {
        $calls = [];
        $connector = $this->connector(
            $calls,
            ['getStatusLabels' => fn () => []],
            [
                'getAllProjects' => fn () => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name) => $name === 'Website' ? 9 : false,
                // Ben (2) has left the team.
                'isUserAssignedToProject' => fn (int $userId, int $projectId) => $userId !== 2,
            ],
            ['getUserByEmail' => fn ($email) => ['id' => $email === 'ben@example.com' ? 2 : 1]],
            [],
            [],
            ['getTicket' => function ($id) {
                $ticket = new TicketModel;
                $ticket->id = (int) $id;
                $ticket->editorId = (int) $id === 12 ? 2 : 1;

                return $ticket;
            }],
        );

        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Assignee', 'leantimeField' => 'editorId'],
        ];
        $values = [
            // To-do 12 is already Ben's: renaming it is fine.
            ['ID' => '12', 'Title' => 'Renamed', 'Project' => 'Website', 'Assignee' => 'ben@example.com'],
            // To-do 13 is Ada's: giving it to Ben adds someone off the team.
            ['ID' => '13', 'Title' => 'Moved to Ben', 'Project' => 'Website', 'Assignee' => 'ben@example.com'],
        ];

        $joined = implode("\n", $connector->parseValues($fields, $values, 'tickets'));

        $this->assertStringNotContainsString('import_row_assignee_not_on_team|2|', $joined);
        $this->assertStringContainsString('notification.import_row_assignee_not_on_team|3|ben@example.com|Website', $joined);
    }

    public function test_a_clean_review_stores_its_entity_with_the_rows(): void
    {
        $calls = [];
        $connector = $this->connector(
            $calls,
            ['getStatusLabels' => fn () => []],
            [
                'getAllProjects' => fn () => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name) => 9,
                'isUserAssignedToProject' => fn () => true,
            ],
        );

        $flags = $connector->parseValues(
            [['sourceField' => 'Title', 'leantimeField' => 'headline'], ['sourceField' => 'Project', 'leantimeField' => 'projectName']],
            [['Title' => 'One', 'Project' => 'Website']],
            'tickets'
        );

        $this->assertSame([], $flags);
        $this->assertSame('tickets', (new \Leantime\Domain\Connector\Services\ReviewedRows)->load()['entity'], 'the entity is stored with the rows');
        $this->assertNotEmpty(session('serImportToken'));
    }

    public function test_several_columns_mapped_to_tags_are_combined(): void
    {
        $calls = [];
        $fields = [
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Labels', 'leantimeField' => 'tags'],
            ['sourceField' => 'Labels (2)', 'leantimeField' => 'tags'],
            ['sourceField' => 'Labels (3)', 'leantimeField' => 'tags'],
        ];
        $values = [['Summary' => 'Fix login', 'Labels' => 'auth', 'Labels (2)' => '', 'Labels (3)' => 'urgent', 'projectId' => 9, 'editorId' => 1]];

        $this->connector($calls)->importValues($fields, $values, 'tickets');

        $this->assertSame('auth,urgent', $calls[0][1]['tags']);
    }

    public function test_a_field_that_takes_one_value_mapped_from_two_columns_is_flagged(): void
    {
        $calls = [];
        $connector = $this->connector(
            $calls,
            ['getStatusLabels' => fn () => []],
            [
                'getAllProjects' => fn () => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name) => 9,
                'isUserAssignedToProject' => fn () => true,
            ],
        );

        $flags = $connector->parseValues([
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Issue key', 'leantimeField' => 'headline'],
            ['sourceField' => 'Labels', 'leantimeField' => 'tags'],
            ['sourceField' => 'Labels (2)', 'leantimeField' => 'tags'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
        ], [['Summary' => 'One', 'Issue key' => 'WEB-1', 'Labels' => 'a', 'Labels (2)' => 'b', 'Project' => 'Website']], 'tickets');

        $this->assertSame(['notification.import_mapped_twice|Title|Summary, Issue key'], $flags, 'Tags may come from several columns; Title may not');
        $this->assertSame('', (new \Leantime\Domain\Connector\Services\ReviewedRows)->token(), 'nothing is kept for import');
    }

    public function test_messages_use_the_row_number_of_the_spreadsheet(): void
    {
        $calls = [];
        $connector = $this->connector($calls, [
            'addTicket' => fn ($values) => $values['headline'] === '' ? ['msg' => 'notifications.ticket_save_error_no_headline', 'type' => 'error'] : 7,
        ]);

        // Headings on row 4 and an empty row 6 that was skipped: the records are rows 5 and 7.
        $result = $connector->importValues(
            [['sourceField' => 'Title', 'leantimeField' => 'headline']],
            [
                ['Title' => 'Fine', Connector::ROW_KEY => '5', 'projectId' => 9, 'editorId' => 1],
                ['Title' => '', Connector::ROW_KEY => '7', 'projectId' => 9, 'editorId' => 1],
            ],
            'tickets'
        );

        $this->assertSame(7, $result->failures[0]['row']);
    }

    public function test_without_an_assignee_column_new_rows_are_mine_and_updates_keep_their_assignee(): void
    {
        session(['userdata.id' => 5]);
        $calls = [];
        $connector = $this->connector($calls, [], [
            'getAllProjects' => fn () => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name) => $name === 'Website' ? 9 : false,
            'isUserAssignedToProject' => fn () => true,
        ]);

        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
        ];
        $flags = $connector->parseValues($fields, [
            ['ID' => '', 'Title' => 'New', 'Project' => 'Website'],
            ['ID' => '12', 'Title' => 'Renamed', 'Project' => ''],
        ], 'tickets');
        $this->assertSame([], $flags);

        $rows = (new ReviewedRows)->load()['values'];
        $result = $connector->importValues($fields, $rows, 'tickets');

        $this->assertSame([2, 1], [$result->imported, $result->updated], 'the Done page says 1 new, 1 updated');
        $this->assertSame(['add', 5], [$calls[0][0], $calls[0][1]['editorId']]);
        $this->assertSame(9, $calls[0][1]['projectId']);
        $this->assertSame('update', $calls[1][0]);
        $this->assertArrayNotHasKey('editorId', $calls[1][1], 'an update without an Assigned To column keeps its assignee');
        $this->assertArrayNotHasKey('projectId', $calls[1][1], 'an update with an empty Project cell stays in its project');
    }

    public function test_leave_unassigned_clears_the_assignee_of_an_update_and_an_empty_cell_keeps_it(): void
    {
        $calls = [];
        $connector = $this->connector($calls, [], [
            'getAllProjects' => fn () => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name) => $name === 'Website' ? 9 : false,
            'isUserAssignedToProject' => fn () => true,
        ]);

        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Assignee', 'leantimeField' => 'editorId'],
        ];
        // "Leave unassigned" chosen on the check step for "Zed Nobody" in row 2; row 3's cell is empty.
        $flags = $connector->parseValues($fields, [
            ['ID' => '12', 'Title' => 'Was Zed', 'Assignee' => ReviewFixes::EMPTY],
            ['ID' => '13', 'Title' => 'Empty cell', 'Assignee' => ''],
        ], 'tickets');
        $this->assertSame([], $flags);

        $rows = (new ReviewedRows)->load()['values'];
        $connector->importValues($fields, $rows, 'tickets');

        $this->assertSame(['update', ''], [$calls[0][0], $calls[0][1]['editorId']], '"Leave unassigned" clears the assignee');
        $this->assertArrayNotHasKey('editorId', $calls[1][1], 'an empty cell on an update keeps the assignee');
    }

    public function test_a_milestone_update_without_an_assignee_column_keeps_its_assignee(): void
    {
        session(['userdata.id' => 5]);
        $calls = [];
        $connector = $this->connector($calls, [
            'getTicket' => fn ($id) => $this->ticket((int) $id, 'milestone'),
        ], [
            'getAllProjects' => fn () => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name) => $name === 'Website' ? 9 : false,
            'isUserAssignedToProject' => fn () => true,
        ]);

        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'From', 'leantimeField' => 'editFrom'],
            ['sourceField' => 'To', 'leantimeField' => 'editTo'],
        ];
        $flags = $connector->parseValues($fields, [
            ['ID' => '', 'Title' => 'Launch', 'Project' => 'Website', 'From' => '2026-12-01', 'To' => '2026-12-05'],
            ['ID' => '40', 'Title' => 'Renamed', 'Project' => 'Website', 'From' => '2026-12-01', 'To' => '2026-12-05'],
        ], 'milestones');
        $this->assertSame([], $flags);

        $connector->importValues($fields, (new ReviewedRows)->load()['values'], 'milestones');

        $this->assertSame(['add', 5], [$calls[0][0], $calls[0][1]['editorId']]);
        $this->assertSame('update', $calls[1][0]);
        $this->assertArrayNotHasKey('editorId', $calls[1][1], 'a milestone update without an Assigned To column keeps its assignee');
    }

    public function test_people_are_found_by_email_or_full_name_and_an_empty_cell_leaves_a_new_row_unassigned(): void
    {
        $calls = [];
        $connector = $this->connector($calls, [], [
            'getAllProjects' => fn () => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name) => $name === 'Website' ? 9 : false,
            'isUserAssignedToProject' => fn () => true,
        ], [
            'getUserByEmail' => fn ($email) => $email === 'ada@example.com' ? ['id' => 1] : false,
            'getAll' => fn () => [
                ['id' => 1, 'firstname' => 'Ada', 'lastname' => 'Lovelace'],
                ['id' => 2, 'firstname' => 'Ben', 'lastname' => 'Ortiz'],
                ['id' => 3, 'firstname' => 'Sam', 'lastname' => 'Lee'],
                ['id' => 4, 'firstname' => 'Sam', 'lastname' => 'Lee'],
            ],
        ]);

        $fields = [
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Assignee', 'leantimeField' => 'editorId'],
        ];
        $values = [
            ['Title' => 'By email', 'Project' => 'Website', 'Assignee' => 'ada@example.com'],
            ['Title' => 'By name', 'Project' => 'Website', 'Assignee' => '  ben   ortiz '],
            ['Title' => 'Nobody', 'Project' => 'Website', 'Assignee' => ''],
        ];
        $this->assertSame([], $connector->parseValues($fields, $values, 'tickets'));

        $rows = (new ReviewedRows)->load()['values'];
        $this->assertSame([1, 2, ''], array_column($rows, 'editorId'));

        $flags = implode("\n", $connector->parseValues($fields, [
            ['Title' => 'Unknown', 'Project' => 'Website', 'Assignee' => 'Cleo Park'],
            ['Title' => 'Twice', 'Project' => 'Website', 'Assignee' => 'Sam Lee'],
            ['Title' => 'Bad email', 'Project' => 'Website', 'Assignee' => 'cleo@example.com'],
        ], 'tickets'));
        $this->assertStringContainsString('notification.import_row_unknown_person|2|Cleo Park', $flags);
        $this->assertStringContainsString('notification.import_row_person_ambiguous|3|Sam Lee', $flags);
        $this->assertStringContainsString('notification.import_row_unknown_email|4|cleo@example.com', $flags);
    }

    public function test_a_chosen_project_takes_new_rows_that_name_none(): void
    {
        $calls = [];
        $connector = $this->connector($calls, [], [
            'getProject' => fn (int $id) => $id === 9 ? ['id' => 9, 'name' => 'Website'] : false,
            'getAllProjects' => fn () => [['id' => 9, 'name' => 'Website'], ['id' => 11, 'name' => 'Launch']],
            'getProjectIdByName' => fn ($all, $name) => $name === 'Launch' ? 11 : false,
            'isUserAssignedToProject' => fn () => true,
        ]);

        $titleOnly = [['sourceField' => 'Title', 'leantimeField' => 'headline']];

        $this->assertSame(['notification.import_choose_project'], $connector->parseValues($titleOnly, [['Title' => 'A']], 'tickets'));

        $this->assertSame([], $connector->parseValues($titleOnly, [['Title' => 'A'], ['Title' => 'B']], 'tickets', 9));
        $this->assertSame([9, 9], array_column((new ReviewedRows)->load()['values'], 'projectId'));

        // A Project column goes first; its empty cells take the chosen project.
        $withColumn = array_merge($titleOnly, [['sourceField' => 'Project', 'leantimeField' => 'projectName']]);
        $this->assertSame([], $connector->parseValues($withColumn, [['Title' => 'A', 'Project' => 'Launch'], ['Title' => 'B', 'Project' => '']], 'tickets', 9));
        $this->assertSame([11, 9], array_column((new ReviewedRows)->load()['values'], 'projectId'));

        // Without a chosen project, an empty cell is flagged with its row.
        $flags = $connector->parseValues($withColumn, [['Title' => 'A', 'Project' => '']], 'tickets');
        $this->assertSame(['notification.import_row_project_empty|2'], $flags);

        // A project that doesn't exist is not used.
        $this->assertSame(['notification.import_choose_project'], $connector->parseValues($titleOnly, [['Title' => 'A']], 'tickets', 404));
    }

    public function test_priority_names_become_numbers_and_unknown_priorities_are_flagged(): void
    {
        $calls = [];
        $connector = $this->connector($calls, [
            'getPriorityLabels' => fn () => ['1' => 'Critical', '2' => 'High', '3' => 'Medium', '4' => 'Low', '5' => 'Lowest'],
        ], [
            'getProject' => fn (int $id) => ['id' => 9, 'name' => 'Website'],
            'isUserAssignedToProject' => fn () => true,
        ]);

        $fields = [
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Priority', 'leantimeField' => 'priority'],
        ];
        $this->assertSame([], $connector->parseValues($fields, [
            ['Title' => 'A', 'Priority' => 'high'],
            ['Title' => 'B', 'Priority' => '4'],
            ['Title' => 'C', 'Priority' => ''],
        ], 'tickets', 9));
        $this->assertSame(['2', '4', ''], array_column((new ReviewedRows)->load()['values'], 'Priority'));

        $flags = $connector->parseValues($fields, [['Title' => 'A', 'Priority' => 'Urgent']], 'tickets', 9);
        $this->assertSame(['notification.import_row_invalid_priority|2|Urgent|1 Critical, 2 High, 3 Medium, 4 Low, 5 Lowest'], $flags);
    }

    public function test_hours_with_a_decimal_comma_are_read_and_other_text_is_flagged(): void
    {
        $this->assertSame('1.5', Connector::normalisedNumber('1,5'));
        $this->assertSame('1234.5', Connector::normalisedNumber('1.234,5'));
        $this->assertSame('1234.5', Connector::normalisedNumber('1,234.5'));
        $this->assertSame('2', Connector::normalisedNumber(' 2 '));
        $this->assertSame('1500', Connector::normalisedNumber("1\u{00A0}500"));
        $this->assertNull(Connector::normalisedNumber('2h'));

        $calls = [];
        $connector = $this->connector($calls, [], [
            'getProject' => fn (int $id) => ['id' => 9, 'name' => 'Website'],
            'isUserAssignedToProject' => fn () => true,
        ]);
        $fields = [
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Hours', 'leantimeField' => 'planHours'],
        ];

        $this->assertSame([], $connector->parseValues($fields, [['Title' => 'A', 'Hours' => '2,5']], 'tickets', 9));
        $this->assertSame('2.5', (new ReviewedRows)->load()['values'][0]['Hours']);

        $flags = $connector->parseValues($fields, [['Title' => 'A', 'Hours' => 'two']], 'tickets', 9);
        $this->assertSame(['notification.import_row_not_a_number|2|two|Planned Hours'], $flags);
    }

    public function test_dates_with_milliseconds_are_read(): void
    {
        $this->assertSame('2026-01-25T09:00:00Z', Connector::withoutFractionalSeconds('2026-01-25T09:00:00.000Z'));
        $this->assertSame('2026-01-25T09:00:00+01:00', Connector::withoutFractionalSeconds('2026-01-25T09:00:00.123456+01:00'));
        $this->assertSame('2026-01-25', Connector::withoutFractionalSeconds('2026-01-25'));
        $this->assertSame('1.5', Connector::withoutFractionalSeconds('1.5'));

        $calls = [];
        $connector = $this->connector($calls, [], [
            'getProject' => fn (int $id) => ['id' => 9, 'name' => 'Website'],
            'isUserAssignedToProject' => fn () => true,
        ]);
        $fields = [
            ['sourceField' => 'Card Name', 'leantimeField' => 'headline'],
            ['sourceField' => 'Due Date', 'leantimeField' => 'dateToFinish'],
        ];

        $this->assertSame([], $connector->parseValues($fields, [['Card Name' => 'A', 'Due Date' => '2026-01-25T17:00:00.000Z']], 'tickets', 9));
        $this->assertSame('2026-01-25T17:00:00Z', (new ReviewedRows)->load()['values'][0]['Due Date']);
    }

    public function test_review_messages_are_listed_by_row(): void
    {
        $calls = [];
        $connector = $this->connector($calls, [
            'getPriorityLabels' => fn () => ['1' => 'Critical', '2' => 'High', '3' => 'Medium', '4' => 'Low', '5' => 'Lowest'],
        ], [
            'getAllProjects' => fn () => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name) => $name === 'Website' ? 9 : false,
            'isUserAssignedToProject' => fn () => true,
        ]);

        $flags = $connector->parseValues([
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Priority', 'leantimeField' => 'priority'],
            ['sourceField' => 'Hours', 'leantimeField' => 'planHours'],
        ], [
            ['Title' => 'A', 'Project' => 'Website', 'Priority' => 'Urgent', 'Hours' => 'abc'],
            ['Title' => 'B', 'Project' => 'Nowhere', 'Priority' => '', 'Hours' => ''],
        ], 'tickets');

        // The project check runs first, but row 2's problems come before row 3's.
        $this->assertSame([2, 2, 3], array_map(fn (string $flag) => (int) explode('|', $flag)[1], $flags));
        $this->assertStringStartsWith('notification.import_row_unknown_project|3|', $flags[2]);
    }

    public function test_cell_problems_are_kept_per_row_and_column_and_file_problems_stay_general(): void
    {
        $calls = [];
        $connector = $this->connector($calls, [
            'getPriorityLabels' => fn () => ['1' => 'Critical', '2' => 'High', '3' => 'Medium', '4' => 'Low', '5' => 'Lowest'],
        ], [
            'getAllProjects' => fn () => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name) => $name === 'Website' ? 9 : false,
            'isUserAssignedToProject' => fn () => true,
        ]);

        $flags = $connector->parseValues([
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Priority', 'leantimeField' => 'priority'],
            ['sourceField' => 'Hours', 'leantimeField' => 'planHours'],
        ], [
            ['Project' => 'Website', 'Priority' => 'Urgent', 'Hours' => 'abc'],
            ['Project' => 'Nowhere', 'Priority' => 'high', 'Hours' => '1,5'],
        ], 'tickets');

        $problems = $connector->reviewProblems($flags);

        $this->assertSame(['Priority', 'Hours'], array_keys($problems['cells'][2]));
        $this->assertStringStartsWith('notification.import_cell_invalid_priority|2|Urgent|', $problems['cells'][2]['Priority'][0]);
        $this->assertSame(['Project'], array_keys($problems['cells'][3]));
        // The missing Title column is about the file, not a cell.
        $this->assertSame(['notification.import_column_required|Title'], $problems['general']);

        // The review keeps the rows as it read them: the priority name became its number.
        $this->assertSame('2', $connector->reviewedValues()[1]['Priority']);
        $this->assertSame('1.5', $connector->reviewedValues()[1]['Hours']);
    }

    public function test_an_update_without_an_assignee_column_keeps_its_assignee(): void
    {
        session(['userdata.id' => 7]);
        $calls = [];
        $storedType = 'task';
        $connector = $this->connector(
            $calls,
            [
                'getStatusLabels' => fn () => [],
                'getTicket' => function ($id) use (&$storedType) {
                    return $this->ticket((int) $id, $storedType);
                },
            ],
            [
                'getAllProjects' => fn () => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name) => $name === 'Website' ? 9 : false,
                'isUserAssignedToProject' => fn () => true,
            ],
        );

        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
        ];

        // Milestones also need their dates.
        $milestoneFields = array_merge($fields, [
            ['sourceField' => 'From', 'leantimeField' => 'editFrom'],
            ['sourceField' => 'To', 'leantimeField' => 'editTo'],
        ]);
        $dates = ['From' => '2026-12-01', 'To' => '2026-12-05'];

        foreach (['tickets' => $fields, 'milestones' => $milestoneFields] as $entity => $fields) {
            $calls = [];
            $storedType = $entity === 'milestones' ? 'milestone' : 'task';
            $flags = $connector->parseValues($fields, [
                // Columns named editorId and status that aren't mapped are not imported.
                ['ID' => '12', 'Title' => 'Renamed', 'Project' => 'Website', 'editorId' => '99', 'status' => 'Done'] + $dates,
                ['ID' => '', 'Title' => 'New', 'Project' => 'Website', 'editorId' => '99'] + $dates,
            ], $entity);
            $this->assertSame([], $flags, $entity);
            $connector->importValues($fields, (new \Leantime\Domain\Connector\Services\ReviewedRows)->load()['values'], $entity);

            $update = $calls[0][1];
            $this->assertSame('update', $calls[0][0]);
            $this->assertArrayNotHasKey('editorId', $update, $entity.': an update keeps its assignee, whatever an unmapped editorId column says');
            $this->assertArrayNotHasKey('status', $update, $entity.': an unmapped status column is not saved as the status');
            $this->assertSame(7, $calls[1][1]['editorId'] ?? null, $entity.': a new row is the importer\'s');
        }
    }

    public function test_columns_named_editor_id_or_project_id_can_be_mapped(): void
    {
        $calls = [];
        $connector = $this->connector(
            $calls,
            ['getStatusLabels' => fn () => []],
            [
                'getAllProjects' => fn () => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name) => $name === 'Website' ? 9 : false,
                'isUserAssignedToProject' => fn () => true,
            ],
            ['getUserByEmail' => fn ($email) => $email === 'ada@example.com' ? ['id' => 4] : false],
        );

        // A Leantime export names its columns editorId and projectId.
        $flags = $connector->parseValues([
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'projectId', 'leantimeField' => 'projectName'],
            ['sourceField' => 'editorId', 'leantimeField' => 'editorId'],
        ], [['Title' => 'One', 'projectId' => 'Website', 'editorId' => 'ada@example.com']], 'tickets');

        $this->assertSame([], $flags, 'the cells are read before the review fills in the ids');
        $row = (new \Leantime\Domain\Connector\Services\ReviewedRows)->load()['values'][0];
        $this->assertSame(4, $row['editorId']);
        $this->assertSame(9, $row['projectId']);
    }

    public function test_a_field_mapped_from_two_columns_is_flagged_and_nothing_is_stored(): void
    {
        $calls = [];
        $connector = $this->connector(
            $calls,
            ['getStatusLabels' => fn () => []],
            [
                'getAllProjects' => fn () => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name) => 9,
                'isUserAssignedToProject' => fn () => true,
            ],
        );

        // Only the first Type column was checked, and the second one was saved.
        $flags = $connector->parseValues([
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Kind', 'leantimeField' => 'type'],
            ['sourceField' => 'Type', 'leantimeField' => 'type'],
        ], [['Title' => 'One', 'Project' => 'Website', 'Kind' => 'Story', 'Type' => 'Anything']], 'tickets');

        $this->assertSame(['notification.import_mapped_twice|Type|Kind, Type'], $flags);
        $this->assertSame('', (new \Leantime\Domain\Connector\Services\ReviewedRows)->token(), 'nothing is stored for import');
    }

    public function test_a_column_named_like_a_resolved_key_can_only_feed_its_own_field(): void
    {
        $calls = [];
        $connector = $this->connector(
            $calls,
            [],
            [
                'getAllProjects' => fn () => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name) => 9,
                'isUserAssignedToProject' => fn () => true,
            ],
        );

        // An update with no Assigned To column would save 99 as the assignee.
        $flags = $connector->parseValues([
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'editorId', 'leantimeField' => 'description'],
        ], [['ID' => '12', 'Title' => 'One', 'Project' => 'Website', 'editorId' => '99']], 'tickets');

        $this->assertSame(['notification.import_reserved_column|editorId|Assigned To|Description'], $flags);
        $this->assertSame('', (new \Leantime\Domain\Connector\Services\ReviewedRows)->token(), 'nothing is stored for import');

        // The same column mapped to the field it is named for is fine.
        $flags = $connector->parseValues([
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'projectId', 'leantimeField' => 'projectName'],
        ], [['Title' => 'One', 'projectId' => 'Website']], 'milestones');

        $this->assertSame([], preg_grep('/import_reserved_column/', $flags));
        $this->assertNotSame([], $flags, 'the rest of the review still runs');
    }

    public function test_a_board_id_is_a_whole_number_compared_as_a_number(): void
    {
        $calls = [];
        $edited = [];
        $looked = [];
        $connector = $this->connector(
            $calls,
            [],
            [],
            [],
            [],
            [
                'getSingleCanvas' => function ($id) use (&$looked) {
                    $looked[] = $id;

                    return [['id' => 7]];
                },
                'getSingleCanvasItem' => fn (int $id) => $id === 30 ? ['canvasId' => 7] : false,
                'editCanvasItem' => function ($values) use (&$edited) {
                    $edited[] = $values['itemId'];
                },
            ],
        );

        $fields = [
            ['sourceField' => 'Board', 'leantimeField' => 'canvasId'],
            ['sourceField' => 'Text', 'leantimeField' => 'description'],
            ['sourceField' => 'More', 'leantimeField' => 'data'],
        ];
        $flags = $connector->parseValues($fields, [
            ['Board' => '007', 'Text' => 'a', 'More' => 'b'],
            ['Board' => '7abc', 'Text' => 'a', 'More' => 'b'],
        ], 'ideas');
        $this->assertSame(['notification.import_row_unknown_board|3|7abc'], $flags, 'the lookup would read 7abc as board 7');
        $this->assertSame([7], $looked, 'only whole numbers are looked up');

        // The review accepted 007 as board 7, so an update on board 7 goes through.
        $ideas = $connector->importValues(
            [['sourceField' => 'ID', 'leantimeField' => 'itemId'], ['sourceField' => 'Board', 'leantimeField' => 'canvasId']],
            [['ID' => '30', 'Board' => '007']],
            'ideas'
        );
        $this->assertSame(1, $ideas->imported);
        $this->assertSame(['30'], $edited);
    }

    public function test_an_update_without_a_type_keeps_its_type(): void
    {
        $calls = [];
        $connector = $this->connector($calls, ['getTicket' => fn ($id) => $this->ticket((int) $id, 'story')]);

        // No Type column.
        $connector->importValues(
            [['sourceField' => 'ID', 'leantimeField' => 'id'], ['sourceField' => 'Title', 'leantimeField' => 'headline']],
            [['ID' => '12', 'Title' => 'Renamed', 'projectId' => 9, 'editorId' => 1]],
            'tickets',
        );
        $this->assertSame('update', $calls[0][0]);
        $this->assertArrayNotHasKey('type', $calls[0][1], 'the story stays a story');

        // A blank Type cell: an update keeps its type, a new to-do is a task.
        $calls = [];
        $connector->importValues(
            [['sourceField' => 'ID', 'leantimeField' => 'id'], ['sourceField' => 'Title', 'leantimeField' => 'headline'], ['sourceField' => 'Type', 'leantimeField' => 'type']],
            [
                ['ID' => '12', 'Title' => 'Renamed', 'Type' => '', 'projectId' => 9, 'editorId' => 1],
                ['ID' => '', 'Title' => 'New', 'Type' => '', 'projectId' => 9, 'editorId' => 1],
            ],
            'tickets',
        );
        $this->assertArrayNotHasKey('type', $calls[0][1]);
        $this->assertSame('task', $calls[1][1]['type']);
    }

    public function test_an_update_without_a_project_reads_its_status_and_team_in_the_project_it_is_in(): void
    {
        session(['userdata.id' => 5]);
        $statusLookups = [];
        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Assignee', 'leantimeField' => 'editorId'],
            ['sourceField' => 'Status', 'leantimeField' => 'status'],
        ];
        $rows = [['ID' => '12', 'Title' => 'A', 'Assignee' => 'ben@example.com', 'Status' => 'Review']];
        $make = function (bool $canOpen) use (&$statusLookups) {
            $calls = [];

            return $this->connector($calls, ['getTicket' => fn ($id) => $this->ticket((int) $id, 'task')], [
                'isUserAssignedToProject' => fn (int $userId, int $projectId) => $userId === 5 ? $canOpen : false,
                'getProjectName' => fn ($id) => 'Website',
            ], ['getUserByEmail' => fn ($email) => ['id' => 2]], [], [], [
                'getStatusIdByName' => function ($name, $projectId) use (&$statusLookups) {
                    $statusLookups[] = $projectId;

                    return 7;
                },
                'getTicket' => fn ($id) => $this->ticket((int) $id, 'task'),
            ]);
        };

        $flags = $make(true)->parseValues($fields, $rows, 'tickets');
        $this->assertSame([9], $statusLookups, 'its status is read in the to-do\'s project, not the one open in the session');
        $this->assertStringContainsString('notification.import_row_assignee_not_on_team|2|ben@example.com|Website', implode("\n", $flags), 'and its assignee is checked against that project\'s team');

        // A to-do in a project the person can't open: no status set to read it in.
        $statusLookups = [];
        $connector = $make(false);
        $connector->parseValues($fields, $rows, 'tickets');
        $this->assertSame([], $statusLookups, 'never the session\'s project');
        $this->assertNull($connector->reviewedValues()[0]['status']);
    }
}
