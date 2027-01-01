<?php

namespace Unit\app\Domain\Connector\Services;

use Leantime\Core\Language;
use Leantime\Domain\Connector\Services\ReviewTable;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Users\Services\Users;
use Unit\TestCase;

/**
 * The check step's table: values as they will be saved, where they came from, problems per cell.
 */
final class ReviewTableTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private function table(): ReviewTable
    {
        $texts = [
            'text.import_note_in_file' => '%s in your file',
            'text.import_value_hours' => '%s h',
            'text.import_value_update' => 'Updates #%s',
            'text.import_note_created_future' => '%s in your file is in the future, so today',
            'text.import_note_created_before_1970' => '%s in your file is before 1970, so today',
            'text.import_value_keeps' => 'Stays as it is',
        ];

        return new ReviewTable(
            $this->make(Users::class, ['getAll' => fn (): array => [
                ['id' => 2, 'firstname' => 'Ben', 'lastname' => 'Ortiz'],
                ['id' => 3, 'firstname' => 'Chloe', 'lastname' => 'Nguyen'],
            ]]),
            $this->make(Tickets::class, [
                'getPriorityLabels' => fn (): array => ['1' => 'Critical', '2' => 'High', '3' => 'Medium', '4' => 'Low', '5' => 'Lowest'],
                'getStatusLabels' => fn (): array => [3 => ['name' => 'New'], 4 => ['name' => 'In Progress']],
            ]),
            $this->make(Projects::class, ['getProject' => fn (int $id): array => ['id' => $id, 'name' => 'Website']]),
            $this->make(Language::class, ['__' => fn (string $key): string => $texts[$key] ?? $key]),
        );
    }

    public function test_values_are_shown_as_they_will_be_saved_with_the_file_value_when_it_differs(): void
    {
        $fields = [
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Owner', 'leantimeField' => 'editorId'],
            ['sourceField' => 'Priority', 'leantimeField' => 'priority'],
            ['sourceField' => 'Hours', 'leantimeField' => 'planHours'],
            ['sourceField' => 'State', 'leantimeField' => 'status'],
        ];
        $raw = [
            ['Title' => 'One', 'Owner' => 'Ben Ortiz', 'Priority' => 'High', 'Hours' => '1,5', 'State' => 'in progress', '__sheetRow' => 2],
            ['Title' => 'Two', 'Owner' => 'chloe@example.com', 'Priority' => '3', 'Hours' => '2', 'State' => 'Waiting', '__sheetRow' => 3],
            ['Title' => 'Three', 'Owner' => '', 'Priority' => '', 'Hours' => '', 'State' => '', '__sheetRow' => 4],
        ];
        $reviewed = [
            ['Title' => 'One', 'Owner' => 'Ben Ortiz', 'Priority' => '2', 'Hours' => '1.5', 'State' => 'in progress', 'editorId' => 2, 'projectId' => 9, 'status' => 4],
            ['Title' => 'Two', 'Owner' => 'chloe@example.com', 'Priority' => '3', 'Hours' => '2', 'State' => 'Waiting', 'editorId' => 3, 'projectId' => 9, 'status' => null],
            ['Title' => 'Three', 'Owner' => '', 'Priority' => '', 'Hours' => '', 'State' => '', 'editorId' => '', 'projectId' => 9],
        ];
        $leantimeFields = ['headline' => ['name' => 'Title'], 'editorId' => ['name' => 'Assigned To'], 'priority' => ['name' => 'Priority'], 'planHours' => ['name' => 'Planned Hours'], 'status' => ['name' => 'Status'], 'projectName' => ['name' => 'Project'], 'type' => ['name' => 'Type']];

        $table = $this->table()->build('tickets', $fields, $raw, $reviewed, ['cells' => [], 'general' => []], $leantimeFields);

        [$one, $two, $three] = array_map(fn (array $row) => $row['cells'], $table['rows']);

        // The person found by name needs no note; found by email, the email is the note.
        $this->assertSame(['Ben Ortiz', null, 2], [$one[1]['value'], $one[1]['note'], $one[1]['userId']]);
        $this->assertSame(['Chloe Nguyen', 'chloe@example.com in your file'], [$two[1]['value'], $two[1]['note']]);
        $this->assertSame('text.import_value_unassigned', $three[1]['value']);
        $this->assertTrue($three[1]['muted']);

        $this->assertSame(['High', null], [$one[2]['value'], $one[2]['note']]);
        $this->assertSame(['Medium', '3 in your file'], [$two[2]['value'], $two[2]['note']]);
        $this->assertSame(['1.5 h', '1,5 in your file'], [$one[3]['value'], $one[3]['note']]);
        $this->assertSame(['In Progress', null], [$one[4]['value'], $one[4]['note']]);
        $this->assertSame('text.import_note_status_start', $two[4]['note'], 'an unknown status says what happens instead');

        $this->assertSame(['new' => 3, 'updates' => 0, 'newMilestones' => 0, 'milestoneUpdates' => 0, 'assigned' => 2, 'unassigned' => 1], $table['counts']);
        $this->assertSame(['Website'], $table['projects']);
        // No Project or Type column in the file: each gets a column saying where its values come from.
        $added = array_values(array_filter($table['columns'], fn (array $column): bool => $column['notInFile'] !== null));
        $this->assertSame(['projectName', 'type'], array_column($added, 'field'));
        $this->assertSame('text.import_column_default_project', $added[0]['notInFile']);
        $this->assertSame(['Website', true], [$one[5]['value'], $one[5]['muted']]);
        $this->assertSame('Task', $one[6]['value']);
    }

    public function test_any_id_is_shown_as_an_update_and_only_a_blank_one_as_new(): void
    {
        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
        ];
        // The import updates the item an Id names or fails the row ("Id not found"); a mistyped
        // Id never adds a new item, so the check table doesn't say it will.
        $raw = [
            ['ID' => '12', 'Title' => 'A', '__sheetRow' => 2],
            ['ID' => '#12', 'Title' => 'B', '__sheetRow' => 3],
            ['ID' => '', 'Title' => 'C', '__sheetRow' => 4],
        ];

        $table = $this->table()->build('tickets', $fields, $raw, $raw, ['cells' => [], 'general' => []], ['id' => ['name' => 'Id'], 'headline' => ['name' => 'Title']]);

        $this->assertSame(['Updates #12', 'Updates ##12', 'text.import_value_new'], array_map(fn (array $row) => $row['cells'][0]['value'], $table['rows']));
        $this->assertSame([2, 1], [$table['counts']['updates'], $table['counts']['new']]);
    }

    public function test_an_update_without_a_project_shows_its_status_in_the_project_its_to_do_is_in(): void
    {
        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'State', 'leantimeField' => 'status'],
        ];
        $raw = [['ID' => '12', 'State' => 'in progress', '__sheetRow' => 2]];
        // No Project column: the check step noted the project to-do 12 is in.
        $reviewed = [['ID' => '12', 'State' => 'in progress', 'status' => 4, \Leantime\Domain\Connector\Services\Connector::STORED_PROJECT => 9]];

        $table = $this->table()->build('tickets', $fields, $raw, $reviewed, ['cells' => [], 'general' => []], ['id' => ['name' => 'Id'], 'status' => ['name' => 'Status']]);

        $this->assertSame('In Progress', $table['rows'][0]['cells'][1]['value'] ?? null, 'the status it will get, not "not a status of this project"');
    }

    public function test_a_new_status_shows_by_its_name_with_a_note(): void
    {
        $fields = [['sourceField' => 'State', 'leantimeField' => 'status']];
        $raw = [['State' => 'Waiting on council', '__sheetRow' => 2]];
        $chosen = \Leantime\Domain\Connector\Services\Connector::NEW_STATUS.'inprogress:Waiting on council';
        $reviewed = [['State' => $chosen, 'status' => null, 'projectId' => 9, \Leantime\Domain\Connector\Services\Connector::NEW_STATUS_CHOSEN => $chosen]];

        $cell = $this->table()->build('tickets', $fields, $raw, $reviewed, ['cells' => [], 'general' => []], ['status' => ['name' => 'Status']])['rows'][0]['cells'][0];

        $this->assertSame(['Waiting on council', 'text.import_note_status_new'], [$cell['value'] ?? null, $cell['note'] ?? null], 'not "New to-dos get its starting status"');
    }

    public function test_an_empty_type_is_a_task_for_a_new_row_and_kept_on_an_update(): void
    {
        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Type', 'leantimeField' => 'type'],
        ];
        $raw = [
            ['ID' => '12', 'Type' => '', '__sheetRow' => 2],
            ['ID' => '', 'Type' => '', '__sheetRow' => 3],
        ];

        $table = $this->table()->build('tickets', $fields, $raw, $raw, ['cells' => [], 'general' => []], ['id' => ['name' => 'Id'], 'type' => ['name' => 'Type']]);

        $this->assertSame(['Stays as it is', 'Task'], array_map(fn (array $row) => $row['cells'][1]['value'], $table['rows']), 'an existing story stays a story');
    }

    public function test_created_on_is_shown_as_it_is_saved(): void
    {
        $fields = [
            ['sourceField' => 'ID', 'leantimeField' => 'id'],
            ['sourceField' => 'Title', 'leantimeField' => 'headline'],
            ['sourceField' => 'Created', 'leantimeField' => 'date'],
        ];
        $future = dtHelper()->userNow()->addYear()->format('Y-m-d');
        $raw = [
            ['ID' => '', 'Title' => 'Past', 'Created' => '2025-03-04', '__sheetRow' => 2],
            ['ID' => '', 'Title' => 'Future', 'Created' => $future, '__sheetRow' => 3],
            ['ID' => '12', 'Title' => 'Update', 'Created' => '2025-03-04', '__sheetRow' => 4],
            ['ID' => '', 'Title' => 'Old', 'Created' => '1968-01-01 09:30:00', '__sheetRow' => 5],
        ];
        $reviewed = array_map(fn (array $row): array => $row + ['projectId' => 9], $raw);

        $table = $this->table()->build('tickets', $fields, $raw, $reviewed, ['cells' => [], 'general' => []], ['id' => ['name' => 'Id'], 'headline' => ['name' => 'Title'], 'date' => ['name' => 'Created On']]);
        [$past, $later, $update, $old] = array_map(fn (array $row) => $row['cells'][2], $table['rows']);

        $this->assertSame(dtHelper()->parseUserDateTime('2025-03-04')->formatDateForUser(), $past['value']);
        $this->assertSame([dtHelper()->userNow()->formatDateForUser(), $future.' in your file is in the future, so today'], [$later['value'], $later['note']], 'a to-do is not created in the future: it gets today');
        $this->assertSame(['Stays as it is', '2025-03-04 in your file', true], [$update['value'], $update['note'], $update['muted']], 'an update keeps its own creation date');
        $this->assertSame([dtHelper()->userNow()->formatDateForUser(), '1968-01-01 09:30:00 in your file is before 1970, so today'], [$old['value'], $old['note']], 'a to-do is not created before 1970: it gets today');
    }

    public function test_with_problems_only_the_rows_that_need_a_fix_are_shown_with_the_file_value(): void
    {
        $fields = [['sourceField' => 'Title', 'leantimeField' => 'headline'], ['sourceField' => 'Priority', 'leantimeField' => 'priority']];
        $raw = [
            ['Title' => 'Fine', 'Priority' => 'Low', '__sheetRow' => 2],
            ['Title' => 'Broken', 'Priority' => 'Urgent', '__sheetRow' => 3],
        ];
        $problems = ['cells' => [3 => ['Priority' => ['Not a priority.']]], 'general' => []];

        $table = $this->table()->build('tickets', $fields, $raw, $raw, $problems, ['headline' => ['name' => 'Title'], 'priority' => ['name' => 'Priority']]);

        $this->assertSame([3], array_column($table['rows'], 'row'));
        $this->assertSame(1, $table['hiddenRows']);
        $this->assertSame(['Urgent', ['Not a priority.']], [$table['rows'][0]['cells'][1]['value'], $table['rows'][0]['cells'][1]['problems']]);
    }

    public function test_a_long_file_formats_only_the_rows_it_shows_and_counts_the_rest(): void
    {
        $fields = [['sourceField' => 'Title', 'leantimeField' => 'headline'], ['sourceField' => 'Priority', 'leantimeField' => 'priority']];
        $raw = [];
        $cells = [];
        for ($i = 0; $i < 300; $i++) {
            $broken = $i % 3 !== 0; // 200 rows that need a fix, 100 fine ones
            $raw[] = ['Title' => 'Row '.$i, 'Priority' => $broken ? 'Urgent' : 'Low', '__sheetRow' => $i + 2];
            if ($broken) {
                $cells[$i + 2] = ['Priority' => ['Not a priority.']];
            }
        }
        $problems = ['cells' => $cells, 'general' => []];

        $table = $this->table()->build('tickets', $fields, $raw, $raw, $problems, ['headline' => ['name' => 'Title'], 'priority' => ['name' => 'Priority']]);

        $this->assertSame(200, $table['problemRows']);
        $this->assertCount(ReviewTable::PROBLEM_ROWS_SHOWN, $table['rows'], 'at most 200 rows that need a fix');
        $this->assertSame(0, $table['hiddenProblemRows']);
        $this->assertSame(100, $table['hiddenRows'], 'the fine rows are counted, not shown');
        $this->assertSame(300, $table['total']);

        // 50 more broken rows: the table still shows 200 and says how many more need a fix.
        for ($i = 300; $i < 350; $i++) {
            $raw[] = ['Title' => 'Row '.$i, 'Priority' => 'Urgent', '__sheetRow' => $i + 2];
            $problems['cells'][$i + 2] = ['Priority' => ['Not a priority.']];
        }
        $table = $this->table()->build('tickets', $fields, $raw, $raw, $problems, ['headline' => ['name' => 'Title'], 'priority' => ['name' => 'Priority']]);
        $this->assertCount(200, $table['rows']);
        $this->assertSame(50, $table['hiddenProblemRows']);
        $this->assertSame(150, $table['hiddenRows']);
    }

    public function test_a_problem_after_a_choice_shows_the_chosen_value_with_the_file_value_under_it(): void
    {
        $fields = [['sourceField' => 'Title', 'leantimeField' => 'headline'], ['sourceField' => 'Owner', 'leantimeField' => 'editorId']];
        $raw = [['Title' => 'One', 'Owner' => 'Zed Nobody', '__sheetRow' => 2]];
        // "Zed Nobody" was changed to Dev on the check step, and Dev isn't on the team.
        $reviewed = [['Title' => 'One', 'Owner' => 'dev@example.com', 'projectId' => 9]];
        $problems = ['cells' => [2 => ['Owner' => ['Not on the team.']]], 'general' => []];

        $table = $this->table()->build('tickets', $fields, $raw, $reviewed, $problems, ['headline' => ['name' => 'Title'], 'editorId' => ['name' => 'Assigned To']]);
        $cell = $table['rows'][0]['cells'][1];

        $this->assertSame('dev@example.com', $cell['value']);
        $this->assertNotNull($cell['note'], 'the file value is shown under the chosen one');
        $this->assertStringContainsString('Zed Nobody', (string) $cell['note']);
        $this->assertSame(['Not on the team.'], $cell['problems']);
    }
}
