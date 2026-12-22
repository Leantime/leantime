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
class ImportReviewTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_only_the_review_says_which_to_do_a_row_updates(): void
    {
        $parsed = [];
        $lookups = [];
        $connector = $this->make(Connector::class, [
            'importedBefore' => function (string $source, array $refsByKey) use (&$lookups) {
                $lookups[] = [$source, $refsByKey];

                return ['WEB-1' => 12];
            },
            'parseValues' => function ($fields, $values) use (&$parsed) {
                $parsed = [$fields, $values];

                return [];
            },
            'reviewProblems' => fn () => ['cells' => [], 'general' => [], 'fixable' => []],
            'reviewedValues' => fn () => [],
        ]);
        $review = new ImportReview(
            $connector,
            new Presets,
            $this->make(ReviewFixes::class, ['apply' => fn ($values) => $values, 'choices' => fn () => ['open' => [], 'applied' => []]]),
            $this->make(ReviewTable::class, ['build' => fn () => []]),
            $this->make(Integrations::class, ['getEntityFields' => fn () => []]),
            $this->make(Language::class, ['__' => fn (string $key) => $key]),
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

    public function test_with_the_files_own_id_matched_the_key_still_goes_along_for_links_and_re_imports(): void
    {
        $parsed = [];
        $connector = $this->make(Connector::class, [
            'parseValues' => function ($fields) use (&$parsed) {
                $parsed = $fields;

                return [];
            },
            'reviewProblems' => fn () => ['cells' => [], 'general' => [], 'fixable' => []],
            'reviewedValues' => fn () => [],
            'importedParents' => fn () => [],
            'newSprints' => fn () => [],
        ]);
        $review = new ImportReview(
            $connector,
            new Presets,
            $this->make(ReviewFixes::class, ['apply' => fn ($values) => $values, 'choices' => fn () => ['open' => [], 'applied' => []]]),
            $this->make(ReviewTable::class, ['build' => fn () => []]),
            $this->make(Integrations::class, ['getEntityFields' => fn () => []]),
            $this->make(Language::class, ['__' => fn (string $key) => $key]),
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
     * A review whose parse step records the rows it gets, with nothing imported before.
     *
     * @param  array<int, array<string, mixed>>  $parsed  Filled with the rows the parse step gets.
     */
    private function structureReview(array &$parsed): ImportReview
    {
        $connector = $this->make(Connector::class, [
            'importedBefore' => fn () => [],
            'importedParents' => fn (string $source, array $keys) => array_intersect_key([
                'OLD-9' => ['id' => 50, 'milestone' => false],
                'OLD-1' => ['id' => 60, 'milestone' => true],
            ], array_flip($keys)),
            'parseValues' => function ($fields, $values) use (&$parsed) {
                $parsed = $values;

                return [];
            },
            'reviewProblems' => fn () => ['cells' => [], 'general' => [], 'fixable' => []],
            'reviewedValues' => fn () => [],
            'newSprints' => fn () => [],
        ]);

        return new ImportReview(
            $connector,
            new Presets,
            $this->make(ReviewFixes::class, ['apply' => fn ($values) => $values, 'choices' => fn () => ['open' => [], 'applied' => []]]),
            $this->make(ReviewTable::class, ['build' => fn () => []]),
            $this->make(Integrations::class, ['getEntityFields' => fn () => []]),
            $this->make(Language::class, ['__' => fn (string $key) => $key.'|%s']),
        );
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
        $this->assertSame(['epics' => 1, 'epicChoice' => '', 'inMilestones' => 1, 'subtasks' => 2, 'withoutParent' => 1, 'epicTypes' => ['epic'], 'subtaskTypes' => ['sub-task', 'subtask', 'sous-tâche', 'subtarea', 'unteraufgabe'], 'newSprints' => [], 'newProjects' => [], 'sprintChoice' => '', 'completed' => 0, 'completedChoice' => 'done'], $result['structure']);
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
            'importedBefore' => function (string $source, array $refsByKey, array $milestoneKeys = []) use (&$lookups) {
                $lookups[] = $milestoneKeys;

                return in_array('WEB-1', $milestoneKeys, true) ? ['WEB-1' => 60, 'WEB-2' => 12] : ['WEB-2' => 12];
            },
            'importedParents' => fn () => [],
            'parseValues' => function ($fields, $values) use (&$parsed) {
                $parsed = $values;

                return [];
            },
            'reviewProblems' => fn () => ['cells' => [], 'general' => [], 'fixable' => []],
            'reviewedValues' => fn () => [],
            'newSprints' => fn () => [],
        ]);
        $review = new ImportReview(
            $connector,
            new Presets,
            $this->make(ReviewFixes::class, ['apply' => fn ($values) => $values, 'choices' => fn () => ['open' => [], 'applied' => []]]),
            $this->make(ReviewTable::class, ['build' => fn () => []]),
            $this->make(Integrations::class, ['getEntityFields' => fn () => []]),
            $this->make(Language::class, ['__' => fn (string $key) => $key.'|%s']),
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
     * A review whose parse step records the rows it gets, with nothing imported before.
     *
     * @param  array<int, array<string, mixed>>  $parsed  Filled with the rows the parse step gets.
     */
    private function plainReview(array &$parsed): ImportReview
    {
        $connector = $this->make(Connector::class, [
            'importedBefore' => fn () => [],
            'importedParents' => fn () => [],
            'parseValues' => function ($fields, $values) use (&$parsed) {
                $parsed = $values;

                return [];
            },
            'reviewProblems' => fn () => ['cells' => [], 'general' => [], 'fixable' => []],
            'reviewedValues' => fn () => [],
            'newSprints' => fn () => [],
            'newProjects' => fn () => [],
        ]);

        return new ImportReview(
            $connector,
            new Presets,
            $this->make(ReviewFixes::class, ['apply' => fn ($values) => $values, 'choices' => fn () => ['open' => [], 'applied' => []]]),
            $this->make(ReviewTable::class, ['build' => fn () => []]),
            $this->make(Integrations::class, ['getEntityFields' => fn () => []]),
            $this->make(Language::class, ['__' => fn (string $key) => $key.'|%s']),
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
            'importedBefore' => fn () => [], 'importedParents' => fn () => [], 'newSprints' => fn () => [], 'newProjects' => fn () => [],
            'parseValues' => function ($fields, $values) use (&$parsed) {
                $parsed = $values;

                return [];
            },
            'reviewProblems' => fn () => ['cells' => [], 'general' => [], 'fixable' => []],
            'reviewedValues' => fn () => [],
        ]);
        (new ImportReview($connector, new Presets, $this->make(ReviewFixes::class, ['apply' => fn () => $skipped, 'choices' => fn () => ['open' => [], 'applied' => []]]), $this->make(ReviewTable::class, ['build' => fn () => []]), $this->make(Integrations::class, ['getEntityFields' => fn () => []]), $this->make(Language::class, ['__' => fn (string $key) => $key])))
            ->review([$this->asanaRow('1', 'Fix the fence', completedAt: '2026-08-03'), $this->asanaRow('2', 'Plan party')], $fields, 'tickets', 9, [], '');
        $this->assertSame(['kind:done', 'Assignee Email', ['Assignee Email' => 'zed@example.com']], [$parsed[0]['Section/Column'], $parsed[0][Connector::SKIPPED], $parsed[0][Connector::SKIPPED_FROM]], 'other skipped columns stay skipped');
        $this->assertSame(['kind:new', 'Section/Column'], [$parsed[1]['Section/Column'], $parsed[1][Connector::SKIPPED]], 'an open row keeps its skip');
    }

    public function test_a_clickup_subtask_goes_under_the_task_its_parent_id_names(): void
    {
        $row = fn (string $id, string $name, string $parent) => ['Task ID' => $id, 'Task Name' => $name, 'Task Content' => 'null', 'Status' => 'to do', 'Date Created' => '1733143252375', 'Date Created Text' => '', 'Due Date' => '', 'Parent ID' => $parent, 'Assignees' => '[]', 'List Name' => 'Garden', 'Space Name' => 'Club'];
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
            'importedBefore' => fn () => [],
            'importedParents' => fn (string $source, array $keys) => array_intersect_key(['OLD-1' => ['id' => 70, 'milestone' => false]], array_flip($keys)),
            'parseValues' => function ($fields, $values) use (&$parsed) {
                $parsed = $values;

                return [];
            },
            'reviewProblems' => fn () => ['cells' => [], 'general' => [], 'fixable' => []],
            'reviewedValues' => fn () => [],
            'newSprints' => fn () => [],
            'newProjects' => fn () => [],
        ]);
        $review = new ImportReview(
            $connector,
            $this->make(Presets::class, ['recognise' => fn () => $tool]),
            $this->make(ReviewFixes::class, ['apply' => fn ($values) => $values, 'choices' => fn () => ['open' => [], 'applied' => []]]),
            $this->make(ReviewTable::class, ['build' => fn () => []]),
            $this->make(Integrations::class, ['getEntityFields' => fn () => []]),
            $this->make(Language::class, ['__' => fn (string $key) => $key]),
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
            'importedBefore' => fn () => [], 'importedParents' => fn () => [], 'newSprints' => fn () => [], 'newProjects' => fn () => [],
            'parseValues' => function ($fields, $values) use (&$parsed) {
                $parsed = $values;

                return [];
            },
            'reviewProblems' => fn () => ['cells' => [], 'general' => [], 'fixable' => []],
            'reviewedValues' => fn () => [],
        ]);
        // "Due Date for the to-dos without one" filled in under Customize: the empty Completed At cell gets a date.
        $fill = fn (array $values) => array_map(fn (array $row) => $row['Completed At'] === '' ? ['Completed At' => '2026-09-01'] + $row : $row, $values);
        $review = new ImportReview($connector, new Presets, $this->make(ReviewFixes::class, ['apply' => $fill, 'choices' => fn () => ['open' => [], 'applied' => []]]), $this->make(ReviewTable::class, ['build' => fn () => []]), $this->make(Integrations::class, ['getEntityFields' => fn () => []]), $this->make(Language::class, ['__' => fn (string $key) => $key]));

        $result = $review->review($rows, $fields, 'tickets', 9, [], '');

        $this->assertSame(['Doing', 'kind:done'], array_column($parsed, 'Section/Column'), 'only the task completed in the file');
        $this->assertSame(1, $result['structure']['completed']);
    }

    public function test_the_review_says_when_the_rows_have_no_project_yet(): void
    {
        $general = [];
        $connector = $this->make(Connector::class, [
            'parseValues' => fn () => [],
            'reviewProblems' => function () use (&$general) {
                return ['cells' => [], 'general' => $general, 'fixable' => []];
            },
            'reviewedValues' => fn () => [],
            'importedParents' => fn () => [],
            'newSprints' => fn () => [],
            'newProjects' => fn () => [],
        ]);
        $review = new ImportReview(
            $connector,
            new Presets,
            $this->make(ReviewFixes::class, ['apply' => fn ($values) => $values, 'choices' => fn () => ['open' => [], 'applied' => []]]),
            $this->make(ReviewTable::class, ['build' => fn () => []]),
            $this->make(Integrations::class, ['getEntityFields' => fn () => []]),
            $this->make(Language::class, ['__' => fn (string $key) => 'text of '.$key]),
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
            'importedBefore' => function (string $source) use (&$lookups) {
                $lookups[] = $source;

                return [];
            },
            'parseValues' => function ($fields, $values) use (&$parsed) {
                $parsed = [$fields, $values];

                return [];
            },
            'reviewProblems' => fn () => ['cells' => [], 'general' => [], 'fixable' => []],
            'reviewedValues' => fn () => [],
            'importedParents' => fn () => [],
            'newSprints' => fn () => [],
            'newProjects' => fn () => [],
        ]);
        $review = new ImportReview(
            $connector,
            new Presets,
            $this->make(ReviewFixes::class, ['apply' => fn ($values) => $values, 'choices' => fn () => ['open' => [], 'applied' => []]]),
            $this->make(ReviewTable::class, ['build' => fn () => []]),
            $this->make(Integrations::class, ['getEntityFields' => fn () => []]),
            $this->make(Language::class, ['__' => fn (string $key) => $key]),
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
            $this->make(ReviewFixes::class, ['firstKnownPeople' => fn (string $entity) => $entity === 'tickets' ? $pick : []]),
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
        $row = fn (string $sheetRow, string $name, string $parent = '') => ['Name' => $name, 'Subitems' => '', 'Person' => '', 'Status' => 'Done', 'Group' => 'Spring', 'Board' => 'Garden club', 'Parent item' => $parent, Connector::ROW_KEY => $sheetRow];
        $rows = [$row('6', 'Fix the fence'), $row('8', 'Buy posts', 'Fix the fence'), $row('10', 'Order seeds')];

        $parsed = [];
        $result = $this->plainReview($parsed)->review($rows, [['sourceField' => 'Name', 'leantimeField' => 'headline']], 'tickets', 9, [], '');

        $this->assertSame(['subtask', Connector::ROW_LINK.'6'], [$parsed[1][Connector::ROW_KIND], $parsed[1][Connector::PARENT_KEY]], 'linked by the item\'s sheet row');
        $this->assertSame(['todo', 'todo'], [$parsed[0][Connector::ROW_KIND], $parsed[2][Connector::ROW_KIND]]);
        $this->assertSame(1, $result['structure']['subtasks']);
    }

    public function test_a_monday_subitem_goes_under_the_nearest_item_above_with_its_name(): void
    {
        $row = fn (string $sheetRow, string $name, string $parent = '') => ['Name' => $name, 'Subitems' => '', 'Group' => 'G', 'Board' => 'B', 'Parent item' => $parent, Connector::ROW_KEY => $sheetRow];
        $rows = [$row('4', 'Kickoff'), $row('6', 'Book a room', 'Kickoff'), $row('9', 'Kickoff'), $row('11', 'Kickoff', 'Kickoff')];

        $parsed = [];
        $this->plainReview($parsed)->review($rows, [['sourceField' => 'Name', 'leantimeField' => 'headline']], 'tickets', 9, [], '');

        $this->assertSame(Connector::ROW_LINK.'4', $parsed[1][Connector::PARENT_KEY]);
        $this->assertSame(Connector::ROW_LINK.'9', $parsed[3][Connector::PARENT_KEY], 'the second Kickoff, not the first; a subitem named like its item too');
    }

    public function test_rows_that_share_a_sheet_row_are_not_linked_by_it(): void
    {
        // An assistant's rows, two numbered alike.
        $row = fn (string $sheetRow, string $name, string $parent = '') => ['Name' => $name, 'Subitems' => '', 'Group' => 'G', 'Board' => 'B', 'Parent item' => $parent, Connector::ROW_KEY => $sheetRow];
        $parsed = [];
        $this->plainReview($parsed)->review([$row('3', 'Fix the fence'), $row('3', 'Buy posts', 'Fix the fence')], [['sourceField' => 'Name', 'leantimeField' => 'headline']], 'tickets', 9, [], '');

        $this->assertArrayNotHasKey(Connector::ROW_KIND, $parsed[1], 'no subtask on a link that could name either row');
    }

    public function test_a_notion_sub_item_goes_under_its_parent_item(): void
    {
        $row = fn (string $sheetRow, string $name, string $parent = '') => ['Deliverable' => $name, 'Date' => '', 'Parent item' => $parent, 'Status' => 'Not started', 'Sub-item' => '', Connector::ROW_KEY => $sheetRow];
        $rows = [$row('2', 'Hi-fi Designs'), $row('3', 'Hero image', 'Hi-fi Designs (https://www.notion.so/Hi-fi-Designs-2e7fcd76228080fe85bbed4b9567ad1f?pvs=21)')];

        $parsed = [];
        $this->plainReview($parsed)->review($rows, [['sourceField' => 'Deliverable', 'leantimeField' => 'headline']], 'tickets', 9, [], '');

        $this->assertSame(['subtask', Connector::ROW_LINK.'2'], [$parsed[1][Connector::ROW_KIND], $parsed[1][Connector::PARENT_KEY]], 'by its title, without the link; no key column: by sheet row');
    }
}
