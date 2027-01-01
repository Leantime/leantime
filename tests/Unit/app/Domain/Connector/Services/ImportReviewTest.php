<?php

namespace Unit\app\Domain\Connector\Services;

use Leantime\Core\Language;
use Leantime\Domain\Connector\Services\Connector;
use Leantime\Domain\Connector\Services\ImportReview;
use Leantime\Domain\Connector\Services\Integrations;
use Leantime\Domain\Connector\Services\ReviewFixes;
use Leantime\Domain\Connector\Services\ReviewTable;
use Leantime\Domain\CsvImport\Services\Presets;
use Unit\TestCase;

/**
 * The check step shared by the import page and the MCP tools: rows imported before.
 */
final class ImportReviewTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_only_the_review_says_which_to_do_a_row_updates(): void
    {
        $parsed = [];
        $lookups = [];
        $connector = $this->make(Connector::class, [
            'importedBefore' => function (string $source, array $refsByKey) use (&$lookups): array {
                $lookups[] = [$source, $refsByKey];

                return ['WEB-1' => 12];
            },
            'parseValues' => function ($fields, $values) use (&$parsed): array {
                $parsed = [$fields, $values];

                return [];
            },
            'reviewProblems' => fn (): array => ['cells' => [], 'general' => [], 'fixable' => []],
            'reviewedValues' => fn (): array => [],
        ]);
        $review = new ImportReview(
            $connector,
            new Presets,
            $this->make(ReviewFixes::class, ['apply' => fn ($values) => $values, 'choices' => fn (): array => ['open' => [], 'applied' => []]]),
            $this->make(ReviewTable::class, ['build' => fn (): array => []]),
            $this->make(Integrations::class, ['getEntityFields' => fn (): array => []]),
            $this->make(Language::class, ['__' => fn (string $key): string => $key]),
        );

        // Jira rows, as an assistant might pass them: the second one names a to-do of its own.
        $jira = ['Summary' => '', 'Issue Type' => 'Task', 'Status' => 'To Do', 'Priority' => 'High', 'Assignee' => '', 'Reporter' => '', 'Created' => ''];
        $review->review([
            ['Issue key' => 'WEB-1', 'Issue id' => '10001'] + $jira,
            ['Issue key' => 'WEB-2', 'Issue id' => '10002', Connector::IMPORTED_ID => '777'] + $jira,
        ], [['sourceField' => 'Summary', 'leantimeField' => 'headline']], 'tickets', 9, [], 'update');

        $this->assertSame([['jira', ['WEB-1' => '10001', 'WEB-2' => '10002']]], $lookups, 'keys with their Issue ids');
        [$fields, $values] = $parsed;
        $this->assertSame('12', $values[0][Connector::IMPORTED_ID]);
        $this->assertArrayNotHasKey(Connector::IMPORTED_ID, $values[1], 'a row can\'t name the to-do it updates');
        $this->assertContains(['sourceField' => 'Issue id', 'leantimeField' => Connector::SOURCE_REF.':jira'], $fields);
    }

    public function test_only_a_choice_on_the_check_step_adds_someone_to_a_project_team(): void
    {
        foreach (['tickets', 'milestones'] as $entity) {
            $parsed = [];
            $connector = $this->make(Connector::class, [
                'importedBefore' => fn (): array => [],
                'importedParents' => fn (): array => [],
                'parseValues' => function ($fields, $values) use (&$parsed): array {
                    $parsed = $values;

                    return [];
                },
                'reviewProblems' => fn (): array => ['cells' => [], 'general' => [], 'fixable' => []],
                'reviewedValues' => fn (): array => [],
                'newSprints' => fn (): array => [],
                'newProjects' => fn (): array => [],
            ]);
            // The choices are applied as on the check step.
            $review = new ImportReview(
                $connector,
                new Presets,
                $this->make(ReviewFixes::class, ['choices' => fn (): array => ['open' => [], 'applied' => []]]),
                $this->make(ReviewTable::class, ['build' => fn (): array => []]),
                $this->make(Integrations::class, ['getEntityFields' => fn (): array => []]),
                $this->make(Language::class, ['__' => fn (string $key): string => $key]),
            );
            $fields = [['sourceField' => 'Title', 'leantimeField' => 'headline'], ['sourceField' => 'Owner', 'leantimeField' => 'editorId']];
            $chosen = [ReviewFixes::fixKey('Owner', 'Zed Nobody') => ['column' => 'Owner', 'from' => 'Zed Nobody', 'to' => Connector::ADD_TO_TEAM.'zed@example.com']];

            $review->review([
                ['Title' => 'Order seeds', 'Owner' => ' '.Connector::ADD_TO_TEAM.'ben@example.com'],
                ['Title' => 'Plan beds', 'Owner' => 'Zed Nobody'],
            ], $fields, $entity, 9, $chosen, '');

            $this->assertSame('ben@example.com', $parsed[0]['Owner'], $entity.': a cell with the marker names the person, checked like anyone else');
            $this->assertSame(Connector::ADD_TO_TEAM.'zed@example.com', $parsed[1]['Owner'], $entity.': the choice still adds them');
        }
    }

    public function test_a_marker_repeated_or_in_clickups_brackets_still_names_only_the_person(): void
    {
        $row = fn (string $id, string $assignees): array => ['Task ID' => $id, 'Task Name' => 'Task '.$id, 'Task Content' => 'null', 'Status' => 'to do', 'Date Created' => '1733143252375', 'Date Created Text' => '', 'Due Date' => '', 'Parent ID' => 'null', 'Assignees' => $assignees, 'List Name' => 'Garden', 'Space Name' => 'Club'];
        $rows = [
            $row('a1', Connector::ADD_TO_TEAM.Connector::ADD_TO_TEAM.'ben@example.com'),
            $row('a2', '['.Connector::ADD_TO_TEAM.'ben@example.com]'),
        ];

        $parsed = [];
        $this->plainReview($parsed)->review($rows, [['sourceField' => 'Task Name', 'leantimeField' => 'headline'], ['sourceField' => 'Assignees', 'leantimeField' => 'editorId']], 'tickets', 9, [], '');

        $this->assertSame('ben@example.com', $parsed[0]['Assignees'], 'a repeated marker');
        $this->assertSame('ben@example.com', $parsed[1]['Assignees'], 'a marker inside the brackets ClickUp writes lists in');
    }

    public function test_with_the_files_own_id_matched_the_key_still_goes_along_for_links_and_re_imports(): void
    {
        $parsed = [];
        $connector = $this->make(Connector::class, [
            'parseValues' => function ($fields) use (&$parsed): array {
                $parsed = $fields;

                return [];
            },
            'reviewProblems' => fn (): array => ['cells' => [], 'general' => [], 'fixable' => []],
            'reviewedValues' => fn (): array => [],
            'importedParents' => fn (): array => [],
            'newSprints' => fn (): array => [],
        ]);
        $review = new ImportReview(
            $connector,
            new Presets,
            $this->make(ReviewFixes::class, ['apply' => fn ($values) => $values, 'choices' => fn (): array => ['open' => [], 'applied' => []]]),
            $this->make(ReviewTable::class, ['build' => fn (): array => []]),
            $this->make(Integrations::class, ['getEntityFields' => fn (): array => []]),
            $this->make(Language::class, ['__' => fn (string $key): string => $key]),
        );

        $jira = ['Summary' => 'A', 'Issue Type' => 'Task', 'Status' => 'To Do', 'Priority' => 'High', 'Assignee' => '', 'Reporter' => '', 'Created' => '', 'Leantime Id' => '12'];
        $review->review([['Issue key' => 'WEB-1', 'Issue id' => '10001'] + $jira], [
            ['sourceField' => 'Summary', 'leantimeField' => 'headline'],
            ['sourceField' => 'Leantime Id', 'leantimeField' => 'id'],
        ], 'tickets', 9, [], '');

        $this->assertContains(['sourceField' => 'Issue key', 'leantimeField' => Connector::SOURCE_KEY.':jira'], $parsed, 'epics and parents are linked by it, and the next import finds the to-do');
        $this->assertContains(['sourceField' => 'Issue id', 'leantimeField' => Connector::SOURCE_REF.':jira'], $parsed);
    }

    /**
     * A review whose parse step records the rows it gets, with parents an earlier import made.
     *
     * @param  array<int, array<string, mixed>>  $parsed  Filled with the rows the parse step gets.
     * @param  callable|null  $apply  The person's choices applied to the rows (none by default).
     */
    private function structureReview(array &$parsed, ?callable $apply = null): ImportReview
    {
        $connector = $this->make(Connector::class, [
            'importedBefore' => fn (): array => [],
            'importedParents' => fn (string $source, array $keys): array => array_intersect_key([
                'OLD-9' => ['id' => 50, 'milestone' => false],
                'OLD-1' => ['id' => 60, 'milestone' => true],
            ], array_flip($keys)),
            'parseValues' => function ($fields, $values) use (&$parsed): array {
                $parsed = $values;

                return [];
            },
            'reviewProblems' => fn (): array => ['cells' => [], 'general' => [], 'fixable' => []],
            'reviewedValues' => fn (): array => [],
            'newSprints' => fn (): array => [],
        ]);

        return new ImportReview(
            $connector,
            new Presets,
            $this->make(ReviewFixes::class, ['apply' => $apply ?? fn ($values) => $values, 'choices' => fn (): array => ['open' => [], 'applied' => []]]),
            $this->make(ReviewTable::class, ['build' => fn (): array => []]),
            $this->make(Integrations::class, ['getEntityFields' => fn (): array => []]),
            $this->make(Language::class, ['__' => fn (string $key): string => $key.'|%s']),
        );
    }

    /**
     * A Trello board as the file reader writes it: a list, two cards in it, a checklist item.
     *
     * @return array{0: array<int, array<string, string>>, 1: array<int, array{sourceField: string, leantimeField: string}>}
     */
    private function trelloBoard(string $list = 'Spring'): array
    {
        $empty = ['Board' => 'Garden club', 'Checklist' => '', 'Due complete' => ''];
        $rows = [
            ['Card ID' => 'l-1', 'Type' => 'List', 'Name' => $list, 'Status' => '', 'Parent' => ''] + $empty,
            ['Card ID' => 'c-1', 'Type' => 'Card', 'Name' => 'Order seeds', 'Status' => $list, 'Parent' => 'l-1', 'Due complete' => 'Yes'] + $empty,
            ['Card ID' => 'c-2', 'Type' => 'Card', 'Name' => 'Book the hall', 'Status' => $list, 'Parent' => 'l-1'] + $empty,
            ['Card ID' => 'i-1', 'Type' => 'Checklist item', 'Name' => 'Beans', 'Status' => 'Complete', 'Parent' => 'c-1'] + $empty,
        ];
        $fields = [
            ['sourceField' => 'Name', 'leantimeField' => 'headline'],
            ['sourceField' => 'Type', 'leantimeField' => 'type'],
            ['sourceField' => 'Status', 'leantimeField' => 'status'],
        ];

        return [$rows, $fields];
    }

    public function test_a_boards_lists_leantime_doesnt_know_are_asked_about_and_not_imported_until_then(): void
    {
        [$rows, $fields] = $this->trelloBoard();

        $parsed = [];
        $result = $this->structureReview($parsed)->review($rows, $fields, 'tickets', 9, [], '');

        $this->assertSame(['text.import_lists_choose|%s'], $result['flags']);
        $this->assertTrue($result['undecided']);
        $this->assertSame([['Spring'], false, ''], [$result['structure']['lists'], $result['structure']['listsKnown'], $result['structure']['listChoice']]);
        $this->assertSame(['Order seeds', 'Book the hall', 'Beans'], array_column($parsed, 'Name'), 'the list row isn\'t a to-do');
        $this->assertSame('Spring', $parsed[1]['Status'], 'cards keep their list as status');
    }

    public function test_lists_as_milestones_hold_their_cards_done_when_the_due_date_is_marked_complete(): void
    {
        [$rows, $fields] = $this->trelloBoard();

        $parsed = [];
        $result = $this->structureReview($parsed)->review($rows, $fields, 'tickets', 9, [], '', ['lists' => 'milestones']);

        $this->assertSame([], $result['flags']);
        $this->assertSame(['milestones', 2], [$result['structure']['listChoice'], $result['structure']['inLists']]);
        $this->assertArrayNotHasKey('listStatuses', $result['structure']);
        $this->assertSame(['milestone', 'milestone'], [$parsed[0][Connector::ROW_KIND], $parsed[0]['Type']]);
        $this->assertSame(['l-1', 'kind:done'], [$parsed[1][Connector::MILESTONE_KEY], $parsed[1]['Status']]);
        $this->assertSame(['l-1', 'kind:new'], [$parsed[2][Connector::MILESTONE_KEY], $parsed[2]['Status']]);
        $this->assertSame(['subtask', 'c-1', 'Complete'], [$parsed[3][Connector::ROW_KIND], $parsed[3][Connector::PARENT_KEY], $parsed[3]['Status']], 'a checklist item stays a subtask with its own state');
        $this->assertSame('Spring', $result['values'][1]['Status'], 'the check table still shows the list the card is in');
    }

    public function test_archived_cards_get_the_archived_status_whatever_their_list(): void
    {
        [$rows, $fields] = $this->trelloBoard('To Do');
        $rows = array_map(fn (array $row): array => $row + ['Archived' => ''], $rows);
        // Order seeds is archived and its due date complete; the card of an archived list has no list.
        $rows[1]['Archived'] = 'Yes';
        $rows[] = ['Card ID' => 'c-9', 'Type' => 'Card', 'Name' => 'Old poster', 'Status' => 'Old ideas', 'Parent' => '', 'Archived' => 'Yes'] + $rows[2];

        foreach (['statuses', 'milestones'] as $lists) {
            $parsed = [];
            $result = $this->structureReview($parsed)->review($rows, $fields, 'tickets', 9, [], '', ['lists' => $lists]);
            $byName = array_column($parsed, null, 'Name');

            $this->assertSame(['1', ''], [$byName['Order seeds'][Connector::ARCHIVED] ?? null, $byName['Order seeds']['Status']], $lists.': archived wins over a complete due date');
            $this->assertSame(['1', ''], [$byName['Old poster'][Connector::ARCHIVED] ?? null, $byName['Old poster']['Status']], $lists.': a card of an archived list');
            $this->assertArrayNotHasKey(Connector::ARCHIVED, $byName['Book the hall'], $lists.': an open card');
            $this->assertSame('Complete', $byName['Beans']['Status'], $lists.': a checklist item keeps its own state');
            $this->assertSame(2, $result['structure']['archived'], $lists.': counted for Ready');
        }
        $result = $this->structureReview($parsed)->review($rows, $fields, 'tickets', 9, [], '', ['lists' => 'statuses']);
        $this->assertSame(['Old ideas'], $result['structure']['unusedStatuses'], 'only archived cards have it; To Do still has an open card');

        $result = $this->structureReview($parsed)->review($rows, [$fields[0], $fields[1]], 'tickets', 9, [], '', ['lists' => 'statuses']);
        $this->assertSame(0, $result['structure']['archived'], 'no status imported: nothing to set');
    }

    public function test_only_the_archived_column_archives_a_card(): void
    {
        [$rows, $fields] = $this->trelloBoard('kind:archived');
        // An open card in a list named like the old marker, and a file column named like the new one.
        $rows = array_map(fn (array $row): array => $row + ['Archived' => '', Connector::ARCHIVED => '1'], $rows);

        foreach (['statuses', 'milestones'] as $lists) {
            $parsed = [];
            $result = $this->structureReview($parsed)->review($rows, $fields, 'tickets', 9, [], '', ['lists' => $lists]);
            $byName = array_column($parsed, null, 'Name');

            $this->assertArrayNotHasKey(Connector::ARCHIVED, $byName['Book the hall'], $lists.': the file can\'t archive a card');
            $this->assertSame(0, $result['structure']['archived'], $lists);
            $this->assertSame($lists === 'statuses' ? 'kind:archived' : 'kind:new', $byName['Book the hall']['Status'], $lists.': its status as without the Archived column');
        }
    }

    public function test_a_status_is_unused_only_when_no_row_gets_its_status_from_it(): void
    {
        [$rows, $fields] = $this->trelloBoard('Doing');
        $rows = array_map(fn (array $row): array => $row + ['Archived' => ''], $rows);
        // Doing's cards come from the milestone and an archived card; doing (another case) and
        // Waiting each still have an open card outside a list.
        $rows[] = ['Card ID' => 'c-7', 'Name' => 'Old flyer', 'Status' => 'Doing', 'Parent' => '', 'Archived' => 'Yes'] + $rows[2];
        $rows[] = ['Card ID' => 'c-8', 'Name' => 'Paint signs', 'Status' => 'doing', 'Parent' => ''] + $rows[2];
        $rows[] = ['Card ID' => 'c-9', 'Name' => 'Rent tables', 'Status' => 'Waiting', 'Parent' => '', 'Archived' => 'Yes'] + $rows[2];
        $rows[] = ['Card ID' => 'c-10', 'Name' => 'Call caterer', 'Status' => ' Waiting ', 'Parent' => ''] + $rows[2];

        $parsed = [];
        $result = $this->structureReview($parsed)->review($rows, $fields, 'tickets', 9, [], '', ['lists' => 'milestones']);
        $this->assertSame(['Doing'], $result['structure']['unusedStatuses'], 'milestone and archived cards together; doing and Waiting still in use');

        $result = $this->structureReview($parsed)->review($rows, $fields, 'tickets', 9, [], '', ['lists' => 'statuses']);
        $this->assertSame([], $result['structure']['unusedStatuses'], 'as statuses, Doing\'s open cards still use it');
    }

    public function test_a_to_do_a_list_card_updates_keeps_its_status_unless_the_card_is_complete(): void
    {
        [$rows, $fields] = $this->trelloBoard();
        // Order seeds (complete) and Book the hall (not) are to-dos already; Water the beds is new.
        $rows[] = ['Card ID' => 'c-3', 'Name' => 'Water the beds'] + $rows[2];
        $ids = ['c-1' => '12', 'c-2' => '13'];
        $rows = array_map(fn (array $row): array => $row + ['Leantime Id' => $ids[$row['Card ID']] ?? ''], $rows);

        $parsed = [];
        $this->structureReview($parsed)->review($rows, [...$fields, ['sourceField' => 'Leantime Id', 'leantimeField' => 'id']], 'tickets', 9, [], '', ['lists' => 'milestones']);

        $this->assertSame('', $parsed[2]['Status'], 'an update without a status keeps the one set in Leantime');
        $this->assertSame('kind:done', $parsed[1]['Status'], 'completed in Trello');
        $this->assertSame('kind:new', $parsed[4]['Status'], 'a new to-do starts as new');
    }

    public function test_a_status_skipped_while_lists_were_statuses_is_not_skipped_once_they_are_milestones(): void
    {
        [$rows, $fields] = $this->trelloBoard();
        // "Skip for now" on the list's name, chosen while the lists were statuses; Beans' skip stays.
        $skip = function (array $values): array {
            foreach ($values as &$row) {
                if (in_array($row['Name'], ['Order seeds', 'Beans'], true)) {
                    $row[Connector::SKIPPED] = 'Status'.Connector::SKIPPED_SEPARATOR.'Board';
                    $row[Connector::SKIPPED_FROM] = ['Status' => $row['Status'], 'Board' => 'Garden club'];
                }
            }

            return $values;
        };

        $parsed = [];
        $this->structureReview($parsed, $skip)->review($rows, $fields, 'tickets', 9, [], '', ['lists' => 'milestones']);

        $this->assertSame('kind:done', $parsed[1]['Status']);
        $this->assertSame(['Board'], Connector::skippedColumns($parsed[1]), 'the card\'s status comes from the card now');
        $this->assertSame(['Board' => 'Garden club'], $parsed[1][Connector::SKIPPED_FROM]);
        $this->assertSame(['Status', 'Board'], Connector::skippedColumns($parsed[3]), 'a checklist item keeps its skip');
    }

    public function test_without_the_type_column_matched_the_lists_are_not_imported_as_to_dos(): void
    {
        [$rows, $fields] = $this->trelloBoard();
        $fields = array_values(array_filter($fields, fn (array $match): bool => $match['leantimeField'] !== 'type'));

        $parsed = [];
        $result = $this->structureReview($parsed)->review($rows, $fields, 'tickets', 9, [], '');

        $this->assertSame(['Order seeds', 'Book the hall', 'Beans'], array_column($parsed, 'Name'));
        $this->assertSame([], $result['structure']['lists'], 'without the structure, no question either');
    }

    public function test_with_another_column_matched_to_type_the_lists_are_still_found_by_the_boards_type(): void
    {
        [$rows, $fields] = $this->trelloBoard();
        foreach ($rows as &$row) {
            $row['Work type'] = 'Task';
        }
        unset($row);
        $fields = array_map(fn (array $match): array => $match['leantimeField'] === 'type' ? ['sourceField' => 'Work type', 'leantimeField' => 'type'] : $match, $fields);

        $parsed = [];
        $result = $this->structureReview($parsed)->review($rows, $fields, 'tickets', 9, [], '');

        $this->assertSame(['Spring'], $result['structure']['lists']);
        $this->assertSame(['Order seeds', 'Book the hall', 'Beans'], array_column($parsed, 'Name'), 'the list row isn\'t a to-do');
    }

    public function test_only_a_yes_in_due_complete_makes_a_card_done(): void
    {
        [$rows, $fields] = $this->trelloBoard();
        $rows[1]['Due complete'] = 'No';
        $rows[2]['Due complete'] = 'true';

        $parsed = [];
        $this->structureReview($parsed)->review($rows, $fields, 'tickets', 9, [], '', ['lists' => 'milestones']);

        $this->assertSame(['kind:new', 'kind:done'], [$parsed[1]['Status'], $parsed[2]['Status']]);
    }

    public function test_lists_are_found_whatever_the_case_of_the_type_heading(): void
    {
        [$rows, $fields] = $this->trelloBoard();
        // Rows an assistant passes, with its own heading case.
        $rows = array_map(function (array $row): array {
            $row['type'] = $row['Type'];
            unset($row['Type']);

            return $row;
        }, $rows);
        $fields = array_map(fn (array $match): array => $match['leantimeField'] === 'type' ? ['sourceField' => 'type', 'leantimeField' => 'type'] : $match, $fields);

        $parsed = [];
        $result = $this->structureReview($parsed)->review($rows, $fields, 'tickets', 9, [], '', ['lists' => 'milestones']);

        $this->assertSame(['Spring'], $result['structure']['lists']);
        $this->assertSame('milestone', $parsed[0][Connector::ROW_KIND] ?? null);
    }

    public function test_a_list_named_like_a_checklist_state_keeps_that_states_translation(): void
    {
        [$rows, $fields] = $this->trelloBoard('Complete');

        $parsed = [];
        $result = $this->structureReview($parsed)->review($rows, $fields, 'tickets', 9, [], '', ['lists' => 'milestones']);
        $this->assertSame([], $result['structure']['unusedStatuses'], 'the checklist item\'s "Complete" still needs it');

        [$rows] = $this->trelloBoard();
        $result = $this->structureReview($parsed)->review($rows, $fields, 'tickets', 9, [], '', ['lists' => 'milestones']);
        $this->assertSame(['Spring'], $result['structure']['unusedStatuses']);
    }

    public function test_as_statuses_cards_leave_the_milestone_an_earlier_import_made_of_their_list(): void
    {
        [$rows, $fields] = $this->trelloBoard();
        // An earlier import made list OLD-1 a milestone (60); see structureReview().
        foreach ($rows as &$row) {
            foreach (['Card ID', 'Parent'] as $column) {
                $row[$column] = $row[$column] === 'l-1' ? 'OLD-1' : $row[$column];
            }
        }
        unset($row);

        $parsed = [];
        $result = $this->structureReview($parsed)->review($rows, $fields, 'tickets', 9, [], '', ['lists' => 'statuses']);
        $this->assertSame(0, $result['structure']['leavingLists'], 'new rows leave nothing');

        // Card c-1 updates to-do 12 (the file's own Id column): only it is counted.
        $withId = array_map(fn (array $row): array => $row + ['Leantime Id' => $row['Card ID'] === 'c-1' ? '12' : ''], $rows);
        $parsed = [];
        $result = $this->structureReview($parsed)->review($withId, [...$fields, ['sourceField' => 'Leantime Id', 'leantimeField' => 'id']], 'tickets', 9, [], '', ['lists' => 'statuses']);
        $this->assertSame(1, $result['structure']['leavingLists'], 'Ready says so');
        $this->assertSame(['60', '60'], [$parsed[1][Connector::LEFT_MILESTONE], $parsed[2][Connector::LEFT_MILESTONE]]);
        $this->assertArrayNotHasKey(Connector::LEFT_MILESTONE, $parsed[3], 'a checklist item\'s parent is its card');

        $parsed = [];
        $this->structureReview($parsed)->review($rows, $fields, 'tickets', 9, [], '', ['lists' => 'milestones']);
        $this->assertArrayNotHasKey(Connector::LEFT_MILESTONE, $parsed[1], 'as milestones, they go into it');
    }

    public function test_lists_leantime_knows_are_statuses_without_asking(): void
    {
        [$rows, $fields] = $this->trelloBoard('Doing');

        $parsed = [];
        $result = $this->structureReview($parsed)->review($rows, $fields, 'tickets', 9, [], '');

        $this->assertSame([], $result['flags']);
        $this->assertSame([true, 'statuses'], [$result['structure']['listsKnown'], $result['structure']['listChoice']]);
        $this->assertSame(['Order seeds', 'Book the hall', 'Beans'], array_column($parsed, 'Name'));
        $this->assertArrayNotHasKey(Connector::MILESTONE_KEY, $parsed[1], 'rows keep their spreadsheet place without the list row');
        $this->assertSame('Doing', $parsed[1]['Status']);
    }

    public function test_epics_sub_tasks_and_their_parents_are_marked_for_the_import(): void
    {
        $jira = ['Summary' => 'x', 'Status' => 'To Do', 'Priority' => 'High', 'Assignee' => '', 'Reporter' => '', 'Created' => ''];
        $rows = [
            ['Issue key' => 'WEB-1', 'Issue Type' => 'Epic', 'Parent key' => ''] + $jira,
            ['Issue key' => 'WEB-2', 'Issue Type' => 'Story', 'Parent key' => 'WEB-1'] + $jira,
            ['Issue key' => 'WEB-3', 'Issue Type' => 'Sub-task', 'Parent key' => 'WEB-2'] + $jira,
            // Parents an earlier import made: a to-do and a milestone.
            ['Issue key' => 'WEB-4', 'Issue Type' => 'Sub-task', 'Parent key' => 'OLD-9'] + $jira,
            ['Issue key' => 'WEB-5', 'Issue Type' => 'Story', 'Parent key' => 'OLD-1'] + $jira,
            // A parent nobody knows, and a file that tries to say what a row is.
            ['Issue key' => 'WEB-6', 'Issue Type' => 'Sub-task', 'Parent key' => 'NONE-1', Connector::ROW_KIND => 'milestone'] + $jira,
        ];
        $fields = [['sourceField' => 'Summary', 'leantimeField' => 'headline'], ['sourceField' => 'Issue Type', 'leantimeField' => 'type']];

        $parsed = [];
        $result = $this->structureReview($parsed)->review($rows, $fields, 'tickets', 9, [], '');

        $this->assertSame(['text.import_epics_choose_one|1'], $result['flags'], 'nothing is chosen for the person');
        $this->assertSame(['epics' => 1, 'epicChoice' => '', 'inMilestones' => 1, 'subtasks' => 2, 'withoutParent' => 1, 'epicTypes' => ['epic'], 'subtaskTypes' => ['sub-task', 'subtask', 'sous-tâche', 'subtarea', 'unteraufgabe'], 'lists' => [], 'listsKnown' => false, 'listChoice' => '', 'inLists' => 0, 'leavingLists' => 0, 'newSprints' => [], 'newProjects' => [], 'unlinkedMilestones' => [], 'sprintChoice' => '', 'completed' => 0, 'completedChoice' => 'done', 'archived' => 0, 'unusedStatuses' => [], 'clearsParents' => false], $result['structure']);
        $this->assertArrayNotHasKey(Connector::ROW_KIND, $parsed[0], 'until chosen, the epic is a to-do');
        $this->assertSame(['subtask', 'WEB-2', 'subtask'], [$parsed[2][Connector::ROW_KIND], $parsed[2][Connector::PARENT_KEY], $parsed[2]['Issue Type']]);
        $this->assertSame(['subtask', '50'], [$parsed[3][Connector::ROW_KIND], $parsed[3][Connector::PARENT_ID]]);
        $this->assertSame('60', $parsed[4][Connector::MILESTONE_ID], 'into a milestone an earlier import made');
        $this->assertArrayNotHasKey(Connector::ROW_KIND, $parsed[5], 'no parent: a to-do; and a file can\'t say what a row is');

        $result = $this->structureReview($parsed)->review($rows, $fields, 'tickets', 9, [], '', ['epics' => 'milestones']);

        $this->assertSame([], $result['flags']);
        $this->assertSame(['milestone', 'milestone'], [$parsed[0][Connector::ROW_KIND], $parsed[0]['Issue Type']]);
        $this->assertSame('WEB-1', $parsed[1][Connector::MILESTONE_KEY], 'the story goes into its epic');
        $this->assertSame(2, $result['structure']['inMilestones']);
    }

    public function test_trello_checklist_items_become_subtasks_of_their_card(): void
    {
        $card = ['Description' => '', 'Status' => 'To Do', 'Assigned to' => '', 'Checklist' => ''];
        $rows = [
            ['Card ID' => 'c1', 'Type' => 'Card', 'Name' => 'Order seeds', 'Parent' => ''] + $card,
            ['Card ID' => 'i1', 'Type' => 'Checklist item', 'Name' => 'Beans', 'Parent' => 'c1'] + $card,
            // A card an earlier import of the board made.
            ['Card ID' => 'i2', 'Type' => 'Checklist item', 'Name' => 'Rake', 'Parent' => 'OLD-9'] + $card,
        ];
        $fields = [['sourceField' => 'Name', 'leantimeField' => 'headline'], ['sourceField' => 'Type', 'leantimeField' => 'type']];

        $parsed = [];
        $result = $this->structureReview($parsed)->review($rows, $fields, 'tickets', 9, [], '');

        $this->assertSame([], $result['flags'], 'a board has no epics to choose about');
        $this->assertSame(2, $result['structure']['subtasks']);
        $this->assertArrayNotHasKey(Connector::ROW_KIND, $parsed[0], 'the card is a to-do');
        $this->assertSame(['subtask', 'c1'], [$parsed[1][Connector::ROW_KIND], $parsed[1][Connector::PARENT_KEY]]);
        $this->assertSame(['subtask', '50'], [$parsed[2][Connector::ROW_KIND], $parsed[2][Connector::PARENT_ID]]);
    }

    public function test_an_epic_brought_in_as_a_milestone_again_is_matched_to_its_milestone(): void
    {
        $parsed = [];
        $lookups = [];
        $connector = $this->make(Connector::class, [
            'importedBefore' => function (string $source, array $refsByKey, array $milestoneKeys = []) use (&$lookups): array {
                $lookups[] = $milestoneKeys;

                return in_array('WEB-1', $milestoneKeys, true) ? ['WEB-1' => 60, 'WEB-2' => 12] : ['WEB-2' => 12];
            },
            'importedParents' => fn (): array => [],
            'parseValues' => function ($fields, $values) use (&$parsed): array {
                $parsed = $values;

                return [];
            },
            'reviewProblems' => fn (): array => ['cells' => [], 'general' => [], 'fixable' => []],
            'reviewedValues' => fn (): array => [],
            'newSprints' => fn (): array => [],
        ]);
        $review = new ImportReview(
            $connector,
            new Presets,
            $this->make(ReviewFixes::class, ['apply' => fn ($values) => $values, 'choices' => fn (): array => ['open' => [], 'applied' => []]]),
            $this->make(ReviewTable::class, ['build' => fn (): array => []]),
            $this->make(Integrations::class, ['getEntityFields' => fn (): array => []]),
            $this->make(Language::class, ['__' => fn (string $key): string => $key.'|%s']),
        );
        $jira = ['Summary' => 'x', 'Status' => 'To Do', 'Priority' => 'High', 'Assignee' => '', 'Reporter' => '', 'Created' => ''];
        $rows = [
            ['Issue key' => 'WEB-1', 'Issue Type' => 'Epic', 'Parent key' => ''] + $jira,
            ['Issue key' => 'WEB-2', 'Issue Type' => 'Story', 'Parent key' => 'WEB-1'] + $jira,
        ];
        $fields = [['sourceField' => 'Summary', 'leantimeField' => 'headline'], ['sourceField' => 'Issue Type', 'leantimeField' => 'type']];

        $result = $review->review($rows, $fields, 'tickets', 9, [], 'update', ['epics' => 'milestones']);

        $this->assertSame([['WEB-1']], $lookups, 'the epics that become milestones are matched to milestones');
        $this->assertSame(['WEB-1' => 60, 'WEB-2' => 12], $result['importedBefore']);
        $this->assertSame(1, $result['importedBeforeMilestones'], 'the Check step says what they are: 1 to-do and 1 milestone');
        $this->assertSame(['60', 'milestone'], [$parsed[0][Connector::IMPORTED_ID], $parsed[0][Connector::ROW_KIND]], 'the epic updates its milestone');
        $this->assertSame(['12', 'WEB-1'], [$parsed[1][Connector::IMPORTED_ID], $parsed[1][Connector::MILESTONE_KEY]]);
    }

    /**
     * A review whose parse step records the rows it gets.
     *
     * @param  array<int, array<string, mixed>>  $parsed  Filled with the rows the parse step gets.
     * @param  array<string, int>  $importedBefore  To-do ids an earlier import made, by the tool's key.
     */
    private function plainReview(array &$parsed, array $importedBefore = []): ImportReview
    {
        $connector = $this->make(Connector::class, [
            'importedBefore' => fn (): array => $importedBefore,
            'importedParents' => fn (): array => [],
            'parseValues' => function ($fields, $values) use (&$parsed): array {
                $parsed = $values;

                return [];
            },
            'reviewProblems' => fn (): array => ['cells' => [], 'general' => [], 'fixable' => []],
            'reviewedValues' => fn (): array => [],
            'newSprints' => fn (): array => [],
            'newProjects' => fn (): array => [],
        ]);

        return new ImportReview(
            $connector,
            new Presets,
            $this->make(ReviewFixes::class, ['apply' => fn ($values) => $values, 'choices' => fn (): array => ['open' => [], 'applied' => []]]),
            $this->make(ReviewTable::class, ['build' => fn (): array => []]),
            $this->make(Integrations::class, ['getEntityFields' => fn (): array => []]),
            $this->make(Language::class, ['__' => fn (string $key): string => $key.'|%s']),
        );
    }

    /** An Asana task row: its heading set, with the given cells. */
    private function asanaRow(string $id, string $name, string $parent = '', string $section = 'To do', string $completedAt = ''): array
    {
        return ['Task ID' => $id, 'Created At' => '2026-08-01', 'Completed At' => $completedAt, 'Last Modified' => '', 'Name' => $name, 'Section/Column' => $section,
            'Assignee' => '', 'Assignee Email' => '', 'Start Date' => '', 'Due Date' => '', 'Tags' => '', 'Notes' => '', 'Projects' => 'Garden', 'Parent task' => $parent];
    }

    public function test_an_asana_subtask_goes_under_the_task_its_parent_column_names(): void
    {
        $rows = [
            // A subtask's subtask, listed before its parent.
            $this->asanaRow('3', 'Pick a colour', 'Buy posts'),
            $this->asanaRow('1', 'Fix the fence'),
            $this->asanaRow('2', 'Buy posts', 'Fix the fence'),
            $this->asanaRow('4', 'Water', 'Plan party'),
            $this->asanaRow('5', 'Plan party'),
            $this->asanaRow('6', 'Plan party'),
            $this->asanaRow('7', 'Ask the council', 'Not in this file'),
            // Parents that go round in a circle.
            $this->asanaRow('8', 'Chicken', 'Egg'),
            $this->asanaRow('9', 'Egg', 'Chicken'),
        ];
        $fields = [['sourceField' => 'Name', 'leantimeField' => 'headline']];

        $parsed = [];
        $result = $this->plainReview($parsed)->review($rows, $fields, 'tickets', 9, [], '');

        $this->assertSame(['subtask', '1'], [$parsed[0][Connector::ROW_KIND], $parsed[0][Connector::PARENT_KEY]], 'a subtask\'s subtask goes under the top task, wherever it is in the file');
        $this->assertSame('todo', $parsed[1][Connector::ROW_KIND], 'a task without a parent is a to-do, also on an update');
        $this->assertSame(['subtask', '1'], [$parsed[2][Connector::ROW_KIND], $parsed[2][Connector::PARENT_KEY]]);
        $this->assertSame('todo', $parsed[3][Connector::ROW_KIND], 'two tasks with that name: neither is taken for the parent');
        $this->assertSame('todo', $parsed[6][Connector::ROW_KIND], 'a parent outside the file');
        $this->assertSame(['todo', 'todo'], [$parsed[7][Connector::ROW_KIND], $parsed[8][Connector::ROW_KIND]], 'parents in a circle: to-dos');
        $this->assertSame([2, 4], [$result['structure']['subtasks'], $result['structure']['withoutParent']], 'Ready says how many came in as to-dos');
    }

    public function test_the_review_says_when_an_update_clears_the_parents_of_to_dos(): void
    {
        $fields = [['sourceField' => 'Name', 'leantimeField' => 'headline']];
        $clears = function (array $rows, array $before, string $choice, array $fields): bool {
            $parsed = [];

            return $this->plainReview($parsed, $before)->review($rows, $fields, 'tickets', 9, [], $choice)['structure']['clearsParents'];
        };
        $fence = $this->asanaRow('1', 'Fix the fence');
        $posts = $this->asanaRow('2', 'Buy posts', 'Fix the fence');

        $this->assertTrue($clears([$fence, $posts], ['1' => 70, '2' => 71], 'update', $fields), 'the fence has no parent in the file');
        $this->assertFalse($clears([$fence, $posts], ['2' => 71], 'update', $fields), 'only the subtask is updated, and its parent is in the file');
        $this->assertFalse($clears([$fence, $posts], ['1' => 70, '2' => 71], 'new', $fields), 'nothing is updated');
        $this->assertFalse($clears([$fence, $posts], [], '', $fields), 'a first import');
        $this->assertTrue($clears([['Leantime ID' => '70'] + $fence], [], '', [...$fields, ['sourceField' => 'Leantime ID', 'leantimeField' => 'id']]), 'the file names the to-do itself');
    }

    public function test_asana_tasks_completed_come_in_as_done_unless_kept(): void
    {
        $rows = [
            $this->asanaRow('1', 'Fix the fence', section: 'Doing', completedAt: '2026-08-03'),
            $this->asanaRow('2', 'Plan party', section: 'Doing'),
        ];
        $fields = [['sourceField' => 'Name', 'leantimeField' => 'headline'], ['sourceField' => 'Section/Column', 'leantimeField' => 'status']];

        $parsed = [];
        $result = $this->plainReview($parsed)->review($rows, $fields, 'tickets', 9, [], '');
        $this->assertSame(['kind:done', 'Doing'], array_column($parsed, 'Section/Column'));
        $this->assertSame([1, 'done'], [$result['structure']['completed'], $result['structure']['completedChoice']]);

        $result = $this->plainReview($parsed)->review($rows, $fields, 'tickets', 9, [], '', ['completed' => 'keep']);
        $this->assertSame(['Doing', 'Doing'], array_column($parsed, 'Section/Column'));
        $this->assertSame([1, 'keep'], [$result['structure']['completed'], $result['structure']['completedChoice']], 'still counted, so Ready can say so');

        $result = $this->plainReview($parsed)->review($rows, [['sourceField' => 'Name', 'leantimeField' => 'headline']], 'tickets', 9, [], '');
        $this->assertSame(0, $result['structure']['completed'], 'no status imported: nothing to set');

        // "Skip for now" on a section both share: the completed row's status is set anyway.
        $skipped = [
            ['Task ID' => '1', 'Name' => 'Fix the fence', 'Completed At' => '2026-08-03', 'Section/Column' => 'kind:new', 'Assignee Email' => '', Connector::SKIPPED => 'Section/Column'.Connector::SKIPPED_SEPARATOR.'Assignee Email', Connector::SKIPPED_FROM => ['Section/Column' => 'Waiting', 'Assignee Email' => 'zed@example.com']],
            ['Task ID' => '2', 'Name' => 'Plan party', 'Completed At' => '', 'Section/Column' => 'kind:new', Connector::SKIPPED => 'Section/Column', Connector::SKIPPED_FROM => ['Section/Column' => 'Waiting']],
        ];
        $connector = $this->make(Connector::class, [
            'importedBefore' => fn (): array => [], 'importedParents' => fn (): array => [], 'newSprints' => fn (): array => [], 'newProjects' => fn (): array => [],
            'parseValues' => function ($fields, $values) use (&$parsed): array {
                $parsed = $values;

                return [];
            },
            'reviewProblems' => fn (): array => ['cells' => [], 'general' => [], 'fixable' => []],
            'reviewedValues' => fn (): array => [],
        ]);
        (new ImportReview($connector, new Presets, $this->make(ReviewFixes::class, ['apply' => fn (): array => $skipped, 'choices' => fn (): array => ['open' => [], 'applied' => []]]), $this->make(ReviewTable::class, ['build' => fn (): array => []]), $this->make(Integrations::class, ['getEntityFields' => fn (): array => []]), $this->make(Language::class, ['__' => fn (string $key): string => $key])))
            ->review([$this->asanaRow('1', 'Fix the fence', completedAt: '2026-08-03'), $this->asanaRow('2', 'Plan party')], $fields, 'tickets', 9, [], '');
        $this->assertSame(['kind:done', 'Assignee Email', ['Assignee Email' => 'zed@example.com']], [$parsed[0]['Section/Column'], $parsed[0][Connector::SKIPPED], $parsed[0][Connector::SKIPPED_FROM]], 'other skipped columns stay skipped');
        $this->assertSame(['kind:new', 'Section/Column'], [$parsed[1]['Section/Column'], $parsed[1][Connector::SKIPPED]], 'an open row keeps its skip');
    }

    public function test_a_clickup_subtask_goes_under_the_task_its_parent_id_names(): void
    {
        $row = fn (string $id, string $name, string $parent): array => ['Task ID' => $id, 'Task Name' => $name, 'Task Content' => 'null', 'Status' => 'to do', 'Date Created' => '1733143252375', 'Date Created Text' => '', 'Due Date' => '', 'Parent ID' => $parent, 'Assignees' => '[]', 'List Name' => 'Garden', 'Space Name' => 'Club'];
        $rows = [$row('a1', 'Fix the fence', 'null'), $row('a2', 'Buy posts', 'a1'), $row('a3', 'Water', 'gone9')];

        $parsed = [];
        $result = $this->plainReview($parsed)->review($rows, [['sourceField' => 'Task Name', 'leantimeField' => 'headline'], ['sourceField' => 'Date Created', 'leantimeField' => 'date']], 'tickets', 9, [], '');

        $this->assertSame('todo', $parsed[0][Connector::ROW_KIND], '"null" is no parent');
        $this->assertSame(['subtask', 'a1'], [$parsed[1][Connector::ROW_KIND], $parsed[1][Connector::PARENT_KEY]]);
        $this->assertSame('todo', $parsed[2][Connector::ROW_KIND], 'a parent outside the file');
        $this->assertSame(['', '2024-12-02T12:40:52Z'], [$parsed[0]['Task Content'], $parsed[0]['Date Created']]);
        $this->assertSame([1, 1], [$result['structure']['subtasks'], $result['structure']['withoutParent']]);
    }

    public function test_without_types_a_subtask_goes_under_the_top_task_also_one_an_earlier_import_made(): void
    {
        $tool = ['id' => 'tool', 'name' => 'Tool', 'key' => 'ID', 'entities' => ['tickets'], 'structure' => ['parent' => ['Parent'], 'subtaskWhenParent' => true]];
        $parsed = [];
        $connector = $this->make(Connector::class, [
            'importedBefore' => fn (): array => [],
            'importedParents' => fn (string $source, array $keys): array => array_intersect_key(['OLD-1' => ['id' => 70, 'milestone' => false]], array_flip($keys)),
            'parseValues' => function ($fields, $values) use (&$parsed): array {
                $parsed = $values;

                return [];
            },
            'reviewProblems' => fn (): array => ['cells' => [], 'general' => [], 'fixable' => []],
            'reviewedValues' => fn (): array => [],
            'newSprints' => fn (): array => [],
            'newProjects' => fn (): array => [],
        ]);
        $review = new ImportReview(
            $connector,
            $this->make(Presets::class, ['recognise' => fn (): array => $tool]),
            $this->make(ReviewFixes::class, ['apply' => fn ($values) => $values, 'choices' => fn (): array => ['open' => [], 'applied' => []]]),
            $this->make(ReviewTable::class, ['build' => fn (): array => []]),
            $this->make(Integrations::class, ['getEntityFields' => fn (): array => []]),
            $this->make(Language::class, ['__' => fn (string $key): string => $key]),
        );
        $rows = [
            // C's parent B is listed after it, and B's parent OLD-1 is a to-do an earlier import made.
            ['ID' => 'C', 'Title' => 'Pick a colour', 'Parent' => 'B'],
            ['ID' => 'B', 'Title' => 'Buy posts', 'Parent' => 'OLD-1'],
            // Parents that go round in a circle.
            ['ID' => 'X', 'Title' => 'Chicken', 'Parent' => 'Y'],
            ['ID' => 'Y', 'Title' => 'Egg', 'Parent' => 'X'],
        ];

        $result = $review->review($rows, [['sourceField' => 'Title', 'leantimeField' => 'headline']], 'tickets', 9, [], '');

        $this->assertSame(['subtask', '70'], [$parsed[0][Connector::ROW_KIND], $parsed[0][Connector::PARENT_ID]], 'under the top task, whatever the file order');
        $this->assertSame(['subtask', '70'], [$parsed[1][Connector::ROW_KIND], $parsed[1][Connector::PARENT_ID]]);
        $this->assertSame(['todo', 'todo'], [$parsed[2][Connector::ROW_KIND], $parsed[3][Connector::ROW_KIND]], 'a circle: to-dos');
        $this->assertSame([2, 2], [$result['structure']['subtasks'], $result['structure']['withoutParent']], 'Ready says the circle came in as to-dos');
    }

    public function test_a_blank_parent_name_is_no_parent_even_with_a_row_without_a_name(): void
    {
        $rows = [$this->asanaRow('1', ''), $this->asanaRow('2', 'Fix the fence'), $this->asanaRow('3', 'Buy posts', 'Fix the fence')];

        $parsed = [];
        $this->plainReview($parsed)->review($rows, [['sourceField' => 'Name', 'leantimeField' => 'headline']], 'tickets', 9, [], '');

        $this->assertSame(['todo', 'todo'], [$parsed[0][Connector::ROW_KIND], $parsed[1][Connector::ROW_KIND]], 'not subtasks of the row without a name');
        $this->assertSame(['subtask', '2'], [$parsed[2][Connector::ROW_KIND], $parsed[2][Connector::PARENT_KEY]]);
    }

    public function test_a_date_filled_in_on_the_check_step_does_not_make_a_task_completed(): void
    {
        $rows = [$this->asanaRow('1', 'Fix the fence', section: 'Doing'), $this->asanaRow('2', 'Plan party', section: 'Doing', completedAt: '2026-08-03')];
        $fields = [['sourceField' => 'Name', 'leantimeField' => 'headline'], ['sourceField' => 'Section/Column', 'leantimeField' => 'status'], ['sourceField' => 'Completed At', 'leantimeField' => 'dateToFinish']];
        $parsed = [];
        $connector = $this->make(Connector::class, [
            'importedBefore' => fn (): array => [], 'importedParents' => fn (): array => [], 'newSprints' => fn (): array => [], 'newProjects' => fn (): array => [],
            'parseValues' => function ($fields, $values) use (&$parsed): array {
                $parsed = $values;

                return [];
            },
            'reviewProblems' => fn (): array => ['cells' => [], 'general' => [], 'fixable' => []],
            'reviewedValues' => fn (): array => [],
        ]);
        // "Due Date for the to-dos without one" filled in under Customize: the empty Completed At cell gets a date.
        $fill = fn (array $values): array => array_map(fn (array $row): array => $row['Completed At'] === '' ? ['Completed At' => '2026-09-01'] + $row : $row, $values);
        $review = new ImportReview($connector, new Presets, $this->make(ReviewFixes::class, ['apply' => $fill, 'choices' => fn (): array => ['open' => [], 'applied' => []]]), $this->make(ReviewTable::class, ['build' => fn (): array => []]), $this->make(Integrations::class, ['getEntityFields' => fn (): array => []]), $this->make(Language::class, ['__' => fn (string $key): string => $key]));

        $result = $review->review($rows, $fields, 'tickets', 9, [], '');

        $this->assertSame(['Doing', 'kind:done'], array_column($parsed, 'Section/Column'), 'only the task completed in the file');
        $this->assertSame(1, $result['structure']['completed']);
    }

    public function test_the_review_says_when_the_rows_have_no_project_yet(): void
    {
        $general = [];
        $connector = $this->make(Connector::class, [
            'parseValues' => fn (): array => [],
            'reviewProblems' => function () use (&$general) {
                return ['cells' => [], 'general' => $general, 'fixable' => []];
            },
            'reviewedValues' => fn (): array => [],
            'importedParents' => fn (): array => [],
            'newSprints' => fn (): array => [],
            'newProjects' => fn (): array => [],
        ]);
        $review = new ImportReview(
            $connector,
            new Presets,
            $this->make(ReviewFixes::class, ['apply' => fn ($values) => $values, 'choices' => fn (): array => ['open' => [], 'applied' => []]]),
            $this->make(ReviewTable::class, ['build' => fn (): array => []]),
            $this->make(Integrations::class, ['getEntityFields' => fn (): array => []]),
            $this->make(Language::class, ['__' => fn (string $key): string => 'text of '.$key]),
        );
        $rows = [['Title' => 'Order seeds', 'Owner' => 'Sam Rivera']];
        $fields = [['sourceField' => 'Title', 'leantimeField' => 'headline']];

        $general = ['text of notification.import_choose_project'];
        $this->assertTrue($review->review($rows, $fields, 'tickets', null, [], '')['projectMissing']);

        $general = ['text of notification.import_required_missing'];
        $this->assertFalse($review->review($rows, $fields, 'tickets', 3, [], '')['projectMissing'], 'other problems are fixed in the file');
    }

    public function test_a_trello_csv_row_is_read_without_label_colours_and_remembered_as_trellos(): void
    {
        $parsed = [];
        $lookups = [];
        $connector = $this->make(Connector::class, [
            'importedBefore' => function (string $source) use (&$lookups): array {
                $lookups[] = $source;

                return [];
            },
            'parseValues' => function ($fields, $values) use (&$parsed): array {
                $parsed = [$fields, $values];

                return [];
            },
            'reviewProblems' => fn (): array => ['cells' => [], 'general' => [], 'fixable' => []],
            'reviewedValues' => fn (): array => [],
            'importedParents' => fn (): array => [],
            'newSprints' => fn (): array => [],
            'newProjects' => fn (): array => [],
        ]);
        $review = new ImportReview(
            $connector,
            new Presets,
            $this->make(ReviewFixes::class, ['apply' => fn ($values) => $values, 'choices' => fn (): array => ['open' => [], 'applied' => []]]),
            $this->make(ReviewTable::class, ['build' => fn (): array => []]),
            $this->make(Integrations::class, ['getEntityFields' => fn (): array => []]),
            $this->make(Language::class, ['__' => fn (string $key): string => $key]),
        );
        $row = ['Card ID' => '6650a1b2c3d4e5f600000001', 'Card Name' => 'Order seeds', 'Card URL' => '', 'Card Description' => '', 'Labels' => 'Spring (green), Urgent (red)', 'Members' => '', 'List Name' => 'Doing', 'Board Name' => 'Garden club'];

        $review->review([$row], [['sourceField' => 'Card Name', 'leantimeField' => 'headline'], ['sourceField' => 'Labels', 'leantimeField' => 'tags']], 'tickets', 1, [], '');

        [$fields, $values] = $parsed;
        $this->assertSame('Spring, Urgent', $values[0]['Labels']);
        $this->assertContains(['sourceField' => 'Card ID', 'leantimeField' => Connector::SOURCE_KEY.':trello'], $fields, 'the same source as the board JSON import');
        $this->assertSame(['trello'], $lookups);
    }

    public function test_the_check_starts_with_the_tools_translations_and_the_first_known_person(): void
    {
        $pick = [ReviewFixes::fixKey('Assignee', 'Ann, Bo') => ['column' => 'Assignee', 'from' => 'Ann, Bo', 'to' => 'ann@example.com']];
        $review = new ImportReview(
            $this->make(Connector::class),
            new Presets,
            $this->make(ReviewFixes::class, ['firstKnownPeople' => fn (string $entity): array => $entity === 'tickets' ? $pick : []]),
            $this->make(ReviewTable::class),
            $this->make(Integrations::class),
            $this->make(Language::class),
        );
        $fields = [['sourceField' => 'Priority', 'leantimeField' => 'priority'], ['sourceField' => 'Assignee', 'leantimeField' => 'editorId']];
        $rows = [['Priority' => 'Highest', 'Assignee' => 'Ann, Bo']];

        $choices = $review->startingChoices((new Presets)->all()['jira'], $fields, $rows, 'tickets');

        $this->assertSame([
            ReviewFixes::fixKey('Assignee', 'Ann, Bo') => ['column' => 'Assignee', 'from' => 'Ann, Bo', 'to' => 'ann@example.com'],
            ReviewFixes::fixKey('Priority', 'Highest') => ['column' => 'Priority', 'from' => 'Highest', 'to' => '1'],
        ], $choices);
        $this->assertSame($pick, $review->startingChoices(null, $fields, $rows, 'tickets'), 'without a tool, only the person');
    }

    public function test_monday_subitems_without_an_item_id_go_under_their_item_by_row(): void
    {
        $row = fn (string $sheetRow, string $name, string $parent = ''): array => ['Name' => $name, 'Subitems' => '', 'Person' => '', 'Status' => 'Done', 'Group' => 'Spring', 'Board' => 'Garden club', 'Parent item' => $parent, Connector::ROW_KEY => $sheetRow];
        $rows = [$row('6', 'Fix the fence'), $row('8', 'Buy posts', 'Fix the fence'), $row('10', 'Order seeds')];

        $parsed = [];
        $result = $this->plainReview($parsed)->review($rows, [['sourceField' => 'Name', 'leantimeField' => 'headline']], 'tickets', 9, [], '');

        $this->assertSame(['subtask', Connector::ROW_LINK.'6'], [$parsed[1][Connector::ROW_KIND], $parsed[1][Connector::PARENT_KEY]], 'linked by the item\'s sheet row');
        $this->assertSame(['todo', 'todo'], [$parsed[0][Connector::ROW_KIND], $parsed[2][Connector::ROW_KIND]]);
        $this->assertSame(1, $result['structure']['subtasks']);
    }

    public function test_a_monday_subitem_goes_under_the_nearest_item_above_with_its_name(): void
    {
        $row = fn (string $sheetRow, string $name, string $parent = ''): array => ['Name' => $name, 'Subitems' => '', 'Group' => 'G', 'Board' => 'B', 'Parent item' => $parent, Connector::ROW_KEY => $sheetRow];
        $rows = [$row('4', 'Kickoff'), $row('6', 'Book a room', 'Kickoff'), $row('9', 'Kickoff'), $row('11', 'Kickoff', 'Kickoff')];

        $parsed = [];
        $this->plainReview($parsed)->review($rows, [['sourceField' => 'Name', 'leantimeField' => 'headline']], 'tickets', 9, [], '');

        $this->assertSame(Connector::ROW_LINK.'4', $parsed[1][Connector::PARENT_KEY]);
        $this->assertSame(Connector::ROW_LINK.'9', $parsed[3][Connector::PARENT_KEY], 'the second Kickoff, not the first; a subitem named like its item too');
    }

    public function test_rows_that_share_a_sheet_row_are_not_linked_by_it(): void
    {
        // An assistant's rows, two numbered alike.
        $row = fn (string $sheetRow, string $name, string $parent = ''): array => ['Name' => $name, 'Subitems' => '', 'Group' => 'G', 'Board' => 'B', 'Parent item' => $parent, Connector::ROW_KEY => $sheetRow];
        $parsed = [];
        $this->plainReview($parsed)->review([$row('3', 'Fix the fence'), $row('3', 'Buy posts', 'Fix the fence')], [['sourceField' => 'Name', 'leantimeField' => 'headline']], 'tickets', 9, [], '');

        $this->assertArrayNotHasKey(Connector::ROW_KIND, $parsed[1], 'no subtask on a link that could name either row');
    }
}
