<?php

namespace Unit\app\Domain\Connector\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Domain\Connector\Events\ItemsImported;
use Leantime\Domain\Connector\Models\ImportResult;
use Leantime\Domain\Connector\Repositories\ImportedItems;
use Leantime\Domain\Connector\Services\Connector;
use Leantime\Domain\Connector\Services\ImportReview;
use Leantime\Domain\Connector\Services\Integrations;
use Leantime\Domain\Connector\Services\ReviewedRows;
use Leantime\Domain\Connector\Services\ReviewFixes;
use Leantime\Domain\Connector\Services\ReviewTable;
use Leantime\Domain\CsvImport\Models\ImportTable;
use Leantime\Domain\CsvImport\Services\Presets;
use Leantime\Domain\Goalcanvas\Repositories\Goalcanvas;
use Leantime\Domain\Ideas\Repositories\Ideas;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Sprints\Models\Sprints as SprintModel;
use Leantime\Domain\Sprints\Services\Sprints;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Users\Services\Users;
use Unit\TestCase;

/**
 * To-do imports: what is sent to the ticket service per row, and how failed rows are reported.
 */
final class ConnectorTicketImportTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /**
     * A Language stub that returns "key|arg1|..." once sprintf'd, so messages can be asserted
     * by key and arguments. One-argument messages get one placeholder (sprintf throws on
     * missing arguments).
     */
    /** @var array<string, string> Translations the language stub returns as they are. */
    private array $texts = [];

    private function language(): Language
    {
        $noArgument = ['notification.import_choose_project'];
        // notification.import_reserved_column and the rest take three.

        $oneArgument = ['notification.import_row_save_uncertain', 'notification.import_row_id_not_found', 'notification.import_column_required', 'notification.import_row_project_empty', 'notification.import_row_title_empty'];

        $twoArguments = ['notification.import_mapped_twice', 'notification.import_row_not_an_email', 'notification.import_row_unknown_email', 'notification.import_row_unknown_person', 'notification.import_row_person_ambiguous', 'notification.import_row_unknown_project', 'notification.import_row_project_is_container', 'notification.import_row_unknown_board'];

        return $this->make(Language::class, [
            // A cell message takes the same arguments as its row message.
            '__' => fn (string $index, string $default = '') => match (true) {
                isset($this->texts[$index]) => $this->texts[$index],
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

    private function connector(array &$calls, array $ticketOverrides = [], array $projectOverrides = [], array $userOverrides = [], array $goalOverrides = [], array $ideaOverrides = [], array $ticketRepoOverrides = []): Connector
    {
        $tickets = $this->make(Tickets::class, array_merge([
            'updateTicket' => function ($values) use (&$calls): bool {
                $calls[] = ['update', $values];

                return true;
            },
            'addTicket' => function ($values) use (&$calls): int {
                $calls[] = ['add', $values];

                return 1;
            },
            'getTicketTypes' => fn (): array => ['task', 'subtask', 'story', 'bug'],
            // Every Id names a to-do the person can see, unless a test says otherwise.
            'getTicket' => fn ($id): TicketModel => $this->ticket((int) $id, 'task'),
        ], $ticketOverrides));

        return new Connector(
            $this->make(Users::class, $userOverrides),
            $this->make(Projects::class, array_merge(['isUserAssignedToProject' => fn (): bool => true], $projectOverrides)),
            $tickets,
            $this->make(TicketRepository::class, array_merge([
                // To-dos the rows update are in project 9, unless a test says otherwise.
                'getProjectIdsOfTickets' => fn (array $ids): array => array_fill_keys(array_map(intval(...), $ids), 9),
                // The items an earlier import made, as the stubbed getTicket() describes them.
                'getTicketsTypeAndProject' => function (array $ids) use ($tickets): array {
                    $stored = [];
                    foreach ($ids as $id) {
                        $ticket = $tickets->getTicket((int) $id);
                        if ($ticket) {
                            $stored[(int) $id] = ['type' => (string) $ticket->type, 'projectId' => (int) ($ticket->projectId ?? 9)];
                        }
                    }

                    return $stored;
                },
            ], $ticketRepoOverrides)),
            $this->make(Goalcanvas::class, $goalOverrides),
            $this->make(Ideas::class, $ideaOverrides),
            $this->language(),
            null,
            $this->importedItems,
            $this->sprints,
        );
    }

    /** The project's sprints as a test sets them up; addSprint() calls are recorded. */
    private ?Sprints $sprints = null;

    /** @var array<int, array<string, mixed>> */
    private array $addedSprints = [];

    /**
     * @param  array<int, string>  $existing  Sprint id => name in project 9.
     */
    private function sprints(array $existing): void
    {
        $this->addedSprints = [];
        $this->sprints = $this->make(Sprints::class, [
            'getAllSprints' => function ($projectId) use ($existing): array {
                $list = [];
                foreach ((int) $projectId === 9 ? $existing : [] as $id => $name) {
                    $sprint = new SprintModel;
                    $sprint->id = $id;
                    $sprint->name = $name;
                    $list[] = $sprint;
                }

                return $list;
            },
            'addSprint' => function ($params): int {
                $this->addedSprints[] = $params;

                return 70 + count($this->addedSprints);
            },
        ]);
    }

    /** Where imported to-dos came from, as a test sets it up; remember() calls are recorded. */
    private ?ImportedItems $importedItems = null;

    /** @var array<int, array<int, mixed>> */
    private array $remembered = [];

    /** @var array<int, array<int, string>> The keys of each lookup. */
    private array $lookedUp = [];

    /**
     * @param  array<string, int|array<int, array{id: int, ref: ?string}>>  $known  Key => to-do id (no ref) or every item imported with it.
     */
    private function importedItems(array $known = []): void
    {
        $this->remembered = [];
        $this->lookedUp = [];
        $this->importedItems = $this->make(ImportedItems::class, [
            'itemsByKeys' => function (string $source, string $entityType, array $keys) use ($known): array {
                $this->lookedUp[] = $keys;
                if ($source !== 'jira' || $entityType !== 'Ticket') {
                    return [];
                }
                $items = [];
                foreach ($keys as $key) {
                    if (isset($known[$key])) {
                        $items[$key] = is_int($known[$key]) ? [['id' => $known[$key], 'ref' => null]] : $known[$key];
                    }
                }

                return $items;
            },
            'remember' => function (...$args): void {
                $this->remembered[] = $args;
            },
        ]);
    }

    public function test_an_update_leaves_only_the_milestone_an_earlier_import_made_of_its_list(): void
    {
        $calls = [];
        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
        ];
        $reads = [];
        $stored = function ($id) use (&$reads): TicketModel {
            $reads[] = (int) $id;
            $ticket = $this->ticket((int) $id, 'task');
            // To-do 5 is still in list milestone 60; to-do 6 was moved into milestone 70 by hand.
            $ticket->milestoneid = (int) $id === 5 ? 60 : 70;

            return $ticket;
        };
        $rows = [
            ['ID' => '5', 'Title' => 'Order seeds', 'projectId' => 9, Connector::LEFT_MILESTONE => '60'],
            ['ID' => '6', 'Title' => 'Book the hall', 'projectId' => 9, Connector::LEFT_MILESTONE => '60'],
        ];

        $this->connector($calls, ['getTicket' => $stored])->importValues($fields, $rows, 'tickets');

        $this->assertSame(0, $calls[0][1]['milestoneid'] ?? null);
        $this->assertArrayNotHasKey('milestoneid', $calls[1][1], 'a milestone set by hand stays');
        $this->assertSame([5, 6], $reads, 'each to-do is read once for both checks');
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

    public function test_a_status_chosen_as_new_is_added_once_per_project_and_its_rows_get_it(): void
    {
        $calls = [];
        $added = [];
        $statuses = [9 => [3 => ['name' => 'New', 'statusType' => 'NEW'], 4 => ['name' => 'In Progress', 'statusType' => 'INPROGRESS']], 12 => [3 => ['name' => 'New', 'statusType' => 'NEW']]];
        $fields = [
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'List', 'leantimeField' => 'status'],
        ];
        $waiting = Connector::NEW_STATUS.'inprogress:Waiting on council';
        $values = [
            ['Title' => 'Permit', 'List' => $waiting, 'status' => null, 'projectId' => 9, 'editorId' => 1, Connector::NEW_STATUS_CHOSEN => $waiting],
            ['Title' => 'Tank', 'List' => $waiting, 'status' => null, 'projectId' => 9, 'editorId' => 1, Connector::NEW_STATUS_CHOSEN => $waiting],
            ['Title' => 'Other project', 'List' => $waiting, 'status' => null, 'projectId' => 12, 'editorId' => 1, Connector::NEW_STATUS_CHOSEN => $waiting],
            ['Title' => 'Plain', 'List' => 'kind:new', 'status' => 3, 'projectId' => 9, 'editorId' => 1],
        ];

        $result = $this->connector($calls, [
            'getStatusLabels' => function (int $projectId) use (&$statuses) {
                return $statuses[$projectId] ?? [];
            },
            'addStatusLabel' => function (int $projectId, string $name, string $type) use (&$added, &$statuses): int {
                $added[] = [$projectId, $name, $type];
                $id = 20 + count($added);
                $statuses[$projectId][$id] = ['name' => $name, 'statusType' => $type];

                return $id;
            },
        ])->importValues($fields, $values, 'tickets');

        $this->assertSame([[9, 'Waiting on council', 'INPROGRESS'], [12, 'Waiting on council', 'INPROGRESS']], $added, 'once per project, as the kind chosen');
        $this->assertSame([21, 21, 22, 3], array_map(fn ($call) => $call[1]['status'] ?? null, $calls));
        $this->assertSame(2, $result->statuses);
    }

    public function test_a_new_status_a_project_has_by_now_is_used_and_one_that_cant_be_added_falls_back_with_a_note(): void
    {
        $calls = [];
        $this->texts['notification.import_status_not_added'] = '%1$s not added: %2$s';
        $fields = [
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'List', 'leantimeField' => 'status'],
        ];
        $values = [
            // Added since the review (a second import): used, not added twice.
            ['Title' => 'A', 'List' => Connector::NEW_STATUS.'inprogress:Waiting', 'status' => null, 'projectId' => 9, 'editorId' => 1, Connector::NEW_STATUS_CHOSEN => Connector::NEW_STATUS.'inprogress:Waiting'],
            // Refused: the project's usual status of that kind instead.
            ['Title' => 'B', 'List' => Connector::NEW_STATUS.'done:Shipped', 'status' => null, 'projectId' => 9, 'editorId' => 1, Connector::NEW_STATUS_CHOSEN => Connector::NEW_STATUS.'done:Shipped'],
        ];

        $result = $this->connector($calls, [
            'getStatusLabels' => fn (): array => [3 => ['name' => 'New', 'statusType' => 'NEW'], 7 => ['name' => 'Waiting', 'statusType' => 'INPROGRESS'], 0 => ['name' => 'Done', 'statusType' => 'DONE']],
            'addStatusLabel' => function (): never {
                throw new \Leantime\Core\Exceptions\AuthorizationException('You may not edit this project.');
            },
        ])->importValues($fields, $values, 'tickets');

        $this->assertSame([7, 0], array_map(fn ($call) => $call[1]['status'] ?? null, $calls));
        $this->assertSame(0, $result->statuses);
        $this->assertSame(['Shipped not added: You may not edit this project.'], $result->notes);
    }

    public function test_an_updated_to_do_and_a_milestone_get_their_new_status(): void
    {
        $calls = [];
        $added = [];
        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'List', 'leantimeField' => 'status'],
        ];
        $row = ['ID' => '5', 'Title' => 'Existing', 'List' => Connector::NEW_STATUS.'done:Shipped', 'status' => null, 'projectId' => 9, 'editorId' => 1, Connector::NEW_STATUS_CHOSEN => Connector::NEW_STATUS.'done:Shipped'];
        $overrides = [
            'getStatusLabels' => fn (): array => [3 => ['name' => 'New', 'statusType' => 'NEW']],
            'addStatusLabel' => function (int $projectId, string $name) use (&$added): int {
                $added[] = $name;

                return 30;
            },
        ];

        $this->connector($calls, $overrides)->importValues($fields, [$row], 'tickets');
        $this->assertSame(['update', 30], [$calls[0][0], $calls[0][1]['status'] ?? null]);

        // The check step asks about a milestone file's statuses too, so a milestone can add one.
        $calls = [];
        $added = [];
        $this->connector($calls, $overrides)->importValues($fields, [['ID' => ''] + $row], 'milestones');
        $this->assertSame(['Shipped'], $added);
        $this->assertSame(30, $calls[0][1]['status']);
    }

    /** The statuses of project 9 in the milestone file tests. */
    private const STATUSES = [
        3 => ['name' => 'New', 'statusType' => 'NEW'],
        6 => ['name' => 'Needs Review', 'statusType' => 'INPROGRESS'],
        1 => ['name' => 'Blocked', 'statusType' => 'INPROGRESS'],
        4 => ['name' => 'In Progress', 'statusType' => 'INPROGRESS'],
        0 => ['name' => 'Done', 'statusType' => 'DONE'],
    ];

    /** The columns of a milestone file. */
    private const MILESTONE_FIELDS = [
        ['sourceField' => 'Title', 'leantimeField' => 'headline'],
        ['sourceField' => 'Start', 'leantimeField' => 'editFrom'],
        ['sourceField' => 'End', 'leantimeField' => 'editTo'],
        ['sourceField' => 'State', 'leantimeField' => 'status'],
    ];

    /**
     * A milestone file as the check step reviews it, with the real choices and check table.
     *
     * @param  array<int, string>  $states  The Status cell of each row.
     * @param  array<string, array{column: string, from: string, to: string, skipped?: bool}>  $fixes  Choices already made.
     * @return array{0: array<string, mixed>, 1: Connector} The review, and the connector to import with.
     */
    private function milestoneReview(array &$calls, array $states, array $fixes = [], array $ticketOverrides = []): array
    {
        // The ticket service reads a status with its own code, not a stub.
        $connector = $this->connector($calls, $ticketOverrides + [
            'getStatusLabels' => fn (): array => self::STATUSES,
            'ticketRepository' => $this->make(TicketRepository::class, ['getStateLabels' => fn (): array => self::STATUSES]),
            'language' => $this->make(Language::class, ['__' => fn (string $key): string => $key]),
        ], ['getProject' => fn ($id): array => ['id' => 9, 'name' => 'Website']]);
        $tickets = $this->make(Tickets::class, ['getStatusLabels' => fn (): array => self::STATUSES]);
        $projects = $this->make(Projects::class, ['getProject' => fn ($id): array => ['id' => 9, 'name' => 'Website']]);
        $users = $this->make(Users::class, ['getAll' => fn (): array => []]);
        $language = $this->make(Language::class, ['__' => fn (string $key): string => $key]);
        $review = new ImportReview(
            $connector,
            new Presets,
            new ReviewFixes($users, $projects, $tickets, $language, $this->make(PermissionService::class, ['currentUserCan' => fn (): true => true])),
            new ReviewTable($users, $tickets, $projects, $language),
            $this->make(Integrations::class, ['getEntityFields' => fn (): array => ['status' => ['name' => 'Status']]]),
            $language,
        );
        $rows = [];
        foreach ($states as $i => $state) {
            $rows[] = ['Title' => 'Milestone '.$i, 'Start' => '2027-01-04', 'End' => '2027-01-29', 'State' => $state];
        }

        return [$review->review($rows, self::MILESTONE_FIELDS, 'milestones', 9, $fixes, ''), $connector];
    }

    /** What the check table shows in the Status column, per row: value and note. */
    private function statusCells(array $review): array
    {
        $position = array_search('status', array_column($review['table']['columns'], 'field'), true);

        return array_map(fn (array $row): array => [$row['cells'][$position]['value'], $row['cells'][$position]['note']], $review['table']['rows']);
    }

    public function test_a_milestone_file_asks_about_a_status_the_project_does_not_have(): void
    {
        $calls = [];
        [$review] = $this->milestoneReview($calls, ['Calculating Progress...', 'Done', 'Calculating Progress...', '']);

        $open = array_values(array_filter($review['fixChoices']['open'], fn (array $choice): bool => $choice['kind'] === 'status'));
        $this->assertSame(['Calculating Progress...'], array_column($open, 'from'));
        $this->assertSame([2, 2], [$open[0]['rows'], $open[0]['milestones']], 'counted as milestones, not as to-dos');
        $this->assertTrue(ImportReview::needsAnswers($review), 'it isn\'t imported before the answer');
    }

    public function test_the_status_chosen_for_a_milestone_file_is_saved(): void
    {
        $statuses = self::STATUSES;
        $added = [];
        $overrides = [
            'getStatusLabels' => function () use (&$statuses) {
                return $statuses;
            },
            'addStatusLabel' => function (int $projectId, string $name, string $type) use (&$statuses, &$added): int {
                $added[] = [$projectId, $name, $type];
                $statuses[30] = ['name' => $name, 'statusType' => $type];

                return 30;
            },
        ];
        $fixes = [];
        foreach (['On hold' => 'kind:inprogress', 'Waiting on client' => Connector::NEW_STATUS.'inprogress:Waiting on client'] as $from => $to) {
            $fixes[ReviewFixes::fixKey('State', $from)] = ['column' => 'State', 'from' => $from, 'to' => $to];
        }
        $calls = [];
        [$review, $connector] = $this->milestoneReview($calls, ['On hold', 'Waiting on client', 'Waiting on client', 'done', ''], $fixes, $overrides);
        $this->assertFalse(ImportReview::needsAnswers($review));

        $result = $connector->importValues($review['parseFields'], $review['reviewedValues'], 'milestones');

        $this->assertSame([4, 30, 30, 0, null], array_map(fn (array $call) => $call[1]['status'] ?? null, $calls));
        $this->assertArrayNotHasKey('status', $calls[4][1], 'an empty cell gets the project\'s New status');
        $this->assertSame([[9, 'Waiting on client', 'INPROGRESS']], $added);
        $this->assertSame(1, $result->statuses);
    }

    public function test_ready_shows_a_milestones_status_by_its_name_also_when_the_file_has_its_id(): void
    {
        $calls = [];
        // A status id, a name, and spellings the ticket service has always read for milestones.
        [$review, $connector] = $this->milestoneReview($calls, ['1', 'In Progress', 'in_progress', 'needs_review', '99']);

        $this->assertSame([
            ['Blocked', 'text.import_note_in_file'],
            ['In Progress', null],
            ['In Progress', 'text.import_note_in_file'],
            ['Needs Review', 'text.import_note_in_file'],
            ['99', 'text.import_note_status_start'],
        ], $this->statusCells($review));
        $this->assertSame(['99'], array_column(array_filter($review['fixChoices']['open'], fn (array $choice): bool => $choice['kind'] === 'status'), 'from'), 'an id the project doesn\'t have is asked about');
        $connector->importValues($review['parseFields'], array_slice($review['reviewedValues'], 0, 4), 'milestones');
        $this->assertSame([1, 4, 4, 6], array_map(fn (array $call) => $call[1]['status'], $calls));
    }

    public function test_a_skipped_status_leaves_a_milestones_colour_alone(): void
    {
        $fixes = [ReviewFixes::fixKey('State', 'On hold') => ['column' => 'State', 'from' => 'On hold', 'to' => 'kind:new', 'skipped' => true]];
        $calls = [];
        [$review, $connector] = $this->milestoneReview($calls, ['On hold'], $fixes);

        $result = $connector->importValues($review['parseFields'], $review['reviewedValues'], 'milestones');

        $this->assertSame(3, $calls[0][1]['status']);
        $this->assertArrayNotHasKey('tags', $calls[0][1], 'a milestone\'s "tags" is its colour');
        $this->assertSame([['status']], array_column(array_values($result->skipped), 'fields'), 'still listed on the Done page');
    }

    public function test_a_status_type_in_a_milestone_file_means_the_projects_usual_status_of_that_type(): void
    {
        // No status is called "In Progress": the ticket service then takes id 4, not the first of the type.
        $statuses = [3 => ['name' => 'New', 'statusType' => 'NEW'], 1 => ['name' => 'Waiting', 'statusType' => 'INPROGRESS'], 4 => ['name' => 'Building', 'statusType' => 'INPROGRESS']];
        $calls = [];
        [$review] = $this->milestoneReview($calls, ['in_progress'], [], [
            'getStatusLabels' => fn (): array => $statuses,
            'ticketRepository' => $this->make(TicketRepository::class, ['getStateLabels' => fn (): array => $statuses]),
        ]);

        $this->assertSame(4, $review['reviewedValues'][0]['status']);
    }

    public function test_a_number_in_a_milestone_file_is_a_status_id_and_not_another_statuss_name(): void
    {
        $statuses = [3 => ['name' => 'New', 'statusType' => 'NEW'], 7 => ['name' => '1', 'statusType' => 'INPROGRESS'], 1 => ['name' => 'Blocked', 'statusType' => 'INPROGRESS'], 8 => ['name' => '99', 'statusType' => 'INPROGRESS']];
        $calls = [];
        [$review] = $this->milestoneReview($calls, ['1', '99'], [], [
            'getStatusLabels' => fn (): array => $statuses,
            'ticketRepository' => $this->make(TicketRepository::class, ['getStateLabels' => fn (): array => $statuses]),
        ]);

        $this->assertSame([1, null], array_column($review['reviewedValues'], 'status'));
        $this->assertSame(['99'], array_column(array_filter($review['fixChoices']['open'], fn (array $choice): bool => $choice['kind'] === 'status'), 'from'), 'an unknown id is asked about');
    }

    public function test_a_status_named_like_a_choice_does_not_take_its_place_in_a_milestone_file(): void
    {
        $shipped = Connector::NEW_STATUS.'done:Shipped';
        $statuses = [3 => ['name' => 'kind:done', 'statusType' => 'NEW'], 5 => ['name' => $shipped, 'statusType' => 'NEW'], 0 => ['name' => 'Finished', 'statusType' => 'DONE']];
        $calls = [];
        [$review] = $this->milestoneReview($calls, ['kind:done', $shipped], [], [
            'getStatusLabels' => fn (): array => $statuses,
            'ticketRepository' => $this->make(TicketRepository::class, ['getStateLabels' => fn (): array => $statuses]),
        ]);

        $this->assertSame([0, null], array_column($review['reviewedValues'], 'status'));
        $this->assertSame($shipped, $review['reviewedValues'][1][Connector::NEW_STATUS_CHOSEN], 'the import adds it');
    }

    public function test_milestones_are_not_read_from_a_project_the_person_cannot_open(): void
    {
        $asked = [];
        $calls = [];
        $connector = $this->connector(
            $calls,
            ['getStatusLabels' => fn (): array => self::STATUSES],
            ['isUserAssignedToProject' => fn (): false => false, 'getProject' => fn ($id): array => ['id' => 9, 'name' => 'Private']],
            ticketRepoOverrides: ['getMilestoneNames' => function (array $projectIds) use (&$asked): array {
                $asked[] = $projectIds;

                return [9 => [40 => 'Go live']];
            }],
        );

        $connector->parseValues([['sourceField' => 'Title', 'leantimeField' => 'headline'], ['sourceField' => 'Milestone', 'leantimeField' => 'milestoneid']], [['Title' => 'Sneaky', 'Milestone' => 'Go live']], 'tickets', 9);

        $this->assertSame([], $asked);
        $this->assertArrayNotHasKey(Connector::MILESTONE_ID, $connector->reviewedValues()[0]);
        $this->assertSame(['Go live'], array_column($connector->unlinkedMilestones(), 'name'), 'the same as for a name no milestone has');
    }

    public function test_a_milestone_name_links_the_to_do_to_that_milestone_of_its_own_project(): void
    {
        $asked = [];
        $calls = [];
        $connector = $this->connector(
            $calls,
            ['getStatusLabels' => fn (): array => self::STATUSES],
            [
                'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website'], ['id' => 12, 'name' => 'Shop']],
                'todoProjects' => fn (array $projects): array => $projects,
                'getProject' => fn ($id): array => ['id' => $id, 'name' => (int) $id === 9 ? 'Website' : 'Shop'],
            ],
            ticketRepoOverrides: [
                'getMilestoneNames' => function (array $projectIds) use (&$asked): array {
                    $asked[] = $projectIds;

                    return [9 => [40 => 'Go live', 41 => 'Twice', 42 => 'twice', 43 => 'R&amp;D'], 12 => [50 => 'Shop opens']];
                },
                'getProjectIdsOfTickets' => fn (array $ids): array => array_intersect_key([40 => 9, 41 => 9, 42 => 9, 43 => 9, 50 => 12, 7 => 9], array_flip($ids)),
            ],
        );
        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Milestone', 'leantimeField' => 'milestoneid'],
        ];
        $row = fn (string $title, string $milestone, string $project = 'Website', string $id = ''): array => ['ID' => $id, 'Title' => $title, 'Project' => $project, 'Milestone' => $milestone];

        $connector->parseValues($fields, [
            $row('By name', ' go LIVE '),
            $row('Escaped name', 'R&D'),
            $row('Other project', 'Go live', 'Shop'),
            $row('Two with the name', 'Twice'),
            $row('Unknown', 'Next year'),
            $row('Unknown too', 'next year'),
            $row('None', ''),
            $row('By id', '40'),
            // An update that names no project: its to-do's project counts.
            $row('Update', 'Go live', '', '7'),
        ], 'tickets', 9);

        $this->assertSame([
            ['name' => 'Go live', 'project' => 'Shop', 'rows' => 1],
            ['name' => 'Twice', 'project' => 'Website', 'rows' => 1],
            ['name' => 'Next year', 'project' => 'Website', 'rows' => 2],
        ], $connector->unlinkedMilestones());
        $this->assertCount(1, $asked, 'read once for all rows');

        $connector->importValues($fields, $connector->reviewedValues(), 'tickets');

        $this->assertSame([40, 43, null, null, null, null, null, 40, 40], array_map(fn (array $call) => $call[1]['milestoneid'] ?? null, $calls));
    }

    public function test_a_new_row_without_a_title_is_named_on_the_check_step(): void
    {
        $calls = [];
        $connector = $this->connector($calls, ['getStatusLabels' => fn (): array => []], ['getProject' => fn ($id): array => ['id' => 9, 'name' => 'Website']]);
        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Name', 'leantimeField' => 'headline'],
            ['sourceField' => 'Start', 'leantimeField' => 'editFrom'],
            ['sourceField' => 'End', 'leantimeField' => 'editTo'],
        ];
        $rows = [
            ['ID' => '', 'Name' => 'Order seeds', 'Start' => '', 'End' => ''],
            // A Notion row with only a date filled in.
            ['ID' => '', 'Name' => '  ', 'Start' => '', 'End' => ''],
            // An update: it keeps its own title.
            ['ID' => '12', 'Name' => '', 'Start' => '', 'End' => ''],
        ];

        $flags = implode("\n", $connector->parseValues($fields, $rows, 'tickets', 9));
        $this->assertStringContainsString('notification.import_row_title_empty|3', $flags);
        $this->assertStringNotContainsString('notification.import_row_title_empty|2', $flags);
        $this->assertStringNotContainsString('notification.import_row_title_empty|4', $flags);

        $milestoneRows = array_map(fn (array $row): array => ['Start' => '2026-12-01', 'End' => '2026-12-20'] + $row, $rows);
        $flags = implode("\n", $connector->parseValues($fields, $milestoneRows, 'milestones', 9));
        $this->assertStringContainsString('notification.import_row_title_empty|3', $flags, 'milestones too');
        $this->assertStringNotContainsString('notification.import_row_title_empty|4', $flags);
    }

    public function test_a_row_a_re_import_updates_is_not_flagged_for_an_empty_title(): void
    {
        $calls = [];
        $connector = $this->connector($calls, ['getStatusLabels' => fn (): array => []], ['getProject' => fn ($id): array => ['id' => 9, 'name' => 'Website']]);
        // The review matches the to-do an earlier import made first, as the Id (see ImportReview).
        $fields = [
            ['sourceField' => Connector::IMPORTED_ID, 'leantimeField' => 'id'],
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
        ];
        $rows = [
            [Connector::IMPORTED_ID => '12', 'Summary' => ''],
            [Connector::IMPORTED_ID => '', 'Summary' => ''],
        ];

        $flags = implode("\n", $connector->parseValues($fields, $rows, 'tickets', 9));

        $this->assertStringNotContainsString('notification.import_row_title_empty|2', $flags);
        $this->assertStringContainsString('notification.import_row_title_empty|3', $flags);
    }

    public function test_an_update_with_an_empty_title_keeps_the_title_it_has(): void
    {
        $calls = [];
        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
        ];
        $row = ['ID' => '12', 'Title' => ' ', 'projectId' => 9];

        $this->connector($calls)->importValues($fields, [$row], 'tickets');
        $this->assertSame('update', $calls[0][0]);
        $this->assertArrayNotHasKey('headline', $calls[0][1], 'updateTicket() keeps a title it isn\'t given');

        $calls = [];
        $this->connector($calls, ['getTicket' => fn ($id): TicketModel => $this->ticket((int) $id, 'milestone')])->importValues($fields, [$row], 'milestones');
        $this->assertSame('update', $calls[0][0]);
        $this->assertArrayNotHasKey('headline', $calls[0][1], 'a milestone too');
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

    public function test_epics_come_first_as_milestones_and_subtasks_last_under_their_to_do(): void
    {
        $this->importedItems();
        $calls = [];
        $connector = $this->connector($calls, [
            'addTicket' => function ($values) use (&$calls) {
                $calls[] = ['add', $values];

                return 100 + count($calls);
            },
        ]);
        $fields = [
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Due', 'leantimeField' => 'dateToFinish'],
            ['sourceField' => 'Issue key', 'leantimeField' => Connector::SOURCE_KEY.':jira'],
        ];
        $base = ['projectId' => 9, 'editorId' => 1, 'Due' => ''];

        // In file order: a sub-task, its story, the story's epic, and a sub-task of a to-do imported before.
        $result = $connector->importValues($fields, [
            $base + ['Summary' => 'Fix the button', 'Issue key' => 'WEB-3', Connector::ROW_KIND => 'subtask', Connector::PARENT_KEY => 'WEB-2'],
            ['Summary' => 'Checkout page', 'Issue key' => 'WEB-2', Connector::MILESTONE_KEY => 'WEB-1', 'Due' => '2026-12-10'] + $base,
            $base + ['Summary' => 'New checkout', 'Issue key' => 'WEB-1', Connector::ROW_KIND => 'milestone'],
            $base + ['Summary' => 'Old sub-task', 'Issue key' => 'WEB-4', Connector::ROW_KIND => 'subtask', Connector::PARENT_ID => '50'],
        ], 'tickets');

        $this->assertSame(['New checkout', 'Checkout page', 'Fix the button', 'Old sub-task'], array_map(fn (array $call) => $call[1]['headline'], $calls), 'milestones, then to-dos, then subtasks');
        $this->assertSame('milestone', $calls[0][1]['type']);
        $this->assertSame(dtHelper()->parseUserDateTime('2026-12-10')->formatDateForUser(), $calls[0][1]['editTo'], 'an epic without dates ends with the to-dos in it');
        $this->assertSame(101, $calls[1][1]['milestoneid'], 'the story goes into its epic\'s milestone');
        $this->assertSame(['subtask', 102], [$calls[2][1]['type'], $calls[2][1]['dependingTicketId']], 'the sub-task belongs to the story');
        $this->assertSame(['subtask', 50], [$calls[3][1]['type'], $calls[3][1]['dependingTicketId']], 'or to a to-do an earlier import made');
        $this->assertSame([1, 3], [$result->milestones, $result->imported], 'a milestone isn\'t counted as a to-do');
        $this->assertSame(['WEB-1', 'WEB-2', 'WEB-3', 'WEB-4'], array_column($this->remembered, 3), 'every key is remembered, the milestone\'s too');
    }

    public function test_importing_the_same_epics_again_updates_their_milestones(): void
    {
        $this->importedItems(['WEB-1' => 60, 'WEB-2' => 12]);
        $calls = [];
        $connector = $this->connector($calls, [
            'getTicket' => fn ($id): TicketModel|false => match ((int) $id) {
                60 => $this->ticket(60, 'milestone'),
                12 => $this->ticket(12, 'task'),
                default => false,
            },
        ]);

        // The epic came in as a milestone before: it updates that milestone when it is one again.
        $refs = ['WEB-1' => null, 'WEB-2' => null];
        $this->assertSame(['WEB-1' => 60, 'WEB-2' => 12], $connector->importedBefore('jira', $refs, ['WEB-1']));
        $this->assertSame(['WEB-2' => 12], $connector->importedBefore('jira', $refs), 'brought in as a to-do now, the epic is new');
        $this->assertSame([], $connector->importedBefore('jira', $refs, ['WEB-2']), 'a to-do is never updated as a milestone');

        $fields = [
            ['sourceField' => Connector::IMPORTED_ID, 'leantimeField' => 'id'],
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Due', 'leantimeField' => 'dateToFinish'],
            ['sourceField' => 'Issue key', 'leantimeField' => Connector::SOURCE_KEY.':jira'],
        ];
        $base = ['projectId' => 9, 'editorId' => 1, 'Due' => ''];
        $result = $connector->importValues($fields, [
            $base + ['Summary' => 'Checkout page', 'Issue key' => 'WEB-2', Connector::IMPORTED_ID => '12', Connector::MILESTONE_KEY => 'WEB-1'],
            $base + ['Summary' => 'New checkout', 'Issue key' => 'WEB-1', Connector::IMPORTED_ID => '60', Connector::ROW_KIND => 'milestone'],
        ], 'tickets');

        $this->assertSame([['update', 60, 'milestone'], ['update', 12, null]], array_map(fn ($call): array => [$call[0], (int) $call[1]['id'], $call[1]['type'] ?? null], $calls), 'nothing is added; the story keeps its own type');
        $this->assertSame(60, $calls[1][1]['milestoneid'], 'the story stays in its milestone');
        $this->assertSame([1, 0, 1], [$result->milestones, $result->imported - $result->updated, $result->updated]);
        $this->assertSame(1, $result->milestonesUpdated, 'the epic imported again is an updated milestone, not a new one');
    }

    public function test_importing_an_epic_again_keeps_its_dates_when_the_file_only_has_a_created_date(): void
    {
        $calls = [];
        $connector = $this->connector($calls, ['getTicket' => fn ($id): TicketModel => $this->ticket((int) $id, 'milestone')]);
        $connector->importValues([
            ['sourceField' => Connector::IMPORTED_ID, 'leantimeField' => 'id'],
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Created', 'leantimeField' => 'date'],
        ], [
            ['projectId' => 9, 'editorId' => 1, 'Summary' => 'New checkout', 'Created' => '2026-03-01', Connector::IMPORTED_ID => '60', Connector::ROW_KIND => 'milestone'],
        ], 'tickets');

        $this->assertSame('update', $calls[0][0]);
        $this->assertArrayNotHasKey('editFrom', $calls[0][1]);
        $this->assertArrayNotHasKey('editTo', $calls[0][1]);
    }

    public function test_a_partly_failed_import_counts_the_milestones_it_saved(): void
    {
        $this->importedItems();
        $calls = [];
        $connector = $this->connector($calls, [
            'addTicket' => function ($values) use (&$calls) {
                $calls[] = ['add', $values];

                return $values['headline'] === 'Broken' ? false : 100 + count($calls);
            },
        ]);
        $fields = [
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Issue key', 'leantimeField' => Connector::SOURCE_KEY.':jira'],
        ];
        $base = ['projectId' => 9, 'editorId' => 1];

        $result = $connector->importValues($fields, [
            $base + ['Summary' => 'New checkout', 'Issue key' => 'WEB-1', Connector::ROW_KIND => 'milestone'],
            $base + ['Summary' => 'Checkout page', 'Issue key' => 'WEB-2', Connector::MILESTONE_KEY => 'WEB-1'],
            $base + ['Summary' => 'Broken', 'Issue key' => 'WEB-3'],
        ], 'tickets');

        $this->assertSame([1, 1, 1], [$result->imported, $result->milestones, $result->failedCount()]);
        $this->assertSame(2, $result->savedCount(), 'the result page says 2 rows came in, not 1');
    }

    public function test_the_projects_of_items_are_read_at_once_and_only_where_the_person_can_open_them(): void
    {
        session(['userdata.id' => 5]);
        $reads = [];
        $calls = [];
        $connector = $this->connector($calls, [], [
            'isUserAssignedToProject' => fn (int $userId, int $projectId): bool => $projectId === 9,
        ], ticketRepoOverrides: [
            'getProjectIdsOfTickets' => function (array $ids) use (&$reads): array {
                $reads[] = $ids;

                return [60 => 9, 61 => 10];
            },
        ]);

        $this->assertSame([60 => 9], $connector->projectsOfItems([60, 61, 60, 0]), 'project 10 is one the person can\'t open');
        $this->assertSame([[60, 61]], $reads, 'one read for all of them');
        $this->assertSame([], $connector->projectsOfItems([]));
    }

    public function test_sprints_are_found_by_name_and_new_ones_created_when_the_person_chooses(): void
    {
        $this->texts = ['text.import_sprints_choose_one' => 'choose|%s'];
        $this->sprints([5 => 'Sprint 1']);
        $calls = [];
        $connector = $this->connector($calls, [], [
            'getProject' => fn (int $id): array => ['id' => 9, 'name' => 'Website'],
            'isUserAssignedToProject' => fn (): bool => true,
        ]);
        $fields = [
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Sprint', 'leantimeField' => 'sprint'],
            ['sourceField' => 'Sprint (2)', 'leantimeField' => 'sprint'],
            ['sourceField' => 'Due', 'leantimeField' => 'dateToFinish'],
        ];
        $rows = [
            ['Title' => 'A', 'Sprint' => 'sprint 1', 'Sprint (2)' => '', 'Due' => ''],
            ['Title' => 'B', 'Sprint' => 'Sprint 1', 'Sprint (2)' => 'Sprint 2', 'Due' => '2026-12-10'],
            ['Title' => 'C', 'Sprint' => 'Sprint 2', 'Sprint (2)' => '', 'Due' => '2026-12-03'],
        ];

        // Not chosen yet: the new sprint is listed, and nothing can be imported.
        $this->assertSame(['choose|1'], $connector->parseValues($fields, $rows, 'tickets', 9), 'Sprint twice is no "mapped twice"');
        $this->assertSame([['name' => 'Sprint 2', 'projectId' => 9, 'rows' => 2, 'start' => '2026-11-27', 'end' => '2026-12-10', 'project' => 'Website']], $connector->newSprints(), 'two weeks up to the latest due date');

        $connector->withChoices(['newSprints' => 'create']);
        $this->assertSame([], $connector->parseValues($fields, $rows, 'tickets', 9));
        $result = $connector->importValues($fields, $connector->reviewedValues(), 'tickets');

        $this->assertSame([['name' => 'Sprint 2', 'projectId' => 9, 'startDate' => '2026-11-27', 'endDate' => '2026-12-10']], $this->addedSprints);
        $this->assertSame([5, 71, 71], array_map(fn ($call) => $call[1]['sprint'] ?? null, $calls), 'by name, case aside; the last sprint listed counts');
        $this->assertSame(1, $result->sprints);
    }

    public function test_to_dos_of_new_sprints_can_come_in_without_one(): void
    {
        $this->sprints([]);
        $calls = [];
        $connector = $this->connector($calls, [], [
            'getProject' => fn (int $id): array => ['id' => 9, 'name' => 'Website'],
            'isUserAssignedToProject' => fn (): bool => true,
        ]);
        $fields = [['sourceField' => 'Title', 'leantimeField' => 'headline'], ['sourceField' => 'Sprint', 'leantimeField' => 'sprint']];

        $connector->withChoices(['newSprints' => 'leave']);
        $this->assertSame([], $connector->parseValues($fields, [['Title' => 'A', 'Sprint' => 'Sprint 9']], 'tickets', 9));
        $result = $connector->importValues($fields, $connector->reviewedValues(), 'tickets');

        $this->assertSame([], $this->addedSprints);
        $this->assertArrayNotHasKey('sprint', $calls[0][1], 'the name "Sprint 9" is never saved as a sprint id');
        $this->assertSame(0, $result->sprints);
    }

    /**
     * A connector for a file whose rows name a project Leantime doesn't have, "Website v2",
     * which the person chose to create; addProject() calls are recorded.
     *
     * @param  array<int, array<string, mixed>>  $addedProjects
     */
    private function newProjectConnector(array &$calls, array &$addedProjects, bool $canCreate = true, int|false $newId = 40, array $ticketOverrides = []): Connector
    {
        app()->instance(PermissionService::class, $this->make(PermissionService::class, ['currentUserCan' => fn (): bool => $canCreate]));
        $this->texts = ['notification.import_project_not_created' => 'not created|%s'];
        $this->sprints([]);

        return $this->connector(
            $calls,
            [
                'getStatusLabels' => fn (): array => [],
                'getDefaultStatusLabels' => fn (): array => [3 => ['name' => 'New', 'statusType' => 'NEW'], 0 => ['name' => 'Done', 'statusType' => 'DONE']],
                ...$ticketOverrides,
            ],
            [
                'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name): int|bool => $name === 'Website' ? 9 : false,
                // Nobody is on a team yet: a new project's team is made from its rows.
                'isUserAssignedToProject' => fn (): bool => false,
                'addProject' => function (array $values) use (&$addedProjects, $newId): int|false {
                    $addedProjects[] = $values;

                    return $newId;
                },
            ],
            ['getUserByEmail' => fn ($email): array|bool => $email === 'ben@example.com' ? ['id' => 2] : false],
        );
    }

    /** @return array<int, array{sourceField: string, leantimeField: string}> */
    private function newProjectFields(): array
    {
        return [
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Assignee', 'leantimeField' => 'editorId'],
            ['sourceField' => 'Status', 'leantimeField' => 'status'],
            ['sourceField' => 'Sprint', 'leantimeField' => 'sprint'],
            ['sourceField' => 'Due', 'leantimeField' => 'dateToFinish'],
        ];
    }

    /** @return array<int, array<string, string>> The rows after the person chose "Create “Website v2”". */
    private function newProjectRows(): array
    {
        return [
            ['Title' => 'A', 'Project' => Connector::NEW_PROJECT.'Website v2', 'Assignee' => 'ben@example.com', 'Status' => 'Done', 'Sprint' => 'Sprint 1', 'Due' => '2026-12-10'],
            ['Title' => 'B', 'Project' => Connector::NEW_PROJECT.'website v2', 'Assignee' => '', 'Status' => 'New', 'Sprint' => '', 'Due' => ''],
            ['Title' => 'C', 'Project' => 'Website', 'Assignee' => '', 'Status' => '', 'Sprint' => '', 'Due' => ''],
        ];
    }

    public function test_a_project_the_person_chose_to_create_is_created_once_with_its_team_and_its_rows_go_into_it(): void
    {
        $calls = [];
        $addedProjects = [];
        $connector = $this->newProjectConnector($calls, $addedProjects);
        $connector->withChoices(['newSprints' => 'create']);

        // The review reads the new project like one that exists: its team, statuses and sprints.
        $this->assertSame([], $connector->parseValues($this->newProjectFields(), $this->newProjectRows(), 'tickets'), 'Ben isn\'t flagged as off the team');
        $this->assertSame([['name' => 'Website v2', 'rows' => 2]], $connector->newProjects(), 'one project, whatever the case of its name');
        $reviewed = $connector->reviewedValues();
        $this->assertSame([-1, -1, 9], array_column($reviewed, 'projectId'));
        $this->assertSame(0, $reviewed[0]['status'], 'a new project has Leantime\'s default statuses');
        $this->assertSame('Website v2', $connector->newSprints()[0]['project']);

        $result = $connector->importValues($this->newProjectFields(), $reviewed, 'tickets');

        $this->assertSame([[
            'name' => 'Website v2',
            'clientId' => 0,
            'assignedUsers' => [['id' => 2, 'projectRole' => '']],
            'psettings' => 'restricted',
        ]], $addedProjects, 'created once, visible to its team: the importer (added by Leantime) and Ben');
        $this->assertSame([40, 40, 9], array_map(fn ($call) => $call[1]['projectId'] ?? null, $calls));
        $this->assertSame(40, $this->addedSprints[0]['projectId'], 'its sprint is created in it');
        $this->assertSame([40 => 'Website v2'], $result->projects);
        $this->assertSame([], $result->failures);

        // Ben imports the file himself: Leantime puts him on the team as its creator, once.
        session(['userdata.id' => 2]);
        $addedProjects = [];
        $connector = $this->newProjectConnector($calls, $addedProjects);
        $connector->withChoices(['newSprints' => 'leave']);
        $connector->parseValues($this->newProjectFields(), $this->newProjectRows(), 'tickets');
        $connector->importValues($this->newProjectFields(), $connector->reviewedValues(), 'tickets');
        $this->assertSame([], $addedProjects[0]['assignedUsers']);
    }

    public function test_an_update_row_moved_into_a_new_project_keeps_its_assignee_on_the_team(): void
    {
        $calls = [];
        $addedProjects = [];
        $connector = $this->newProjectConnector($calls, $addedProjects, true, 40, [
            'getTicket' => function ($id): TicketModel {
                $ticket = $this->ticket((int) $id, 'task');
                $ticket->editorId = 5;

                return $ticket;
            },
        ]);
        $connector->withChoices(['newSprints' => 'leave']);
        $fields = [...$this->newProjectFields(), ['sourceField' => 'ID', 'leantimeField' => 'id']];
        // To-do 77 has no person in the file, so it keeps Sam (5), who is assigned to it.
        $rows = [['ID' => '77', 'Title' => 'A', 'Project' => Connector::NEW_PROJECT.'Website v2', 'Assignee' => '', 'Status' => '', 'Sprint' => '', 'Due' => '']];

        $this->assertSame([], $connector->parseValues($fields, $rows, 'tickets'));
        $reviewed = $connector->reviewedValues();
        $this->assertSame(5, $reviewed[0]['editorId'], 'the preview shows Sam on the team');
        $connector->importValues($fields, $reviewed, 'tickets');

        $this->assertSame([['id' => 5, 'projectRole' => '']], $addedProjects[0]['assignedUsers'], 'Sam can still open the to-do');
    }

    public function test_an_update_moved_into_a_new_project_with_its_person_skipped_keeps_its_assignee_on_the_team(): void
    {
        $calls = [];
        $addedProjects = [];
        $connector = $this->newProjectConnector($calls, $addedProjects, true, 40, [
            'getTicket' => function ($id): TicketModel {
                $ticket = $this->ticket((int) $id, 'task');
                $ticket->editorId = 5;

                return $ticket;
            },
        ]);
        $connector->withChoices(['newSprints' => 'leave']);
        $fields = [...$this->newProjectFields(), ['sourceField' => 'ID', 'leantimeField' => 'id']];
        // "Zed Nobody" was skipped on the check step: to-do 77 keeps Sam (5).
        $rows = [['ID' => '77', 'Title' => 'A', 'Project' => Connector::NEW_PROJECT.'Website v2', 'Assignee' => ReviewFixes::EMPTY, 'Status' => '', 'Sprint' => '', 'Due' => '',
            Connector::SKIPPED => 'Assignee', Connector::SKIPPED_FROM => ['Assignee' => 'Zed Nobody']]];

        $this->assertSame([], $connector->parseValues($fields, $rows, 'tickets'));
        $connector->importValues($fields, $connector->reviewedValues(), 'tickets');

        $this->assertSame([['id' => 5, 'projectRole' => '']], $addedProjects[0]['assignedUsers'], 'Sam joins the new project and can still open the to-do');
        $this->assertArrayNotHasKey('editorId', $calls[0][1], 'and stays assigned');
    }

    public function test_a_project_that_cannot_be_created_is_flagged_or_its_rows_fail(): void
    {
        // Not allowed to create projects: the name is a project Leantime doesn't have.
        $calls = [];
        $addedProjects = [];
        $connector = $this->newProjectConnector($calls, $addedProjects, false);
        $flags = $connector->parseValues($this->newProjectFields(), $this->newProjectRows(), 'tickets');
        $this->assertStringContainsString('notification.import_row_unknown_project|2|Website v2', implode("\n", $flags));

        // Allowed, but the save fails: its rows aren't imported, the others are.
        $connector = $this->newProjectConnector($calls, $addedProjects, true, false);
        $connector->withChoices(['newSprints' => 'leave']);
        $this->assertSame([], $connector->parseValues($this->newProjectFields(), $this->newProjectRows(), 'tickets'));
        $result = $connector->importValues($this->newProjectFields(), $connector->reviewedValues(), 'tickets');

        $this->assertSame([9], array_map(fn ($call) => $call[1]['projectId'] ?? null, $calls));
        $this->assertSame([['row' => 2, 'message' => 'not created|Website v2'], ['row' => 3, 'message' => 'not created|Website v2']], $result->failures);
        $this->assertSame([], $result->projects);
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
            'addTicket' => fn ($values): array|int => $values['headline'] === '' ? ['msg' => 'notifications.ticket_save_error_no_headline', 'type' => 'error'] : 7,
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
            'addTicket' => function ($values) use (&$calls): array|false|int {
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
            'updateTicket' => fn (): array => ['msg' => 'notifications.ticket_save_error_no_access', 'type' => 'error'],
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
            ['getStatusLabels' => fn (): array => []],
            [
                'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name): int|bool => $name === 'Website' ? 9 : false,
                'isUserAssignedToProject' => fn (int $userId, int $projectId): bool => $userId !== 2,
            ],
            ['getUserByEmail' => fn ($email): array => ['id' => $email === 'ben@example.com' ? 2 : 1]],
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
            ['Title' => 'Two', 'Project' => 'Website', 'Assignee' => 'ben@example.com', 'Type' => 'Epic', 'Created' => '2026-11-01', 'Due' => 'end of next sprint'],
            ['Title' => 'Three', 'Project' => 'Website', 'Assignee' => 'ada@example.com', 'Type' => 'Subtask', 'Created' => '', 'Due' => ''],
        ];

        $flags = $connector->parseValues($fields, $values, 'tickets');
        $joined = implode("\n", $flags);

        $this->assertStringContainsString('notification.import_row_invalid_type|3|Epic|task, story, bug', $joined);
        $this->assertStringContainsString('notification.import_row_invalid_type|4|Subtask|', $joined, 'subtasks need a parent');
        $this->assertStringContainsString('notification.import_row_invalid_date|3|Due|end of next sprint', $joined, 'the second date column is checked too');
        $this->assertStringContainsString('notification.import_row_assignee_not_on_team|3|ben@example.com|Website', $joined);
        $this->assertStringNotContainsString('|2|', $joined, 'the valid first row is not flagged');
    }

    public function test_someone_chosen_to_join_the_team_is_added_to_it_before_the_row_is_saved_by_people_who_may(): void
    {
        $fields = [
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Assignee', 'leantimeField' => 'editorId'],
        ];
        $values = [
            ['Title' => 'One', 'Project' => 'Website', 'Assignee' => Connector::ADD_TO_TEAM.'ben@example.com'],
            ['Title' => 'Two', 'Project' => 'Website', 'Assignee' => Connector::ADD_TO_TEAM.'ben@example.com'],
            ['Title' => 'Three', 'Project' => 'Website', 'Assignee' => 'ben@example.com'],
        ];
        $run = function (bool $mayEditProjects) use ($fields, $values): array {
            app()->instance(PermissionService::class, $this->make(PermissionService::class, ['currentUserCan' => fn (): bool => $mayEditProjects]));
            $calls = [];
            $added = [];
            $connector = $this->connector(
                $calls,
                ['getStatusLabels' => fn (): array => []],
                [
                    'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
                    'getProjectIdByName' => fn ($all, $name): int|bool => $name === 'Website' ? 9 : false,
                    // Ben isn't on the Website team.
                    'isUserAssignedToProject' => fn (int $userId, int $projectId): bool => $userId !== 2,
                    'addUserToProject' => function (int $userId, int $projectId) use (&$added): true {
                        $added[] = [$userId, $projectId];

                        return true;
                    },
                ],
                ['getUserByEmail' => fn ($email): array => ['id' => $email === 'ben@example.com' ? 2 : 1]],
            );
            $flags = $connector->parseValues($fields, $values, 'tickets');
            $reviewed = $connector->reviewedValues();
            $connector->importValues($fields, $reviewed, 'tickets');

            return [implode("\n", $flags), $reviewed, $added];
        };

        [$flags, $reviewed, $added] = $run(true);
        $this->assertStringNotContainsString('import_row_assignee_not_on_team|2|', $flags, 'chosen to join the team: no problem');
        $this->assertStringNotContainsString('import_row_assignee_not_on_team|3|', $flags);
        $this->assertStringContainsString('notification.import_row_assignee_not_on_team|4|ben@example.com|Website', $flags, 'a row whose cell names Ben without the choice is still checked');
        $this->assertSame([2, 2, 2], array_column($reviewed, 'editorId'), 'Ben is the assignee');
        $this->assertSame([true, true], [$reviewed[0][Connector::JOINS_TEAM] ?? null, $reviewed[1][Connector::JOINS_TEAM] ?? null]);
        $this->assertArrayNotHasKey(Connector::JOINS_TEAM, $reviewed[2]);
        $this->assertSame([[2, 9]], $added, 'added once, through the projects service, before the rows are saved');

        [$flags, , $added] = $run(false);
        $this->assertStringContainsString('notification.import_row_assignee_not_on_team|2|', $flags, 'someone who may not edit projects can\'t add people to a team');
        $this->assertSame([], $added);
    }

    public function test_the_review_flags_an_impossible_date_instead_of_rolling_it_over(): void
    {
        $calls = [];
        $connector = $this->connector(
            $calls,
            ['getStatusLabels' => fn (): array => []],
            [
                'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name): int => 9,
                'isUserAssignedToProject' => fn (): bool => true,
            ],
            ['getUserByEmail' => fn ($email): array => ['id' => 1]],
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
            ['getStatusLabels' => fn (): array => []],
            [
                'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name): int => 9,
                'isUserAssignedToProject' => fn (): bool => true,
            ],
            ['getUserByEmail' => fn ($email): array => ['id' => 1]],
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
        $connector = $this->connector($calls, [], [], ['getUserByEmail' => fn (): bool => false]);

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
            'getUser' => fn ($id): array => ['id' => (int) $id, 'user' => 'old@example.com', 'firstname' => 'Old', 'role' => 20, 'status' => 'a'],
            'editUser' => function ($values, $id) use (&$saves): bool {
                $saves[] = ['edit', $values, $id];

                return true;
            },
            'createUserInvite' => function ($values) use (&$saves): string {
                $saves[] = ['invite', $values];

                return '41';
            },
            'addUser' => function ($values) use (&$saves): int {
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
            ['getStatusLabels' => function (int $projectId) use (&$lookups): array {
                $lookups[] = 'statuses '.$projectId;

                return [0 => ['name' => 'Done', 'statusType' => 'DONE']];
            }],
            [
                'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name): int => 9,
                'isUserAssignedToProject' => function (int $userId, int $projectId) use (&$lookups): bool {
                    $lookups[] = 'team '.$userId;

                    return true;
                },
            ],
            ['getUserByEmail' => function ($email) use (&$lookups): array|false {
                $lookups[] = 'user '.$email;

                return $email === 'ada@example.com' ? ['id' => 1] : false;
            }],
        );

        $fields = [
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Assignee', 'leantimeField' => 'editorId'],
            ['sourceField' => 'Status', 'leantimeField' => 'status'],
        ];
        $row = fn (string $title, string $email, string $status): array => ['Title' => $title, 'Project' => 'Website', 'Assignee' => $email, 'Status' => $status];
        $flags = $connector->parseValues($fields, [
            $row('One', 'ada@example.com', 'Done'),
            $row('Two', 'ada@example.com', 'Done'),
            $row('Three', 'nobody@example.com', 'Waiting'),
            $row('Four', 'nobody@example.com', 'Waiting'),
            $row('Five', 'ada@example.com', 'Done'),
        ], 'tickets');

        $this->assertSame(
            ['user ada@example.com', 'user nobody@example.com', 'statuses 9', 'team 1'],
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

    /** A spreadsheet's date cell can arrive with a time; it is the person's day all the same. */
    public function test_a_project_date_in_a_file_is_the_persons_day(): void
    {
        $calls = [];
        $edited = [];
        $connector = $this->connector($calls, [], [
            'getProject' => fn (int $id): array => ['id' => $id],
            'editProject' => function ($values, $id) use (&$edited): void {
                $edited[] = [$values['start'], $values['end']];
            },
        ]);
        session(['usersettings.timezone' => 'America/Los_Angeles']);
        app()->forgetInstance(DateTimeHelper::class);

        try {
            $connector->importValues(
                [['sourceField' => 'ID', 'leantimeField' => 'id'], ['sourceField' => 'Start', 'leantimeField' => 'start'], ['sourceField' => 'End', 'leantimeField' => 'end']],
                [['ID' => '3', 'Start' => '2026-12-01 00:00:00', 'End' => '2026-12-31']],
                'projects'
            );
        } finally {
            session()->forget('usersettings.timezone');
            app()->forgetInstance(DateTimeHelper::class);
        }

        $this->assertSame([['2026-12-01 08:00:00', '2027-01-01 07:59:59']], $edited);
    }

    public function test_an_id_that_matches_nothing_is_reported_instead_of_counted(): void
    {
        $calls = [];
        $edited = [];
        $connector = $this->connector(
            $calls,
            [],
            [
                'getProject' => fn (int $id): array|bool => $id === 3 ? ['id' => 3] : false,
                'editProject' => function ($values, $id) use (&$edited): void {
                    $edited[] = ['project', $id];
                },
            ],
            [],
            [
                'getSingleCanvasItem' => fn (int $id): array|false => match ($id) {
                    20 => ['canvasId' => 5, 'box' => 'goal'],
                    21 => ['canvasId' => 5, 'box' => 'idea'],
                    default => false,
                },
                'editCanvasItem' => function ($values) use (&$edited): void {
                    $edited[] = ['goal', $values['itemId']];
                },
            ],
            [
                'getSingleCanvasItem' => fn (int $id): array|bool => $id === 30 ? ['canvasId' => 7] : false,
                'editCanvasItem' => function ($values) use (&$edited): void {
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
            ['addTicket' => $record('ticket'), 'getTicket' => fn (): bool => false],
            ['addProject' => $record('project'), 'getProject' => fn (): bool => false],
            [],
            ['addCanvasItem' => $record('goal', '1'), 'getSingleCanvasItem' => fn (): bool => false],
            ['addCanvasItem' => $record('idea', '1'), 'getSingleCanvasItem' => fn (): bool => false],
        );
        // Not blank, so meant to name an item, but no Id: each row fails instead of adding a copy.
        $mistyped = ['#12', '12a', 'abc'];
        $rows = fn (string $idColumn, array $more): array => array_map(fn ($id): array => [$idColumn => $id] + $more, $mistyped);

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
            $this->assertSame(array_map(fn (string $id): string => 'notification.import_row_id_not_found|'.$id, $mistyped), array_column($result->failures, 'message'), $entity);
        }

        // A blank Id is a new item.
        $connector->importValues([['sourceField' => 'ID', 'leantimeField' => 'id'], ['sourceField' => 'Title', 'leantimeField' => 'headline']], [['ID' => ' ', 'Title' => 'New']], 'tickets');
        $this->assertSame(['ticket'], $added);
    }

    public function test_a_project_row_without_a_name_says_so_and_the_other_rows_are_imported(): void
    {
        $calls = [];
        $connector = $this->connector($calls, [], [
            'addProject' => fn (array $values) => $values['name'] !== '' ? 40 : throw new ValidationException([], 'no name'),
        ]);

        $result = $connector->importValues([['sourceField' => 'Name', 'leantimeField' => 'name']], [['Name' => ''], ['Name' => 'Garden']], 'projects');

        $this->assertSame(1, $result->imported);
        $this->assertSame([['row' => 2, 'message' => 'no name']], $result->failures, 'not that it may have been saved');
    }

    public function test_a_to_do_or_milestone_id_must_name_one_of_its_kind(): void
    {
        $calls = [];
        $connector = $this->connector($calls, [
            'getTicket' => fn ($id): TicketModel|false => match ((int) $id) {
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

        $this->assertSame(['12', '40'], array_map(fn (array $call): string => (string) $call[1]['id'], $calls), 'only Ids of the right kind are updated');
    }

    public function test_an_update_that_keeps_an_assignee_who_left_the_team_is_not_flagged(): void
    {
        $calls = [];
        $connector = $this->connector(
            $calls,
            ['getStatusLabels' => fn (): array => []],
            [
                'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name): int|bool => $name === 'Website' ? 9 : false,
                // Ben (2) has left the team.
                'isUserAssignedToProject' => fn (int $userId, int $projectId): bool => $userId !== 2,
            ],
            ['getUserByEmail' => fn ($email): array => ['id' => $email === 'ben@example.com' ? 2 : 1]],
            [],
            [],
            ['getTicket' => function ($id): TicketModel {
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
            ['getStatusLabels' => fn (): array => []],
            [
                'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name): int => 9,
                'isUserAssignedToProject' => fn (): bool => true,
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
            ['getStatusLabels' => fn (): array => []],
            [
                'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name): int => 9,
                'isUserAssignedToProject' => fn (): bool => true,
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

    public function test_a_review_for_an_assistant_stores_nothing(): void
    {
        $calls = [];
        $connector = $this->connector($calls, [], [
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name): int|bool => $name === 'Website' ? 9 : false,
            'isUserAssignedToProject' => fn (): bool => true,
        ]);
        $fields = [
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
        ];
        $reviewedRows = new ReviewedRows;
        $reviewedRows->forget();
        $before = glob(storage_path('app/imports/reviewed-*.json')) ?: [];

        $flags = $connector->parseValues($fields, [['Title' => 'One', 'Project' => 'Website']], 'tickets', keepForImport: false);

        $this->assertSame([], $flags);
        $this->assertSame('', $reviewedRows->token(), 'no token for an import step');
        $this->assertSame($before, glob(storage_path('app/imports/reviewed-*.json')) ?: [], 'no copy of the rows on disk');
        $this->assertSame('One', $connector->reviewedValues()[0]['Title'] ?? null, 'the rows are there to import in the same request');

        // The import page's review keeps them; the assistant's next review leaves that alone.
        $connector->parseValues($fields, [['Title' => 'Two', 'Project' => 'Website']], 'tickets');
        $token = $reviewedRows->token();
        $this->assertNotSame('', $token);
        $connector->parseValues($fields, [['Title' => 'Three', 'Project' => ''], ['Title' => '', 'Project' => 'Website']], 'tickets', keepForImport: false);
        $this->assertSame($token, $reviewedRows->token());
        $reviewedRows->forget();
    }

    public function test_messages_use_the_row_number_of_the_spreadsheet(): void
    {
        $calls = [];
        $connector = $this->connector($calls, [
            'addTicket' => fn ($values): array|int => $values['headline'] === '' ? ['msg' => 'notifications.ticket_save_error_no_headline', 'type' => 'error'] : 7,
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
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name): int|bool => $name === 'Website' ? 9 : false,
            'isUserAssignedToProject' => fn (): bool => true,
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
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name): int|bool => $name === 'Website' ? 9 : false,
            'isUserAssignedToProject' => fn (): bool => true,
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
            'getTicket' => fn ($id): TicketModel => $this->ticket((int) $id, 'milestone'),
        ], [
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name): int|bool => $name === 'Website' ? 9 : false,
            'isUserAssignedToProject' => fn (): bool => true,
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

    public function test_a_milestone_update_with_an_empty_due_date_keeps_its_date(): void
    {
        session(['userdata.id' => 5]);
        $calls = [];
        $connector = $this->connector($calls, [
            'getTicket' => fn ($id): TicketModel => $this->ticket((int) $id, 'milestone'),
        ], [
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name): int|bool => $name === 'Website' ? 9 : false,
            'isUserAssignedToProject' => fn (): bool => true,
        ]);
        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Start', 'leantimeField' => 'editFrom'],
            ['sourceField' => 'End', 'leantimeField' => 'editTo'],
            ['sourceField' => 'Due', 'leantimeField' => 'dateToFinish'],
        ];
        $flags = $connector->parseValues($fields, [
            ['ID' => '40', 'Title' => 'Launch', 'Project' => 'Website', 'Start' => '2026-12-01', 'End' => '2026-12-05', 'Due' => ''],
        ], 'milestones');
        $this->assertSame([], $flags);
        $connector->importValues($fields, (new ReviewedRows)->load()['values'], 'milestones');

        $this->assertSame('update', $calls[0][0]);
        $this->assertArrayNotHasKey('dateToFinish', $calls[0][1], 'the check step says "Stays as it is", so the date is not cleared');
    }

    public function test_people_are_found_by_email_or_full_name_and_an_empty_cell_leaves_a_new_row_unassigned(): void
    {
        $calls = [];
        $connector = $this->connector($calls, [], [
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name): int|bool => $name === 'Website' ? 9 : false,
            'isUserAssignedToProject' => fn (): bool => true,
        ], [
            'getUserByEmail' => fn ($email): array|bool => $email === 'ada@example.com' ? ['id' => 1] : false,
            'getAll' => fn (): array => [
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
            'getProject' => fn (int $id): array|bool => $id === 9 ? ['id' => 9, 'name' => 'Website'] : false,
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website'], ['id' => 11, 'name' => 'Launch']],
            'getProjectIdByName' => fn ($all, $name): int|bool => $name === 'Launch' ? 11 : false,
            'isUserAssignedToProject' => fn (): bool => true,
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
            'getPriorityLabels' => fn (): array => ['1' => 'Critical', '2' => 'High', '3' => 'Medium', '4' => 'Low', '5' => 'Lowest'],
        ], [
            'getProject' => fn (int $id): array => ['id' => 9, 'name' => 'Website'],
            'isUserAssignedToProject' => fn (): bool => true,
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
            'getProject' => fn (int $id): array => ['id' => 9, 'name' => 'Website'],
            'isUserAssignedToProject' => fn (): bool => true,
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
            'getProject' => fn (int $id): array => ['id' => 9, 'name' => 'Website'],
            'isUserAssignedToProject' => fn (): bool => true,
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
            'getPriorityLabels' => fn (): array => ['1' => 'Critical', '2' => 'High', '3' => 'Medium', '4' => 'Low', '5' => 'Lowest'],
        ], [
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name): int|bool => $name === 'Website' ? 9 : false,
            'isUserAssignedToProject' => fn (): bool => true,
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
        $this->assertSame([2, 2, 3], array_map(fn (string $flag): int => (int) explode('|', $flag)[1], $flags));
        $this->assertStringStartsWith('notification.import_row_unknown_project|3|', $flags[2]);
    }

    public function test_a_new_row_naming_a_strategy_is_flagged_and_an_update_row_keeps_it(): void
    {
        // Strategies and programs don't hold to-dos (#4015). Update rows keep their project: the
        // save refuses only a move into a strategy, so an old to-do there can still be updated.
        $calls = [];
        $connector = $this->connector($calls, [], [
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website', 'type' => 'project'], ['id' => 8, 'name' => 'Growth', 'type' => 'strategy']],
            'getProjectIdByName' => fn ($all, $name): int|false => ['Website' => 9, 'Growth' => 8][$name] ?? false,
            'isUserAssignedToProject' => fn (): bool => true,
        ]);

        $flags = $connector->parseValues([
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
        ], [
            ['ID' => '', 'Title' => 'A', 'Project' => 'Growth'],
            ['ID' => '', 'Title' => 'B', 'Project' => Connector::NEW_PROJECT.'Growth'],
            ['ID' => '', 'Title' => 'C', 'Project' => 'Website'],
        ], 'tickets');

        $this->assertSame(['notification.import_row_project_is_container|2|Growth', 'notification.import_row_project_is_container|3|Growth'], $flags);

        $this->assertSame([], $connector->parseValues([
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
        ], [['ID' => '6', 'Title' => 'A', 'Project' => 'Growth']], 'tickets'));
    }

    public function test_cell_problems_are_kept_per_row_and_column_and_file_problems_stay_general(): void
    {
        $calls = [];
        $connector = $this->connector($calls, [
            'getPriorityLabels' => fn (): array => ['1' => 'Critical', '2' => 'High', '3' => 'Medium', '4' => 'Low', '5' => 'Lowest'],
        ], [
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name): int|bool => $name === 'Website' ? 9 : false,
            'isUserAssignedToProject' => fn (): bool => true,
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

    public function test_a_new_status_survives_the_review_when_the_file_column_is_called_status(): void
    {
        $calls = [];
        $added = [];
        $connector = $this->connector($calls, [
            'getStatusLabels' => fn (): array => [3 => ['name' => 'New', 'statusType' => 'NEW']],
            'addStatusLabel' => function (int $projectId, string $name, string $type) use (&$added): int {
                $added[] = [$projectId, $name, $type];

                return 40;
            },
        ], [
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name): int => 9,
            'isUserAssignedToProject' => fn (): bool => true,
        ]);
        // The review writes the resolved status id into "status": a file column of that name too.
        $fields = [
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'status', 'leantimeField' => 'status'],
        ];

        $flags = $connector->parseValues($fields, [
            ['Summary' => 'Poster', 'Project' => 'Website', 'status' => Connector::NEW_STATUS.'inprogress:At the printer'],
        ], 'tickets');
        $this->assertSame([], $flags);
        $reviewed = $connector->reviewedValues();
        $this->assertSame(Connector::NEW_STATUS.'inprogress:At the printer', $reviewed[0][Connector::NEW_STATUS_CHOSEN]);

        $connector->importValues($fields, $reviewed, 'tickets');
        $this->assertSame([[9, 'At the printer', 'INPROGRESS']], $added);
        $this->assertSame(40, $calls[0][1]['status'] ?? null);
    }

    public function test_a_new_status_someone_added_since_the_review_is_used_without_a_note(): void
    {
        $calls = [];
        $reads = 0;
        $chosen = Connector::NEW_STATUS.'inprogress:Waiting';
        $result = $this->connector($calls, [
            // The second read (after the refusal) has the status another import just added.
            'getStatusLabels' => function () use (&$reads) {
                $reads++;

                return [3 => ['name' => 'New', 'statusType' => 'NEW']] + ($reads > 1 ? [9 => ['name' => 'Waiting', 'statusType' => 'INPROGRESS']] : []);
            },
            'addStatusLabel' => function (): never {
                throw new \Leantime\Core\Exceptions\ValidationException(['name' => ['taken']], 'This project already has a status called “Waiting”.');
            },
        ])->importValues(
            [['sourceField' => 'Title', 'leantimeField' => 'headline'], ['sourceField' => 'List', 'leantimeField' => 'status']],
            [['Title' => 'A', 'List' => $chosen, 'status' => null, 'projectId' => 9, 'editorId' => 1, Connector::NEW_STATUS_CHOSEN => $chosen]],
            'tickets'
        );

        $this->assertSame(9, $calls[0][1]['status'] ?? null);
        $this->assertSame([], $result->notes);
    }

    public function test_a_new_status_named_like_a_kind_is_added_by_its_name(): void
    {
        $calls = [];
        $added = [];
        $chosen = Connector::NEW_STATUS.'inprogress:kind:done';
        $this->connector($calls, [
            'getStatusLabels' => fn (): array => [3 => ['name' => 'New', 'statusType' => 'NEW'], 0 => ['name' => 'Done', 'statusType' => 'DONE']],
            'addStatusLabel' => function (int $projectId, string $name, string $type) use (&$added): int {
                $added[] = [$name, $type];

                return 41;
            },
        ])->importValues(
            [['sourceField' => 'Title', 'leantimeField' => 'headline'], ['sourceField' => 'List', 'leantimeField' => 'status']],
            [['Title' => 'Odd list', 'List' => $chosen, 'status' => null, 'projectId' => 9, 'editorId' => 1, Connector::NEW_STATUS_CHOSEN => $chosen]],
            'tickets'
        );

        $this->assertSame([['kind:done', 'INPROGRESS']], $added, 'a name, not the Done kind');
        $this->assertSame(41, $calls[0][1]['status'] ?? null);
    }

    public function test_jira_dates_are_read_and_statuses_resolve_by_kind_or_name(): void
    {
        $this->assertSame('2026-12-01 09:00:00', Connector::exportDate('01/Dec/26 9:00 AM'));
        $this->assertSame('2026-12-01', Connector::exportDate('01/Dec/26'), 'a date without a time stays a date, so a Work End is the whole day');
        $this->assertNull(Connector::exportDate('end of next sprint'));

        $calls = [];
        $connector = $this->connector($calls, [
            // Leantime's default order: Blocked is the first in-progress status, Archived a done one.
            'getStatusLabels' => fn (): array => [3 => ['name' => 'New', 'statusType' => 'NEW'], 1 => ['name' => 'Blocked', 'statusType' => 'INPROGRESS'], 4 => ['name' => 'In Progress', 'statusType' => 'INPROGRESS'], -1 => ['name' => 'Archived', 'statusType' => 'DONE'], 0 => ['name' => 'Done', 'statusType' => 'DONE']],
        ], [
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name): int => 9,
            'isUserAssignedToProject' => fn (): bool => true,
        ]);

        $fields = [
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Status', 'leantimeField' => 'status'],
            ['sourceField' => 'Due', 'leantimeField' => 'dateToFinish'],
        ];
        $flags = $connector->parseValues($fields, [
            ['Summary' => 'A', 'Project' => 'Website', 'Status' => 'in progress', 'Due' => '01/Dec/26 9:00 AM'],
            ['Summary' => 'B', 'Project' => 'Website', 'Status' => 'kind:done', 'Due' => ''],
            ['Summary' => 'C', 'Project' => 'Website', 'Status' => 'Waiting', 'Due' => ''],
            ['Summary' => 'D', 'Project' => 'Website', 'Status' => 'kind:inprogress', 'Due' => ''],
        ], 'tickets');

        $this->assertSame([], $flags, 'a Jira date and an unknown status are not problems');
        $reviewed = $connector->reviewedValues();
        $this->assertSame([4, 0, null, 4], array_column($reviewed, 'status'), 'a kind takes the status with the usual name, not Blocked or Archived');
        $this->assertSame('2026-12-01 09:00:00', $reviewed[0]['Due']);
        // The unknown status is offered as a choice on the check step.
        $this->assertSame(['Waiting' => [4]], $connector->reviewProblems($flags)['fixable']['Status'][Connector::UNKNOWN_STATUS]);
    }

    public function test_an_archived_row_gets_leantimes_archived_status(): void
    {
        $fields = [
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Status', 'leantimeField' => 'status'],
        ];
        $projects = [
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name): int => 9,
            'isUserAssignedToProject' => fn (): true => true,
        ];
        $status = function (array $labels, array $row = [Connector::ARCHIVED => '1', 'Status' => '']) use ($fields, $projects): ?int {
            $calls = [];
            $connector = $this->connector($calls, ['getStatusLabels' => fn (): array => $labels], $projects);
            $flags = $connector->parseValues($fields, [['Summary' => 'A', 'Project' => 'Website'] + $row], 'tickets');
            $this->assertSame([], $flags, 'an archived row is no question');

            return $connector->reviewedValues()[0]['status'];
        };

        // Leantime's protected Archived status (-1), also in a project with its own statuses.
        $this->assertSame(-1, $status([3 => ['name' => 'status.new', 'statusType' => 'NEW'], -1 => ['name' => 'status.archived', 'statusType' => 'DONE'], 0 => ['name' => 'status.done', 'statusType' => 'DONE']]));
        $this->assertSame(-1, $status([0 => ['name' => 'Finished', 'statusType' => 'DONE'], 8 => ['name' => 'Archived', 'statusType' => 'NEW'], -1 => ['name' => 'status.archived', 'statusType' => 'DONE']]), 'by its id, not a status someone named Archived');
        // Without it (a status set the repository didn't complete): the usual done status.
        $this->assertSame(0, $status([3 => ['name' => 'New', 'statusType' => 'NEW'], 0 => ['name' => 'Done', 'statusType' => 'DONE']]));
        // Only the check step archives a row: a status cell can't ask for it.
        $this->assertNull($status([3 => ['name' => 'status.new', 'statusType' => 'NEW'], -1 => ['name' => 'status.archived', 'statusType' => 'DONE']], ['Status' => 'kind:archived']));
    }

    public function test_a_kind_of_status_finds_the_usual_status_on_a_translated_install(): void
    {
        // A German install: the default statuses are stored as language keys and read in German.
        $this->texts = [
            'status.new' => 'Neu', 'status.blocked' => 'Blockiert', 'status.in_progress' => 'In Arbeit',
            'status.archived' => 'Archiviert', 'status.done' => 'Erledigt',
        ];
        $calls = [];
        $connector = $this->connector($calls, [
            'getStatusLabels' => fn (): array => [
                3 => ['name' => 'status.new', 'statusType' => 'NEW'],
                1 => ['name' => 'status.blocked', 'statusType' => 'INPROGRESS'],
                4 => ['name' => 'status.in_progress', 'statusType' => 'INPROGRESS'],
                -1 => ['name' => 'status.archived', 'statusType' => 'DONE'],
                0 => ['name' => 'status.done', 'statusType' => 'DONE'],
            ],
        ], [
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name): int => 9,
            'isUserAssignedToProject' => fn (): bool => true,
        ]);

        $fields = [
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Status', 'leantimeField' => 'status'],
        ];
        $connector->parseValues($fields, [
            ['Summary' => 'A', 'Project' => 'Website', 'Status' => 'kind:new'],
            ['Summary' => 'B', 'Project' => 'Website', 'Status' => 'kind:inprogress'],
            ['Summary' => 'C', 'Project' => 'Website', 'Status' => 'kind:done'],
            ['Summary' => 'D', 'Project' => 'Website', 'Status' => 'In Arbeit'],
        ], 'tickets');

        $this->assertSame([3, 4, 0, 4], array_column($connector->reviewedValues(), 'status'), 'In Arbeit and Erledigt, not Blockiert or Archiviert');

        // A project whose statuses were renamed by hand in German.
        $this->texts = ['status.in_progress' => 'In Arbeit'];
        $connector = $this->connector($calls, [
            'getStatusLabels' => fn (): array => [1 => ['name' => 'Blockiert', 'statusType' => 'INPROGRESS'], 7 => ['name' => 'In Arbeit', 'statusType' => 'INPROGRESS']],
        ], [
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name): int => 9,
            'isUserAssignedToProject' => fn (): bool => true,
        ]);
        $connector->parseValues($fields, [['Summary' => 'B', 'Project' => 'Website', 'Status' => 'kind:inprogress']], 'tickets');
        $this->assertSame([7], array_column($connector->reviewedValues(), 'status'));
    }

    public function test_story_points_written_as_decimals_are_read_and_others_are_a_choice(): void
    {
        $calls = [];
        $connector = $this->connector($calls, [
            'getEffortLabels' => fn (): array => ['0.5' => '< 2min', '1' => 'XS', '2' => 'S', '3' => 'M', '5' => 'L', '8' => 'XL', '13' => 'XXL'],
        ], [
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name): int => 9,
            'isUserAssignedToProject' => fn (): bool => true,
        ]);

        $fields = [
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Custom field (Story Points)', 'leantimeField' => 'storypoints'],
        ];
        $flags = $connector->parseValues($fields, [
            ['Summary' => 'A', 'Project' => 'Website', 'Custom field (Story Points)' => '3.0'],
            ['Summary' => 'B', 'Project' => 'Website', 'Custom field (Story Points)' => '0.5'],
            ['Summary' => 'C', 'Project' => 'Website', 'Custom field (Story Points)' => '4'],
        ], 'tickets');

        $this->assertSame(['3', '0.5', '4'], array_column($connector->reviewedValues(), 'Custom field (Story Points)'), 'Jira writes number fields as 3.0');
        $this->assertCount(1, $flags);
        $this->assertSame(['4' => [4]], $connector->reviewProblems($flags)['fixable']['Custom field (Story Points)']['notification.import_row_invalid_effort'], 'an effort Leantime has no size for is a choice');
    }

    public function test_columns_kept_in_the_description_are_added_once_and_escaped(): void
    {
        $this->texts = ['text.import_kept_heading' => 'From the import file'];
        $stored = $this->ticket(12, 'task');
        $stored->description = '<p>Written in Leantime</p><p><strong>From the import file</strong></p><p><strong>Team:</strong> Old</p><p>Added after the import</p><p><strong>Decision:</strong> keep</p>';
        $calls = [];
        $connector = $this->connector($calls, ['getTicket' => fn ($id): TicketModel|false => (int) $id === 12 ? $stored : false], [
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name): int => 9,
            'isUserAssignedToProject' => fn (): bool => true,
        ]);

        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Custom field (Team)', 'leantimeField' => Connector::KEEP_IN_DESCRIPTION],
            ['sourceField' => 'Sprint', 'leantimeField' => Connector::KEEP_IN_DESCRIPTION],
        ];
        $this->assertSame([], $connector->parseValues($fields, [
            ['ID' => '', 'Summary' => 'New', 'Project' => 'Website', 'Custom field (Team)' => 'R&D <b>core</b>', 'Sprint' => 'Sprint 4'],
            ['ID' => '12', 'Summary' => 'Again', 'Project' => 'Website', 'Custom field (Team)' => 'Platform', 'Sprint' => ''],
        ], 'tickets'));
        $connector->importValues($fields, (new ReviewedRows)->load()['values'], 'tickets');

        $this->assertSame('add', $calls[0][0]);
        $this->assertSame('<p><strong>From the import file</strong></p><p><strong>Team:</strong> R&amp;D &lt;b&gt;core&lt;/b&gt;</p><p><strong>Sprint:</strong> Sprint 4</p>', $calls[0][1]['description']);
        $this->assertArrayNotHasKey(Connector::KEEP_IN_DESCRIPTION, $calls[0][1]);

        // An update replaces only the lines a former import added: what was written in Leantime
        // before and after them stays, a bold line of the person's own included.
        $this->assertSame('update', $calls[1][0]);
        $this->assertSame('<p>Written in Leantime</p><p><strong>From the import file</strong></p><p><strong>Team:</strong> Platform</p><p>Added after the import</p><p><strong>Decision:</strong> keep</p>', $calls[1][1]['description']);
    }

    /**
     * Tickets::addTicket() refuses a milestone that isn't an Id, so a named one must not reach it.
     */
    public function test_a_row_that_names_its_milestone_is_imported_without_one(): void
    {
        $calls = [];
        $connector = $this->connector($calls);

        $fields = [
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Milestone', 'leantimeField' => 'milestoneid'],
        ];
        $connector->importValues($fields, [
            ['Title' => 'By name', 'Milestone' => 'Release 1', 'projectId' => 9],
            ['Title' => 'By Id', 'Milestone' => '012', 'projectId' => 9],
        ], 'tickets');

        $this->assertSame(['By name', 'By Id'], array_column(array_column($calls, 1), 'headline'));
        $this->assertArrayNotHasKey('milestoneid', $calls[0][1]);
        $this->assertSame(12, $calls[1][1]['milestoneid'], 'the Id as a number, also with zeros in front');
    }

    public function test_an_import_remembers_where_each_to_do_came_from_and_finds_them_again(): void
    {
        session(['userdata.id' => 5]);
        $this->importedItems(['WEB-1' => 12, 'WEB-9' => 99]);
        $calls = [];
        $connector = $this->connector($calls, [
            'addTicket' => function ($values) use (&$calls): int {
                $calls[] = ['add', $values];

                return 31;
            },
            // 12 still exists; 99 was deleted since.
            'getTicket' => fn ($id): TicketModel|bool => (int) $id === 12 ? $this->ticket(12, 'task') : false,
        ], [
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name): int => 9,
            'isUserAssignedToProject' => fn (): bool => true,
        ]);

        $this->assertSame(['WEB-1' => 12], $connector->importedBefore('jira', ['WEB-1' => null, 'WEB-2' => null, 'WEB-9' => null, '' => null]), 'a deleted to-do is imported as new again');
        $this->assertSame([['WEB-1', 'WEB-2', 'WEB-9']], $this->lookedUp, 'only the file\'s keys are looked up');

        $fields = [
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Issue key', 'leantimeField' => Connector::SOURCE_KEY.':jira'],
            ['sourceField' => 'Issue id', 'leantimeField' => Connector::SOURCE_REF.':jira'],
        ];
        $this->assertSame([], $connector->parseValues($fields, [
            ['Summary' => 'New one', 'Project' => 'Website', 'Issue key' => 'WEB-2', 'Issue id' => '10002', 'Custom field (Team)' => 'Platform', 'Sprint' => ''],
        ], 'tickets'));
        $connector->importValues($fields, (new ReviewedRows)->load()['values'], 'tickets');

        $this->assertArrayNotHasKey(Connector::SOURCE_KEY, $calls[0][1], 'the key is not a to-do field');
        $this->assertArrayNotHasKey(Connector::SOURCE_REF, $calls[0][1]);
        $this->assertSame([[31, 'Ticket', 'jira', 'WEB-2', '10002', ['Custom field (Team)' => 'Platform'], 5]], $this->remembered, 'the key, the Issue id and the columns that weren\'t imported are kept');
    }

    public function test_plugin_fields_reach_the_plugin_after_the_import_and_never_the_to_do(): void
    {
        session(['userdata.id' => 5]);
        $this->importedItems();
        $announced = [];
        \Leantime\Core\Events\EventDispatcher::add_event_listener(ItemsImported::class, function (ItemsImported $event) use (&$announced): void {
            $announced[] = $event;
        });
        $calls = [];
        $connector = $this->connector($calls, [
            'addTicket' => function ($values) use (&$calls) {
                $calls[] = ['add', $values];

                return 40 + count($calls);
            },
        ], [
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name): int => 9,
            'isUserAssignedToProject' => fn (): bool => true,
        ]);

        // Two columns into one plugin field ("New custom field from this column"), one unmatched.
        $fields = [
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Team', 'leantimeField' => 'plugin:CustomFields:new'],
            ['sourceField' => 'Budget code', 'leantimeField' => 'plugin:CustomFields:new'],
        ];
        $this->assertSame([], $connector->parseValues($fields, [
            ['Summary' => 'A', 'Project' => 'Website', 'Team' => 'Platform', 'Budget code' => 'BC-7', 'Rank' => '0|i01'],
        ], 'tickets'), 'several columns may go to one plugin field');
        $connector->importValues($fields, (new ReviewedRows)->load()['values'], 'tickets');

        $this->assertArrayNotHasKey('plugin:CustomFields:new', $calls[0][1]);
        $this->assertCount(1, $announced);
        $this->assertSame('tickets', $announced[0]->entity);
        $this->assertSame([[
            'id' => 41,
            'isNew' => true,
            'source' => null,
            'key' => null,
            'pluginValues' => ['plugin:CustomFields:new' => ['Team' => 'Platform', 'Budget code' => 'BC-7']],
            'unmatched' => ['Rank' => '0|i01'],
        ]], $announced[0]->items);
    }

    public function test_a_plugin_can_tell_the_person_where_its_values_went(): void
    {
        session(['userdata.id' => 5]);
        $this->importedItems();
        // Listeners stay registered for the rest of the run: only this test's import gets notes.
        $active = true;
        \Leantime\Core\Events\EventDispatcher::add_event_listener(ItemsImported::class, function (ItemsImported $event) use (&$active): void {
            if ($active) {
                $event->addNote(' 2 custom field values saved. ');
                $event->addNote('2 custom field values saved.');
            }
        });
        \Leantime\Core\Events\EventDispatcher::add_event_listener(ItemsImported::class, function () use (&$active): void {
            if ($active) {
                throw new \RuntimeException('a broken plugin');
            }
        });
        $calls = [];
        $connector = $this->connector($calls, [], [
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name): int => 9,
            'isUserAssignedToProject' => fn (): bool => true,
        ]);
        $fields = [
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Team', 'leantimeField' => 'plugin:CustomFields:new'],
        ];
        $connector->parseValues($fields, [['Summary' => 'A', 'Project' => 'Website', 'Team' => 'Platform']], 'tickets');

        $result = $connector->importValues($fields, (new ReviewedRows)->load()['values'], 'tickets');
        $active = false;

        $this->assertSame(['2 custom field values saved.'], $result->notes, 'trimmed, once, and kept when a later listener fails');
        $this->assertTrue($result->isSuccessful(), 'a failing listener doesn\'t fail the saved rows');
    }

    public function test_another_jira_sites_issue_or_an_ambiguous_key_is_not_updated(): void
    {
        $this->importedItems([
            'WEB-1' => [['id' => 12, 'ref' => '10001']],
            // Imported as new twice: which one to update isn't clear.
            'WEB-3' => [['id' => 13, 'ref' => '10003'], ['id' => 14, 'ref' => '10003']],
        ]);
        $calls = [];
        $connector = $this->connector($calls, ['getTicket' => fn ($id): TicketModel => $this->ticket((int) $id, 'task')]);

        $this->assertSame(['WEB-1' => 12], $connector->importedBefore('jira', ['WEB-1' => '10001', 'WEB-3' => '10003']));
        $this->assertSame([], $connector->importedBefore('jira', ['WEB-1' => '20001']), 'the same key from another Jira site');
    }

    public function test_an_update_without_an_assignee_column_keeps_its_assignee(): void
    {
        session(['userdata.id' => 7]);
        $calls = [];
        $storedType = 'task';
        $connector = $this->connector(
            $calls,
            [
                'getStatusLabels' => fn (): array => [],
                'getTicket' => function ($id) use (&$storedType) {
                    return $this->ticket((int) $id, $storedType);
                },
            ],
            [
                'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name): int|bool => $name === 'Website' ? 9 : false,
                'isUserAssignedToProject' => fn (): bool => true,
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
            ['getStatusLabels' => fn (): array => []],
            [
                'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name): int|bool => $name === 'Website' ? 9 : false,
                'isUserAssignedToProject' => fn (): bool => true,
            ],
            ['getUserByEmail' => fn ($email): array|bool => $email === 'ada@example.com' ? ['id' => 4] : false],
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
            ['getStatusLabels' => fn (): array => []],
            [
                'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name): int => 9,
                'isUserAssignedToProject' => fn (): bool => true,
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
                'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
                'getProjectIdByName' => fn ($all, $name): int => 9,
                'isUserAssignedToProject' => fn (): bool => true,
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
                'getSingleCanvas' => function ($id) use (&$looked): array {
                    $looked[] = $id;

                    return [['id' => 7]];
                },
                'getSingleCanvasItem' => fn (int $id): array|bool => $id === 30 ? ['canvasId' => 7] : false,
                'editCanvasItem' => function ($values) use (&$edited): void {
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
        $connector = $this->connector($calls, ['getTicket' => fn ($id): TicketModel => $this->ticket((int) $id, 'story')]);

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

    public function test_a_to_do_the_file_gives_no_parent_leaves_its_old_parent_on_an_update(): void
    {
        $calls = [];
        $connector = $this->connector($calls, ['getTicket' => fn ($id): TicketModel => $this->ticket((int) $id, (int) $id === 12 ? 'subtask' : 'story')]);

        // Asana: no Type column; the review marks each row without a parent as a to-do.
        $connector->importValues(
            [['sourceField' => Connector::IMPORTED_ID, 'leantimeField' => 'id'], ['sourceField' => 'Name', 'leantimeField' => 'headline']],
            [
                [Connector::IMPORTED_ID => '12', 'Name' => 'Was a subtask', Connector::ROW_KIND => 'todo', 'projectId' => 9, 'editorId' => 1],
                [Connector::IMPORTED_ID => '13', 'Name' => 'A story', Connector::ROW_KIND => 'todo', 'projectId' => 9, 'editorId' => 1],
                [Connector::IMPORTED_ID => '', 'Name' => 'New', Connector::ROW_KIND => 'todo', 'projectId' => 9, 'editorId' => 1],
            ],
            'tickets',
        );

        $this->assertSame([0, 'task'], [$calls[0][1]['dependingTicketId'], $calls[0][1]['type']], 'a former subtask becomes a task of its own');
        $this->assertSame(0, $calls[1][1]['dependingTicketId']);
        $this->assertArrayNotHasKey('type', $calls[1][1], 'a story stays a story');
        $this->assertSame(['add', 'task'], [$calls[2][0], $calls[2][1]['type']]);
        $this->assertArrayNotHasKey('dependingTicketId', $calls[2][1]);
    }

    public function test_a_subtask_is_linked_to_its_parent_by_sheet_row_when_the_file_names_no_rows(): void
    {
        $calls = [];
        $nextId = 40;
        $connector = $this->connector($calls, ['addTicket' => function ($values) use (&$calls, &$nextId) {
            $calls[] = ['add', $values];

            return ++$nextId;
        }]);

        $connector->importValues(
            [['sourceField' => 'Name', 'leantimeField' => 'headline']],
            [
                // The subitem first: subtasks are saved after to-dos anyway.
                ['Name' => 'Buy posts', Connector::ROW_KEY => '8', Connector::ROW_KIND => 'subtask', Connector::PARENT_KEY => Connector::ROW_LINK.'6', 'projectId' => 9, 'editorId' => 1],
                ['Name' => 'Fix the fence', Connector::ROW_KEY => '6', Connector::ROW_KIND => 'todo', 'projectId' => 9, 'editorId' => 1],
            ],
            'tickets',
        );

        $this->assertSame(['Fix the fence', 'Buy posts'], array_column(array_column($calls, 1), 'headline'));
        $this->assertSame([41, 'subtask'], [$calls[1][1]['dependingTicketId'], $calls[1][1]['type']]);
    }

    public function test_a_files_own_key_that_looks_like_a_sheet_row_link_is_not_mistaken_for_one(): void
    {
        $calls = [];
        $nextId = 40;
        $connector = $this->connector($calls, ['addTicket' => function ($values) use (&$calls, &$nextId) {
            $calls[] = ['add', $values];

            return ++$nextId;
        }]);

        $connector->importValues(
            [['sourceField' => 'Name', 'leantimeField' => 'headline'], ['sourceField' => 'Key', 'leantimeField' => Connector::SOURCE_KEY.':other']],
            [
                ['Name' => 'Named row:6', 'Key' => 'row:6', Connector::ROW_KEY => '5', Connector::ROW_KIND => 'todo', 'projectId' => 9, 'editorId' => 1],
                ['Name' => 'On sheet row 6', 'Key' => '', Connector::ROW_KEY => '6', Connector::ROW_KIND => 'todo', 'projectId' => 9, 'editorId' => 1],
                ['Name' => 'Its subtask', 'Key' => '', Connector::ROW_KEY => '7', Connector::ROW_KIND => 'subtask', Connector::PARENT_KEY => 'row:6', 'projectId' => 9, 'editorId' => 1],
            ],
            'tickets',
        );

        $this->assertSame(41, end($calls)[1]['dependingTicketId'], 'under the row with that key');
    }

    public function test_a_to_do_with_a_skipped_value_is_listed_with_the_fields_left_out(): void
    {
        $calls = [];
        $fields = [
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Owner', 'leantimeField' => 'editorId'],
            ['sourceField' => 'State', 'leantimeField' => 'status'],
        ];
        $base = ['projectId' => 9, 'editorId' => '', 'status' => null];
        $nextId = 40;

        $result = $this->connector($calls, ['addTicket' => function ($values) use (&$nextId) {
            return ++$nextId;
        }])->importValues($fields, [
            $base + ['Title' => 'Receipts', 'Owner' => '', 'State' => 'kind:new', Connector::SKIPPED => 'Owner'.Connector::SKIPPED_SEPARATOR.'State'],
            $base + ['Title' => 'Payment', 'Owner' => 'ben@example.com', 'State' => 'Done'],
        ], 'tickets');

        $this->assertCount(1, $result->skipped, 'only the row with a skipped value');
        $this->assertSame('Receipts', array_values($result->skipped)[0]['headline']);
        $this->assertSame(9, array_values($result->skipped)[0]['projectId']);
        $this->assertSame(['editorId', 'status'], array_values($result->skipped)[0]['fields']);
        $this->assertGreaterThan(0, array_values($result->skipped)[0]['id']);
    }

    public function test_an_update_without_a_project_reads_its_status_in_the_project_it_is_in(): void
    {
        session(['userdata.id' => 5]);
        $statusLabels = fn (): array => [3 => ['name' => 'New', 'statusType' => 'NEW'], 4 => ['name' => 'In Progress', 'statusType' => 'INPROGRESS'], 0 => ['name' => 'Done', 'statusType' => 'DONE']];
        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Status', 'leantimeField' => 'status'],
        ];
        $rows = [
            ['ID' => '12', 'Title' => 'A', 'Status' => 'In Progress'],
            // "Skip for now" on the status question.
            ['ID' => '13', 'Title' => 'B', 'Status' => 'kind:new'],
        ];

        $calls = [];
        $connector = $this->connector($calls, ['getStatusLabels' => $statusLabels], ['isUserAssignedToProject' => fn (): bool => true]);
        $flags = $connector->parseValues($fields, $rows, 'tickets');

        $this->assertSame([], $flags);
        $this->assertArrayNotHasKey('Status', $connector->reviewProblems($flags)['fixable'], 'no question that no answer could settle');
        $this->assertSame([4, 3], array_column($connector->reviewedValues(), 'status'), 'its own project\'s In Progress, and New for a skipped status');

        $connector->importValues($fields, (new ReviewedRows)->load()['values'], 'tickets');
        $this->assertSame([4, 3], [$calls[0][1]['status'], $calls[1][1]['status']]);
        $this->assertArrayNotHasKey('projectId', $calls[0][1], 'the to-do stays in its project');

        // A to-do in a project the person can't open: its statuses aren't read, as before.
        $connector = $this->connector($calls, ['getStatusLabels' => $statusLabels], ['isUserAssignedToProject' => fn (): bool => false]);
        $connector->parseValues($fields, [$rows[0]], 'tickets');
        $this->assertSame([null], array_column($connector->reviewedValues(), 'status'));
        $this->assertArrayNotHasKey(Connector::STORED_PROJECT, $connector->reviewedValues()[0]);
    }

    public function test_an_update_without_a_project_is_checked_and_put_in_a_sprint_in_the_project_it_is_in(): void
    {
        session(['userdata.id' => 5]);
        $this->sprints([5 => 'Sprint 1']);
        $calls = [];
        $connector = $this->connector($calls, [], [
            'isUserAssignedToProject' => fn (int $userId, int $projectId): bool => $userId !== 2,
            'getProjectName' => fn ($id): string => 'Website',
        ], ['getUserByEmail' => fn ($email): array => ['id' => $email === 'ben@example.com' ? 2 : 7]], [], [], [
            // The to-do is assigned to someone else now.
            'getTicket' => fn ($id): TicketModel => $this->ticket((int) $id, 'task'),
        ]);
        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Assignee', 'leantimeField' => 'editorId'],
            ['sourceField' => 'Sprint', 'leantimeField' => 'sprint'],
        ];

        // Ben isn't on the team of the to-do's project: said on the check step, not at import.
        $flags = $connector->parseValues($fields, [['ID' => '12', 'Title' => 'A', 'Assignee' => 'ben@example.com', 'Sprint' => 'Sprint 1']], 'tickets');
        $this->assertStringContainsString('notification.import_row_assignee_not_on_team|2|ben@example.com|Website', implode("\n", $flags));

        // Someone on the team: the to-do goes into its project's sprint.
        $this->assertSame([], $connector->parseValues($fields, [['ID' => '12', 'Title' => 'A', 'Assignee' => 'ada@example.com', 'Sprint' => 'Sprint 1']], 'tickets'));
        $connector->importValues($fields, $connector->reviewedValues(), 'tickets');
        $this->assertSame(5, $calls[0][1]['sprint'] ?? null);
        $this->assertArrayNotHasKey('projectId', $calls[0][1]);
    }

    public function test_an_empty_date_cell_on_an_update_keeps_the_to_dos_date(): void
    {
        $calls = [];
        $connector = $this->connector($calls);
        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Due', 'leantimeField' => 'dateToFinish'],
            ['sourceField' => 'Start', 'leantimeField' => 'editFrom'],
        ];

        $connector->importValues($fields, [
            ['ID' => '12', 'Title' => 'Kept', 'Due' => '', 'Start' => '', 'projectId' => 9],
            ['ID' => '', 'Title' => 'New', 'Due' => '', 'Start' => '', 'projectId' => 9, 'editorId' => 1],
        ], 'tickets');

        $this->assertSame('update', $calls[0][0]);
        $this->assertArrayNotHasKey('dateToFinish', $calls[0][1], 'the to-do keeps its due date');
        $this->assertArrayNotHasKey('editFrom', $calls[0][1]);
        $this->assertSame('add', $calls[1][0]);
        $this->assertSame('', $calls[1][1]['dateToFinish'], 'a new to-do without one has none');
    }

    public function test_a_skipped_value_on_an_update_without_a_project_counts_in_the_project_it_is_in(): void
    {
        $calls = [];
        $result = $this->connector($calls)->importValues(
            [['sourceField' => 'ID', 'leantimeField' => 'id'], ['sourceField' => 'Title', 'leantimeField' => 'headline'], ['sourceField' => 'Owner', 'leantimeField' => 'editorId']],
            [['ID' => '12', 'Title' => 'Receipts', 'Owner' => '', 'editorId' => '', Connector::STORED_PROJECT => 9, Connector::SKIPPED => 'Owner']],
            'tickets'
        );

        $this->assertSame([[12, 9]], array_map(fn (array $item): array => [$item['id'], $item['projectId']], array_values($result->skipped)), 'listed under its project, and counted in that project\'s summary');
    }

    public function test_a_skipped_value_stays_in_the_description_gets_a_tag_and_an_update_keeps_its_own(): void
    {
        $this->texts = [
            'text.import_kept_heading' => 'From the import file',
            'label.import_tag_editorId' => 'person to check',
            'label.import_tag_status' => 'status to check',
        ];
        $stored = $this->ticket(12, 'task');
        $stored->tags = 'finance';
        $stored->description = '';
        $calls = [];
        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Owner', 'leantimeField' => 'editorId'],
            ['sourceField' => 'State', 'leantimeField' => 'status'],
        ];
        // Both rows skipped "Zed Nobody" and "Waiting for customer" on the check step.
        $skipped = [
            'Owner' => '', 'State' => 'kind:new', 'editorId' => '', 'status' => 3, 'projectId' => 9,
            Connector::SKIPPED => 'Owner'.Connector::SKIPPED_SEPARATOR.'State',
            Connector::SKIPPED_FROM => ['Owner' => 'Zed Nobody', 'State' => 'Waiting for customer'],
        ];

        $this->connector($calls, ['getTicket' => fn ($id): TicketModel|false => (int) $id === 12 ? $stored : false])->importValues($fields, [
            ['ID' => '', 'Title' => 'New one'] + $skipped,
            ['ID' => '12', 'Title' => 'Updated one'] + $skipped,
        ], 'tickets');

        $block = '<p><strong>From the import file</strong></p><p><strong>Owner:</strong> Zed Nobody</p><p><strong>State:</strong> Waiting for customer</p>';
        [$add, $update] = [$calls[0][1], $calls[1][1]];
        $this->assertSame(['add', 3, '', 'person to check,status to check', $block], [$calls[0][0], $add['status'], $add['editorId'], $add['tags'], $add['description']], 'a new to-do starts as New without a person, keeps the file\'s values in its description and is tagged');
        $this->assertSame('update', $calls[1][0]);
        $this->assertArrayNotHasKey('status', $update, 'an update keeps its status');
        $this->assertArrayNotHasKey('editorId', $update, 'and its person');
        $this->assertSame(['finance,person to check,status to check', $block], [$update['tags'], $update['description']], 'its own tags stay');
    }

    public function test_an_epic_the_file_updates_keeps_its_milestone_dates_unless_it_has_its_own(): void
    {
        $calls = [];
        $connector = $this->connector($calls, ['getTicket' => fn ($id): TicketModel => $this->ticket((int) $id, 'milestone')]);
        $fields = [
            ['sourceField' => Connector::IMPORTED_ID, 'leantimeField' => 'id'],
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Due', 'leantimeField' => 'dateToFinish'],
        ];
        $base = ['projectId' => 9, 'editorId' => 1, Connector::ROW_KIND => 'milestone'];

        $connector->importValues($fields, [
            $base + ['Summary' => 'No dates of its own', 'Due' => '', Connector::IMPORTED_ID => '60'],
            $base + ['Summary' => 'Its own due date', 'Due' => '2026-12-18', Connector::IMPORTED_ID => '61'],
        ], 'tickets');

        $this->assertArrayNotHasKey('editTo', $calls[0][1], 'dates worked out from its to-dos or today don\'t replace the milestone\'s');
        $this->assertArrayNotHasKey('editFrom', $calls[0][1]);
        $this->assertNotEmpty($calls[1][1]['editTo'], 'the file\'s own date is saved');
    }

    public function test_a_milestone_import_keeps_a_skipped_person_on_an_update(): void
    {
        $this->texts = ['text.import_kept_heading' => 'From the import file', 'label.import_tag_editorId' => 'person to check'];
        $calls = [];
        $result = $this->connector($calls, ['getTicket' => fn ($id): TicketModel => $this->ticket((int) $id, 'milestone')])->importValues(
            [['sourceField' => 'ID', 'leantimeField' => 'id'], ['sourceField' => 'Title', 'leantimeField' => 'headline'], ['sourceField' => 'Owner', 'leantimeField' => 'editorId']],
            [['ID' => '60', 'Title' => 'Launch', 'Owner' => '', 'projectId' => 9, 'editorId' => '', Connector::SKIPPED => 'Owner', Connector::SKIPPED_FROM => ['Owner' => 'Zed Nobody']]],
            'milestones'
        );

        $this->assertSame('update', $calls[0][0]);
        $this->assertArrayNotHasKey('editorId', $calls[0][1], 'the milestone keeps its person');
        $this->assertArrayNotHasKey('tags', $calls[0][1], 'a milestone\'s "tags" is its colour, so it gets no tag');
        $this->assertStringContainsString('<p><strong>Owner:</strong> Zed Nobody</p>', $calls[0][1]['description']);
        $this->assertCount(1, $result->skipped);
    }

    public function test_a_skipped_milestone_is_listed_too(): void
    {
        $calls = [];
        $result = $this->connector($calls)->importValues(
            [['sourceField' => 'Title', 'leantimeField' => 'headline'], ['sourceField' => 'Owner', 'leantimeField' => 'editorId']],
            [['Title' => 'Launch', 'Owner' => '', 'projectId' => 9, 'editorId' => '', Connector::SKIPPED => 'Owner']],
            'milestones'
        );

        $this->assertSame([['Launch', ['editorId']]], array_map(fn (array $item): array => [$item['headline'], $item['fields']], array_values($result->skipped)));
    }

    public function test_the_items_an_earlier_import_made_are_read_in_one_lookup_and_only_where_the_person_can_open_them(): void
    {
        $keys = [];
        foreach (range(1, 500) as $n) {
            $keys['WEB-'.$n] = 1000 + $n;
        }
        $this->importedItems($keys);
        $lookups = [];
        $calls = [];
        $connector = $this->connector($calls, [], [
            // Items in project 8 are where the person can't go.
            'isUserAssignedToProject' => fn (int $userId, int $projectId): bool => $projectId !== 8,
        ], [], [], [], [
            'getTicketsTypeAndProject' => function (array $ids) use (&$lookups): array {
                $lookups[] = count($ids);

                return array_map(fn (int $id): array => ['type' => 'task', 'projectId' => $id === 1001 ? 8 : 9], array_combine($ids, $ids));
            },
        ]);

        $found = $connector->importedBefore('jira', array_fill_keys(array_keys($keys), null));

        $this->assertSame([500], $lookups, 'one lookup for all 500, not one per row');
        $this->assertCount(499, $found);
        $this->assertArrayNotHasKey('WEB-1', $found, 'a to-do in a project the person can\'t open is imported as new');
    }

    public function test_parents_an_earlier_import_made_are_found_by_key(): void
    {
        $this->importedItems(['WEB-1' => 60, 'WEB-2' => [['id' => 61, 'ref' => null], ['id' => 62, 'ref' => null]], 'WEB-3' => 63]);
        $calls = [];
        $connector = $this->connector($calls, ['getTicket' => fn ($id): TicketModel|false => match ((int) $id) {
            60 => $this->ticket(60, 'milestone'),
            61, 62 => $this->ticket((int) $id, 'task'),
            default => false,
        }]);

        $this->assertSame(['WEB-1' => ['id' => 60, 'milestone' => true]], $connector->importedParents('jira', ['WEB-1', 'WEB-2', 'WEB-3', ' ']), 'a key that names two items, or one that was deleted, is no parent');
    }

    public function test_an_epic_without_its_own_dates_spans_the_work_of_its_to_dos(): void
    {
        $calls = [];
        $connector = $this->connector($calls, ['addTicket' => function ($values) use (&$calls) {
            $calls[] = ['add', $values];

            return 100 + count($calls);
        }]);
        $fields = [
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Issue key', 'leantimeField' => Connector::SOURCE_KEY.':jira'],
            ['sourceField' => 'Created', 'leantimeField' => 'date'],
            ['sourceField' => 'Due', 'leantimeField' => 'dateToFinish'],
        ];
        $base = ['projectId' => 9, 'editorId' => 1];

        $connector->importValues($fields, [
            $base + ['Summary' => 'Checkout', 'Issue key' => 'WEB-1', 'Created' => '', 'Due' => '', Connector::ROW_KIND => 'milestone'],
            $base + ['Summary' => 'Page', 'Issue key' => 'WEB-2', 'Created' => '2026-11-02', 'Due' => '2026-11-20', Connector::MILESTONE_KEY => 'WEB-1'],
            $base + ['Summary' => 'Form', 'Issue key' => 'WEB-3', 'Created' => '2026-11-05', 'Due' => '2026-12-10', Connector::MILESTONE_KEY => 'WEB-1'],
        ], 'tickets');

        $milestone = $calls[0][1];
        $this->assertSame('milestone', $milestone['type']);
        $this->assertSame(['11/02/2026', '12/10/2026'], [$milestone['editFrom'], $milestone['editTo']], 'from its earliest to-do\'s start to its latest due date, not one day');
    }

    public function test_a_milestone_without_any_due_date_gets_no_end_and_no_start_from_creation_dates(): void
    {
        $calls = [];
        $connector = $this->connector($calls, ['addTicket' => function ($values) use (&$calls) {
            $calls[] = ['add', $values];

            return 100 + count($calls);
        }]);
        $fields = [
            ['sourceField' => 'Name', 'leantimeField' => 'headline'],
            ['sourceField' => 'Card ID', 'leantimeField' => Connector::SOURCE_KEY.':trello'],
            ['sourceField' => 'Created', 'leantimeField' => 'date'],
            ['sourceField' => 'Start date', 'leantimeField' => 'editFrom'],
            ['sourceField' => 'Due date', 'leantimeField' => 'dateToFinish'],
        ];
        $base = ['projectId' => 9, 'editorId' => 1, 'Created' => '', 'Start date' => '', 'Due date' => ''];

        $connector->importValues($fields, [
            // A list whose cards have no due date: one was only created, one has a planned start.
            ['Name' => 'Summer care', 'Card ID' => 'l-1', Connector::ROW_KIND => 'milestone'] + $base,
            ['Name' => 'Water', 'Card ID' => 'c-1', 'Created' => '2026-03-11', Connector::MILESTONE_KEY => 'l-1'] + $base,
            // A list with only created cards.
            ['Name' => 'Autumn', 'Card ID' => 'l-2', Connector::ROW_KIND => 'milestone'] + $base,
            ['Name' => 'Rake', 'Card ID' => 'c-2', 'Created' => '2026-03-12', Connector::MILESTONE_KEY => 'l-2'] + $base,
            ['Name' => 'Mulch', 'Card ID' => 'c-3', 'Created' => '2026-03-12', 'Start date' => '2026-06-01', Connector::MILESTONE_KEY => 'l-1'] + $base,
        ], 'tickets');

        $byHeadline = array_column(array_column($calls, 1), null, 'headline');
        $this->assertSame([dtHelper()->parseUserDateTime('2026-06-01')->formatDateForUser(), ''], [$byHeadline['Summer care']['editFrom'], $byHeadline['Summer care']['editTo']], 'a planned start, no end: not due before the import');
        $this->assertSame(['', ''], [$byHeadline['Autumn']['editFrom'], $byHeadline['Autumn']['editTo']], 'creation dates alone date nothing');
    }

    public function test_milestones_and_parents_in_another_project_are_not_linked(): void
    {
        $this->texts = ['text.import_links_left_out' => '%s left out'];
        $calls = [];
        $connector = $this->connector($calls, ['addTicket' => function ($values) use (&$calls) {
            $calls[] = ['add', $values];

            return 100 + count($calls);
        }], ticketRepoOverrides: [
            // The milestone an earlier import made (#60) is in project 10; parent #50 is in 9.
            'getProjectIdsOfTickets' => fn (array $ids): array => array_intersect_key([60 => 10, 50 => 9], array_flip(array_map(intval(...), $ids))),
        ]);
        $fields = [
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Issue key', 'leantimeField' => Connector::SOURCE_KEY.':jira'],
        ];

        $result = $connector->importValues($fields, [
            // An epic in project 10, and a story in project 9 that names it.
            ['projectId' => 10, 'editorId' => 1, 'Summary' => 'Checkout', 'Issue key' => 'WEB-1', Connector::ROW_KIND => 'milestone'],
            ['projectId' => 9, 'editorId' => 1, 'Summary' => 'Page', 'Issue key' => 'WEB-2', Connector::MILESTONE_KEY => 'WEB-1'],
            // A story naming a milestone an earlier import made, in project 10.
            ['projectId' => 9, 'editorId' => 1, 'Summary' => 'Form', 'Issue key' => 'WEB-3', Connector::MILESTONE_ID => '60'],
            // A sub-task whose earlier-imported parent is in its own project: linked.
            ['projectId' => 9, 'editorId' => 1, 'Summary' => 'Fix', 'Issue key' => 'WEB-4', Connector::ROW_KIND => 'subtask', Connector::PARENT_ID => '50'],
        ], 'tickets');

        $byHeadline = array_column(array_column($calls, 1), null, 'headline');
        $this->assertArrayNotHasKey('milestoneid', $byHeadline['Page'], 'not linked to a milestone in another project');
        $this->assertArrayNotHasKey('milestoneid', $byHeadline['Form']);
        $this->assertSame(50, $byHeadline['Fix']['dependingTicketId'] ?? null, 'a parent in its own project is linked');
        $this->assertSame(['2 left out'], $result->notes);
    }

    public function test_a_status_is_found_by_its_name_in_any_case_and_with_old_escaped_characters(): void
    {
        $calls = [];
        $connector = $this->connector($calls, [
            // An older status name was stored escaped.
            'getStatusLabels' => fn (): array => [3 => ['name' => 'New', 'statusType' => 'NEW'], 7 => ['name' => 'R&amp;D Review', 'statusType' => 'INPROGRESS'], 8 => ['name' => 'Überprüfung', 'statusType' => 'INPROGRESS']],
        ], [
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name): int => 9,
            'isUserAssignedToProject' => fn (): bool => true,
        ]);
        $fields = [
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Status', 'leantimeField' => 'status'],
        ];

        $connector->parseValues($fields, [
            ['Summary' => 'A', 'Project' => 'Website', 'Status' => 'r&d review'],
            ['Summary' => 'B', 'Project' => 'Website', 'Status' => 'ÜBERPRÜFUNG'],
        ], 'tickets');

        $this->assertSame([7, 8], array_column($connector->reviewedValues(), 'status'));
    }

    public function test_a_kept_column_left_empty_on_a_re_import_drops_its_old_line(): void
    {
        $this->texts = ['text.import_kept_heading' => 'From the import file'];
        $old = '<p><strong>From the import file</strong></p><p><strong>Team:</strong> Old</p><p><strong>Sprint:</strong> Sprint 3</p>';
        $stored = [12 => $this->ticket(12, 'task'), 13 => $this->ticket(13, 'task')];
        $stored[12]->description = '<p>Mine</p>'.$old.'<p>Also mine</p>';
        $stored[13]->description = $old;
        $calls = [];
        $connector = $this->connector($calls, ['getTicket' => fn ($id): TicketModel|false => $stored[(int) $id] ?? false], [
            'getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']],
            'getProjectIdByName' => fn ($all, $name): int => 9,
        ]);
        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Team', 'leantimeField' => Connector::KEEP_IN_DESCRIPTION],
            ['sourceField' => 'Sprint', 'leantimeField' => Connector::KEEP_IN_DESCRIPTION],
        ];
        $this->assertSame([], $connector->parseValues($fields, [
            ['ID' => '12', 'Summary' => 'A', 'Project' => 'Website', 'Team' => '', 'Sprint' => 'Sprint 4'],
            ['ID' => '13', 'Summary' => 'B', 'Project' => 'Website', 'Team' => '', 'Sprint' => ''],
        ], 'tickets'));
        $connector->importValues($fields, (new ReviewedRows)->load()['values'], 'tickets');

        $this->assertSame('<p>Mine</p><p><strong>From the import file</strong></p><p><strong>Sprint:</strong> Sprint 4</p><p>Also mine</p>', $calls[0][1]['description'], 'the empty Team drops its old line; Sprint is replaced, not added twice');
        $this->assertSame('', $calls[1][1]['description'], 'nothing left to keep: the block goes');
    }

    public function test_an_update_without_a_project_reads_its_status_and_sprint_in_the_project_it_is_in(): void
    {
        session(['userdata.id' => 5]);
        $this->sprints([5 => 'Sprint 1']);
        $calls = [];
        $connector = $this->connector($calls, [
            'getStatusLabels' => fn (): array => [3 => ['name' => 'New', 'statusType' => 'NEW'], 0 => ['name' => 'Done', 'statusType' => 'DONE']],
        ], ['isUserAssignedToProject' => fn (): bool => true]);
        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Status', 'leantimeField' => 'status'],
            ['sourceField' => 'Sprint', 'leantimeField' => 'sprint'],
        ];

        $this->assertSame([], $connector->parseValues($fields, [['ID' => '12', 'Title' => 'A', 'Status' => 'Done', 'Sprint' => 'Sprint 1']], 'tickets'));
        $connector->importValues($fields, $connector->reviewedValues(), 'tickets');

        $this->assertSame('update', $calls[0][0]);
        $this->assertSame([0, 5], [$calls[0][1]['status'], $calls[0][1]['sprint'] ?? null], 'Done and Sprint 1 of the to-do\'s own project');
        $this->assertArrayNotHasKey('projectId', $calls[0][1], 'the to-do stays in its project');

        // A to-do in a project the person can't open: its statuses aren't read, as before.
        $connector = $this->connector($calls, [
            'getStatusLabels' => fn (): array => [0 => ['name' => 'Done', 'statusType' => 'DONE']],
        ], ['isUserAssignedToProject' => fn (): bool => false]);
        $connector->parseValues($fields, [['ID' => '12', 'Title' => 'A', 'Status' => 'Done', 'Sprint' => '']], 'tickets');
        $this->assertNull($connector->reviewedValues()[0]['status']);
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

            return $this->connector($calls, [
                'getTicket' => fn ($id): TicketModel => $this->ticket((int) $id, 'task'),
                // Statuses are read per project (statusIdFor()): which project is what's checked.
                'getStatusLabels' => function ($projectId) use (&$statusLookups): array {
                    $statusLookups[] = $projectId;

                    return [7 => ['name' => 'Review', 'statusType' => 'INPROGRESS']];
                },
            ], [
                'isUserAssignedToProject' => fn (int $userId, int $projectId): bool => $userId === 5 ? $canOpen : false,
                'getProjectName' => fn ($id): string => 'Website',
            ], ['getUserByEmail' => fn ($email): array => ['id' => 2]], [], [], [
                'getTicket' => fn ($id): TicketModel => $this->ticket((int) $id, 'task'),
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

    public function test_tags_are_saved_separated_by_commas_without_spaces_each_once(): void
    {
        $calls = [];
        $this->connector($calls)->importValues(
            [['sourceField' => 'Title', 'leantimeField' => 'headline'], ['sourceField' => 'Labels', 'leantimeField' => 'tags'], ['sourceField' => 'Labels (2)', 'leantimeField' => 'tags']],
            [
                // Planner and Outlook separate with ";", Trello and ClickUp with ", ".
                ['Title' => 'Fix the fence', 'Labels' => 'Repairs; Outdoor;', 'Labels (2)' => 'repairs, Spring', 'projectId' => 9, 'editorId' => 1],
                ['Title' => 'Order seeds', 'Labels' => '', 'Labels (2)' => '', 'projectId' => 9, 'editorId' => 1],
            ],
            'tickets',
        );

        $this->assertSame('Repairs,Outdoor,Spring', $calls[0][1]['tags'], 'the tag filter compares the text between commas');
        $this->assertSame('', $calls[1][1]['tags']);
    }

    public function test_a_milestones_colour_is_kept_as_it_is(): void
    {
        $calls = [];
        $this->connector($calls)->importValues(
            [['sourceField' => 'Title', 'leantimeField' => 'headline'], ['sourceField' => 'Colour', 'leantimeField' => 'tags']],
            [['Title' => 'Launch', 'Colour' => 'rgba(255, 255, 255, 0.5)', 'projectId' => 9, 'editorId' => 1]],
            'milestones',
        );

        $this->assertSame('rgba(255, 255, 255, 0.5)', $calls[0][1]['tags'] ?? null, 'a milestone\'s "tags" is its colour');
    }
}
