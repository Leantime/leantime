<?php

namespace Unit\app\Domain\Connector\Services;

use Leantime\Core\Language;
use Leantime\Domain\Connector\Services\Connector;
use Leantime\Domain\Connector\Services\ImportPreview;
use Leantime\Domain\Connector\Services\ReviewTable;
use Leantime\Domain\Tickets\Services\Tickets;
use Unit\TestCase;

/**
 * The previews the check step's "Ready to import" lines open on: milestones with their to-dos,
 * new sprints with theirs, and the first to-dos with status, person, effort and parent.
 */
final class ImportPreviewTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /**
     * @param  array<string, mixed>  $connector  Connector methods to stub besides the defaults.
     */
    private function preview(array $connector = []): ImportPreview
    {
        return new ImportPreview(
            $this->make(Tickets::class, [
                'getStatusLabels' => fn ($projectId = null): array => [3 => ['name' => 'New', 'class' => 'label-info', 'statusType' => 'NEW'], 0 => ['name' => 'Done', 'class' => 'label-success', 'statusType' => 'DONE']],
                'getEffortLabels' => fn (): array => ['1' => 'XS', '3' => 'M'],
                'getDefaultStatusLabels' => fn (): array => [3 => ['name' => 'New', 'class' => 'label-info']],
            ]),
            $this->make(ReviewTable::class, ['personName' => fn (int $id): string => [7 => 'Sam Rivera'][$id] ?? (string) $id]),
            // The importer's own milestone dates: its due date, else its to-dos' latest.
            $this->make(Connector::class, [...['milestoneDueDate' => fn (array $fields, array $rows, array $row): string => '2026-12-18 00:00:00', 'projectsOfItems' => fn (array $ids): array => [], 'storedStatuses' => fn (array $ids): array => []], ...$connector]),
            $this->make(Language::class, ['__' => fn (string $key): string => $key]),
        );
    }

    /**
     * A Jira-like review: epic WEB-1 (a milestone), story WEB-2 in it with sub-task WEB-3, and
     * task WEB-4 in a new sprint.
     *
     * @return array<string, mixed>
     */
    private function review(): array
    {
        $values = [
            ['Key' => 'WEB-1', 'Summary' => 'Checkout', 'Due' => '18/Dec/26', 'Points' => '', Connector::ROW_KEY => 2, Connector::ROW_KIND => 'milestone'],
            ['Key' => 'WEB-2', 'Summary' => 'Payment form', 'Due' => '', 'Points' => '3', Connector::ROW_KEY => 3, Connector::MILESTONE_KEY => 'WEB-1'],
            ['Key' => 'WEB-3', 'Summary' => 'Card validation', 'Due' => '', 'Points' => '', Connector::ROW_KEY => 4, Connector::ROW_KIND => 'subtask', Connector::PARENT_KEY => 'WEB-2'],
            ['Key' => 'WEB-4', 'Summary' => 'Privacy page', 'Due' => '', 'Points' => '1', Connector::ROW_KEY => 5],
        ];
        $reviewed = $values;
        $reviewed[0]['Due'] = '2026-12-18 00:00:00';
        $reviewed[0] += ['projectId' => 9];
        $reviewed[1] += ['projectId' => 9, 'status' => 3];
        $reviewed[2] += ['projectId' => 9, 'status' => 3];
        $reviewed[3] += ['projectId' => 9, 'status' => 0, Connector::NEW_SPRINT => 'Sprint 2'];

        return [
            'values' => $values,
            'reviewedValues' => $reviewed,
            'parseFields' => [['sourceField' => 'Key', 'leantimeField' => Connector::SOURCE_KEY.':jira']],
            'table' => [
                'columns' => [
                    ['source' => 'Summary', 'field' => 'headline'],
                    ['source' => 'Assignee', 'field' => 'editorId'],
                    ['source' => 'Points', 'field' => 'storypoints'],
                    ['source' => 'Due', 'field' => 'dateToFinish'],
                ],
                'rows' => [
                    ['row' => 3, 'cells' => [['value' => 'Payment form'], ['value' => 'Ben Ortiz'], ['value' => '3'], ['value' => '']]],
                    ['row' => 4, 'cells' => [['value' => 'Card validation'], ['value' => 'Chloe Nguyen'], ['value' => ''], ['value' => '']]],
                ],
            ],
            'structure' => ['newSprints' => [['name' => 'Sprint 2', 'projectId' => 9, 'project' => 'Website', 'start' => '2026-11-21', 'end' => '2026-12-10', 'rows' => 1]]],
        ];
    }

    public function test_milestones_list_their_to_dos_and_a_subtask_names_its_parent(): void
    {
        $preview = $this->preview()->build($this->review());

        $this->assertSame(3, $preview['todoCount'], 'the epic is a milestone, not a to-do');
        $this->assertSame(1, $preview['subtaskCount']);
        $this->assertSame('Checkout', $preview['milestones'][0]['title']);
        $this->assertSame('2026-12-18 00:00:00', $preview['milestones'][0]['due'], 'the due date the import will save');
        $this->assertSame(['Payment form'], array_column($preview['milestones'][0]['todos'], 'title'));
        $this->assertSame(1, $preview['milestones'][0]['todoCount']);

        [$payment, $card] = $preview['todos'];
        $this->assertSame(['New', 'label-info', 'Ben Ortiz', 'M', false], [$payment['status'], $payment['statusClass'], $payment['person'], $payment['effort'], $payment['subtask']]);
        $this->assertSame([true, 'Payment form', 'Chloe Nguyen'], [$card['subtask'], $card['parent'], $card['person']]);
    }

    public function test_links_stay_within_a_project_and_earlier_parents_and_defaults_are_named(): void
    {
        $preview = new ImportPreview(
            $this->make(Tickets::class, [
                'getStatusLabels' => fn ($projectId = null): array => [3 => ['name' => 'New', 'class' => 'label-info', 'statusType' => 'NEW'], 0 => ['name' => 'Done', 'class' => 'label-success', 'statusType' => 'DONE']],
                'getEffortLabels' => fn (): array => [],
                // A parent an earlier import made: #50 in project 9.
                'getTicket' => function ($id): false|\Leantime\Domain\Tickets\Models\Tickets {
                    // #50, a story an earlier import made, in project 9.
                    $stored = [50 => ['Old story', 9]][(int) $id] ?? null;
                    if ($stored === null) {
                        return false;
                    }
                    $ticket = new \Leantime\Domain\Tickets\Models\Tickets;
                    [$ticket->headline, $ticket->projectId] = $stored;

                    return $ticket;
                },
            ]),
            $this->make(ReviewTable::class, ['personName' => fn (int $id): string => (string) $id]),
            $this->make(Connector::class, [
                'milestoneDueDate' => fn (): string => '',
                // #60, an epic's milestone an earlier import made, in project 10: one batch lookup.
                'projectsOfItems' => fn (array $ids): array => array_intersect_key([60 => 10], array_flip(array_map(intval(...), $ids))),
            ]),
            $this->make(Language::class, ['__' => fn (string $key): string => $key]),
        );
        $values = [
            ['Key' => 'WEB-1', 'Summary' => 'Checkout', Connector::ROW_KEY => 2, Connector::ROW_KIND => 'milestone'],
            // In the epic, but in another project: not shown in it (the import doesn't link it).
            ['Key' => 'WEB-2', 'Summary' => 'Elsewhere', Connector::ROW_KEY => 3, Connector::MILESTONE_KEY => 'WEB-1'],
            // A sub-task of a to-do an earlier import made, and no status: the project's NEW one.
            ['Key' => 'WEB-3', 'Summary' => 'Fix', Connector::ROW_KEY => 4, Connector::ROW_KIND => 'subtask', Connector::PARENT_ID => '50'],
            // In an epic an earlier import made, whose milestone is in project 10: left out too.
            ['Key' => 'WEB-4', 'Summary' => 'Receipts', Connector::ROW_KEY => 5, Connector::MILESTONE_ID => '60'],
        ];
        $reviewed = $values;
        $reviewed[0] += ['projectId' => 9];
        $reviewed[1] += ['projectId' => 10, 'status' => 3];
        $reviewed[2] += ['projectId' => 9];
        $reviewed[3] += ['projectId' => 9, 'status' => 3];

        $built = $preview->build([
            'values' => $values,
            'reviewedValues' => $reviewed,
            'parseFields' => [['sourceField' => 'Key', 'leantimeField' => Connector::SOURCE_KEY.':jira']],
            'table' => ['columns' => [['source' => 'Summary', 'field' => 'headline']], 'rows' => []],
            'structure' => ['newSprints' => [['name' => 'Sprint 2', 'projectId' => 9, 'project' => 'Website', 'start' => '2026-11-21', 'end' => '2026-12-10', 'rows' => 0]]],
        ]);

        $this->assertSame([], $built['milestones'][0]['todos'], 'the to-do in project 10 isn\'t shown in a project 9 milestone');
        $this->assertSame(0, $built['milestones'][0]['todoCount']);
        $this->assertSame(2, $built['linksLeftOut'], 'Ready warns about the links the import leaves out, also to an epic an earlier import made');
        $fix = $built['todos'][1];
        $this->assertSame(['Old story', 'New', 'label-info'], [$fix['parent'], $fix['status'], $fix['statusClass']], 'the earlier parent by name; the starting status with its colour');
        $this->assertNotSame('', $built['sprints'][0]['startLabel']);
    }

    public function test_new_sprints_list_the_to_dos_that_go_into_them(): void
    {
        $preview = $this->preview()->build($this->review());

        $this->assertSame('Sprint 2', $preview['sprints'][0]['name']);
        $this->assertSame(['Privacy page'], $preview['sprints'][0]['todos']);
        $this->assertSame('Done', $preview['todos'][2]['status']);
        $this->assertSame('XS', $preview['todos'][2]['effort']);
    }

    public function test_a_long_file_shows_the_first_to_dos_and_counts_the_rest(): void
    {
        $review = $this->review();
        for ($i = 0; $i < 20; $i++) {
            $review['values'][] = ['Key' => 'X-'.$i, 'Summary' => 'Row '.$i, 'Due' => '', 'Points' => '', Connector::ROW_KEY => 10 + $i];
        }

        $preview = $this->preview()->build($review);

        $this->assertCount(ImportPreview::SHOWN, $preview['todos']);
        $this->assertSame(23, $preview['todoCount']);
    }

    public function test_a_milestone_starts_with_the_progress_of_its_done_to_dos(): void
    {
        $review = $this->review();
        $this->assertSame(0, $this->preview()->build($review)['milestones'][0]['percentDone'], 'its one to-do is new');

        // A second to-do in it that comes in done: one of two.
        $review['values'][] = ['Key' => 'WEB-8', 'Summary' => 'Receipt', 'Due' => '', 'Points' => '', Connector::ROW_KEY => 98, Connector::MILESTONE_KEY => 'WEB-1'];
        $review['reviewedValues'][] = end($review['values']) + ['projectId' => 9, 'status' => 0];
        $milestone = $this->preview()->build($review)['milestones'][0];

        $this->assertSame([50, [false, true]], [$milestone['percentDone'], array_column($milestone['todos'], 'done')]);
    }

    public function test_a_milestone_s_progress_weighs_effort_as_the_imported_milestone_does(): void
    {
        // A done 1-point to-do next to the open 3-point one: 1 of 4 points, as Tickets::progressOf() counts it.
        $review = $this->review();
        $review['values'][] = ['Key' => 'WEB-8', 'Summary' => 'Receipt', 'Due' => '', 'Points' => '1', Connector::ROW_KEY => 98, Connector::MILESTONE_KEY => 'WEB-1'];
        $review['reviewedValues'][] = end($review['values']) + ['projectId' => 9, 'status' => 0];

        $this->assertSame(25, $this->preview()->build($review)['milestones'][0]['percentDone']);

        // Priority weighs too: the open to-do at the lowest priority (5), the done one at the highest (1).
        $review['table']['columns'][] = ['source' => 'Priority', 'field' => 'priority'];
        $review['reviewedValues'][1]['Priority'] = '5';
        $review['reviewedValues'][4]['Priority'] = '1';

        $this->assertSame(40, $this->preview()->build($review)['milestones'][0]['percentDone'], '1×2 of 1×2 + 3×1');
    }

    public function test_to_dos_getting_a_new_done_status_count_as_done(): void
    {
        // "Shipped", a done status the import adds: it has no label until the import makes it.
        $review = $this->review();
        $shipped = Connector::NEW_STATUS.'done:Shipped';
        $review['reviewedValues'][1][Connector::NEW_STATUS_CHOSEN] = $shipped;
        $review['reviewedValues'][1]['status'] = null;

        $milestone = $this->preview()->build($review)['milestones'][0];

        $this->assertSame([100, 'Shipped', true], [$milestone['percentDone'], $milestone['todos'][0]['status'], $milestone['todos'][0]['done']]);
    }

    public function test_people_come_from_every_reviewed_row_not_only_the_shown_ones(): void
    {
        $review = $this->review();
        // Beyond the check table's first rows: no shown cell, but the review resolved the person.
        $review['values'][] = ['Key' => 'WEB-9', 'Summary' => 'Late row', 'Due' => '', 'Points' => '', Connector::ROW_KEY => 99, Connector::MILESTONE_KEY => 'WEB-1'];
        $review['reviewedValues'][] = end($review['values']) + ['projectId' => 9, 'status' => 3, 'editorId' => 7];

        $preview = $this->preview()->build($review);

        $this->assertSame('Sam Rivera', $preview['milestones'][0]['todos'][1]['person']);
    }

    public function test_a_subitem_linked_by_its_sheet_row_names_its_parent(): void
    {
        // A monday.com board without an Item ID column: rows are linked by sheet row.
        $values = [
            ['Name' => 'Order seeds', Connector::ROW_KEY => 6],
            ['Name' => 'Beans', Connector::ROW_KEY => 8, Connector::ROW_KIND => 'subtask', Connector::PARENT_KEY => Connector::ROW_LINK.'6'],
        ];
        $reviewed = array_map(fn (array $row): array => $row + ['projectId' => 9, 'status' => 3], $values);
        $review = [
            'values' => $values,
            'reviewedValues' => $reviewed,
            'parseFields' => [],
            'table' => ['columns' => [['source' => 'Name', 'field' => 'headline']], 'rows' => []],
            'structure' => [],
        ];

        $todos = $this->preview()->build($review)['todos'];
        $beans = array_values(array_filter($todos, fn (array $todo): bool => $todo['title'] === 'Beans'))[0];

        $this->assertSame([true, 'Order seeds'], [$beans['subtask'], $beans['parent']]);
    }

    public function test_a_value_skipped_on_an_update_shows_as_kept(): void
    {
        $review = $this->review();
        $review['table']['columns'][] = ['source' => 'Status', 'field' => 'status'];
        // Payment form updates to-do 12 (an earlier import made it); its person and status were skipped.
        $review['reviewedValues'][1] += [Connector::IMPORTED_ID => '12', 'editorId' => '', Connector::SKIPPED => 'Assignee'.Connector::SKIPPED_SEPARATOR.'Status'];

        $todo = $this->preview()->build($review)['milestones'][0]['todos'][0];

        $this->assertSame(['text.import_value_keeps', 'text.import_value_keeps', null], [$todo['status'], $todo['person'], $todo['statusClass']], 'an update keeps its own status and person');
    }

    public function test_an_update_that_keeps_a_done_status_counts_in_its_milestones_progress(): void
    {
        // Payment form, the milestone's only to-do, updates to-do 12, which is Done now. Its Status
        // cell is empty, so it stays Done: the read is for all updated to-dos at once.
        $review = $this->review();
        $review['reviewedValues'][1] = [Connector::IMPORTED_ID => '12', 'status' => null] + $review['reviewedValues'][1];
        $asked = [];
        $preview = $this->preview(['storedStatuses' => function (array $ids) use (&$asked): array {
            $asked[] = array_values(array_filter($ids));

            return [12 => ['status' => 0, 'projectId' => 9]];
        }]);

        $milestone = $preview->build($review)['milestones'][0];

        $this->assertSame([100, 'text.import_value_keeps', true], [$milestone['percentDone'], $milestone['todos'][0]['status'], $milestone['todos'][0]['done']]);
        $this->assertSame([[12]], $asked, 'one read for all updated to-dos');

        // Skipped the same way, and a stored status in another project counts for nothing.
        $review['table']['columns'][] = ['source' => 'Status', 'field' => 'status'];
        $review['reviewedValues'][1] += [Connector::SKIPPED => 'Status'];
        $this->assertSame(100, $preview->build($review)['milestones'][0]['percentDone'], 'a skipped status keeps it too');
        $elsewhere = $this->preview(['storedStatuses' => fn (array $ids): array => [12 => ['status' => 0, 'projectId' => 4]]]);
        $this->assertSame(0, $elsewhere->build($review)['milestones'][0]['percentDone']);
    }

    public function test_an_update_with_an_empty_title_shows_it_keeps_its_own(): void
    {
        $review = $this->review();
        // Payment form updates to-do 12 (an earlier import made it), with its title cell empty.
        $review['values'][1]['Summary'] = '';
        $review['reviewedValues'][1]['Summary'] = '';
        $review['reviewedValues'][1] += [Connector::IMPORTED_ID => '12'];

        $todo = $this->preview()->build($review)['milestones'][0]['todos'][0];

        $this->assertSame('text.import_value_keeps', $todo['title']);
    }

    public function test_an_updated_epic_or_parent_with_an_empty_title_shows_it_keeps_its_own(): void
    {
        $review = $this->review();
        // Epic WEB-1 and story WEB-2 (sub-task WEB-3's parent) update what an earlier import made.
        foreach ([0, 1] as $index) {
            $review['values'][$index]['Summary'] = '';
            $review['reviewedValues'][$index]['Summary'] = '';
            $review['reviewedValues'][$index] += [Connector::IMPORTED_ID => (string) (12 + $index)];
        }

        $preview = $this->preview()->build($review);

        $this->assertSame('text.import_value_keeps', $preview['milestones'][0]['title'], 'the milestone');
        $subtask = array_values(array_filter($preview['todos'], fn (array $todo) => $todo['subtask']))[0] ?? $preview['milestones'][0]['todos'][1] ?? null;
        $this->assertSame('text.import_value_keeps', $subtask['parent'] ?? null, 'the sub-task\'s parent');
    }

    public function test_a_new_status_shows_by_its_name_on_new_and_updated_to_dos(): void
    {
        $review = $this->review();
        $review['table']['columns'][] = ['source' => 'Status', 'field' => 'status'];
        $waiting = Connector::NEW_STATUS.'inprogress:Waiting on council';
        $review['reviewedValues'][1] += ['Status' => $waiting, Connector::IMPORTED_ID => '12', Connector::NEW_STATUS_CHOSEN => $waiting];
        $review['reviewedValues'][1]['status'] = null;
        $review['reviewedValues'][3]['Status'] = $waiting;
        $review['reviewedValues'][3][Connector::NEW_STATUS_CHOSEN] = $waiting;
        $review['reviewedValues'][3]['status'] = null;

        $preview = $this->preview()->build($review);
        $todos = $preview['milestones'][0]['todos'];

        $this->assertSame('Waiting on council', $todos[0]['status'], 'an update gets the new status too, not "Stays as it is"');
        $this->assertContains('Waiting on council', array_column($preview['todos'] ?? [], 'status'));
    }

    public function test_sprints_with_the_same_name_in_two_projects_stay_apart(): void
    {
        $review = $this->review();
        $review['values'][] = ['Key' => 'APP-1', 'Summary' => 'Other project', 'Due' => '', 'Points' => '', Connector::ROW_KEY => 6];
        $review['reviewedValues'][] = end($review['values']) + ['projectId' => 12, 'status' => 3, Connector::NEW_SPRINT => 'Sprint 2'];
        $review['structure']['newSprints'][0]['projectId'] = 9;
        $review['structure']['newSprints'][] = ['name' => 'Sprint 2', 'projectId' => 12, 'project' => 'App', 'start' => '', 'end' => '', 'rows' => 1];

        $preview = $this->preview()->build($review);

        $this->assertSame([['Privacy page'], ['Other project']], array_column($preview['sprints'], 'todos'));
    }

    public function test_a_project_the_import_creates_lists_its_to_dos_and_team(): void
    {
        session(['userdata.id' => 1]);
        $review = $this->review();
        foreach ([1, 2] as $index) {
            $review['reviewedValues'][$index]['projectId'] = -1;
            $review['reviewedValues'][$index][Connector::NEW_PROJECT_NAME] = 'Website v2';
        }
        $review['reviewedValues'][1]['editorId'] = 7;
        // The person importing is assigned too: they're on the team once, as "You".
        $review['reviewedValues'][2]['editorId'] = 1;

        $preview = $this->preview()->build($review);

        $this->assertSame([['name' => 'Website v2', 'todoCount' => 2, 'team' => ['label.import_ready_you', 'Sam Rivera']]], $preview['projects']);
        $this->assertSame(['New', 'label-info'], [$preview['todos'][0]['status'], $preview['todos'][0]['statusClass']], 'its statuses are the default ones');
    }
}
