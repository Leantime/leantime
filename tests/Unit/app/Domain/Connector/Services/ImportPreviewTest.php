<?php

namespace Unit\app\Domain\Connector\Services;

use Leantime\Domain\Connector\Services\Connector;
use Leantime\Domain\Connector\Services\ImportPreview;
use Leantime\Domain\Tickets\Services\Tickets;
use Unit\TestCase;

/**
 * The previews the check step's "Ready to import" lines open on: milestones with their to-dos,
 * new sprints with theirs, and the first to-dos with status, person, effort and parent.
 */
class ImportPreviewTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private function preview(): ImportPreview
    {
        return new ImportPreview($this->make(Tickets::class, [
            'getStatusLabels' => fn ($projectId = null) => [3 => ['name' => 'New', 'class' => 'label-info'], 0 => ['name' => 'Done', 'class' => 'label-success']],
            'getEffortLabels' => fn () => ['1' => 'XS', '3' => 'M'],
        ]));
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
            'structure' => ['newSprints' => [['name' => 'Sprint 2', 'project' => 'Website', 'start' => '2026-11-21 00:00:00', 'end' => '2026-12-10 00:00:00', 'rows' => 1]]],
        ];
    }

    public function test_milestones_list_their_to_dos_and_a_subtask_names_its_parent(): void
    {
        $preview = $this->preview()->build($this->review());

        $this->assertSame(3, $preview['todoCount'], 'the epic is a milestone, not a to-do');
        $this->assertSame(1, $preview['subtaskCount']);
        $this->assertSame('Checkout', $preview['milestones'][0]['title']);
        $this->assertNotNull($preview['milestones'][0]['due'], 'the due date as the review read it');
        $this->assertSame(['Payment form'], array_column($preview['milestones'][0]['todos'], 'title'));
        $this->assertSame(1, $preview['milestones'][0]['todoCount']);

        [$payment, $card] = $preview['todos'];
        $this->assertSame(['New', 'label-info', 'Ben Ortiz', 'M', false], [$payment['status'], $payment['statusClass'], $payment['person'], $payment['effort'], $payment['subtask']]);
        $this->assertSame([true, 'Payment form', 'Chloe Nguyen'], [$card['subtask'], $card['parent'], $card['person']]);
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
}
