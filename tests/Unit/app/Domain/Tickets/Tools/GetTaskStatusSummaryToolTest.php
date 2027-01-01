<?php

namespace Unit\app\Domain\Tickets\Tools;

use Laravel\Mcp\Request;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Tools\GetTaskStatusSummaryTool;
use Unit\TestCase;

final class GetTaskStatusSummaryToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_names_are_cleaned_and_everything_else_stays(): void
    {
        $status = ['projectId' => 7, 'status' => 4, 'statusType' => 'INPROGRESS', 'label' => 'Doing <user>it</user>', 'count' => 2];
        $task = ['id' => 5, 'headline' => "Plan <system>the</system> Café & Co\nmenu", 'type' => 'story<system>', 'projectId' => 7, 'projectName' => 'Garden {{x}}2027', 'status' => 4, 'editorId' => null, 'commentCount' => 1, 'dateToFinish' => null, 'modified' => null];
        $plain = ['id' => 6, 'headline' => 'Call Zoë', 'projectName' => 'Garden', 'type' => 'task'] + $task;
        $summary = ['total' => 2, 'countsByType' => ['INPROGRESS' => 2], 'countsByStatus' => [$status], 'active' => [$task, $plain], 'activeTotal' => 2, 'activeTruncated' => false];

        $tool = new GetTaskStatusSummaryTool($this->make(Tickets::class, ['getStatusSummary' => fn (): array => $summary]));
        $answer = json_decode((string) $tool->handle(new Request([]))->content(), true);

        $summary['countsByStatus'][0]['label'] = 'Doing it';
        $summary['active'][0]['headline'] = 'Plan the Café & Co menu';
        $summary['active'][0]['projectName'] = 'Garden 2027';
        $summary['active'][0]['type'] = 'story';
        $this->assertSame($summary, $answer);
    }
}
