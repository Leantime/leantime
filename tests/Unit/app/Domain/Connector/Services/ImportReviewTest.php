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
     * A review whose parse step records the rows it gets, with parents an earlier import made.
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
        $this->assertSame(['epics' => 1, 'epicChoice' => '', 'inMilestones' => 1, 'subtasks' => 2, 'withoutParent' => 1, 'epicTypes' => ['epic'], 'subtaskTypes' => ['sub-task', 'subtask', 'sous-tâche', 'subtarea', 'unteraufgabe'], 'newSprints' => [], 'newProjects' => [], 'sprintChoice' => ''], $result['structure']);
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
}
