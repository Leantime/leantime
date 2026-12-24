<?php

namespace Unit\app\Domain\Projects\Tools;

use Laravel\Mcp\Request;
use Leantime\Domain\Comments\Services\Comments;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Projects\Tools\GetFullProjectOverviewTool;
use Leantime\Domain\Tickets\Services\Tickets;
use Unit\TestCase;

/**
 * The overview's task counts come from each status's type, so done and in-progress to-dos are
 * counted (comparing status IDs to words counted them as 0), and every to-do counts, not 100.
 */
class GetFullProjectOverviewToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private function tool(array $summary): GetFullProjectOverviewTool
    {
        $projects = $this->make(Projects::class, [
            'getProject' => fn () => ['name' => 'Launch', 'type' => 'project', 'details' => ''],
            'getProjectProgress' => fn () => ['percent' => 40],
        ]);
        $comments = $this->make(Comments::class, ['getComments' => fn () => []]);
        $tickets = $this->make(Tickets::class, [
            'getStatusSummary' => function (?int $projectId = null, ?string $statusType = null) use ($summary) {
                $this->assertSame([9, 'NOT_DONE'], [$projectId, $statusType]);

                return $summary;
            },
        ]);

        return new GetFullProjectOverviewTool($projects, $comments, $tickets);
    }

    public function test_counts_to_dos_by_status_type_and_finds_the_overdue_ones(): void
    {
        $text = (string) $this->tool([
            'total' => 250,
            'countsByType' => ['NEW' => 100, 'INPROGRESS' => 50, 'DONE' => 100],
            'active' => [
                ['id' => 1, 'dateToFinish' => '2020-01-01 00:00:00'],
                ['id' => 2, 'dateToFinish' => '2999-01-01 00:00:00'],
                ['id' => 3, 'dateToFinish' => '0000-00-00 00:00:00'],
                ['id' => 4, 'dateToFinish' => null],
            ],
            'activeTruncated' => false,
        ])->handle(new Request(['projectId' => 9]))->content();

        $this->assertStringContainsString('**Total Tasks:** 250', $text);
        $this->assertStringContainsString('**Completed:** 100 (40%)', $text);
        $this->assertStringContainsString('**In Progress:** 50', $text);
        $this->assertStringContainsString('**Not Started:** 100', $text);
        $this->assertStringContainsString('**Overdue:** 1', $text);
    }

    public function test_not_counted_to_dos_leave_the_total(): void
    {
        $text = (string) $this->tool([
            'total' => 7,
            'countsByType' => ['NEW' => 1, 'DONE' => 1, 'NONE' => 5],
            'countsByStatus' => [
                ['statusType' => 'NEW', 'label' => 'New', 'count' => 1],
                ['statusType' => 'DONE', 'label' => 'Done', 'count' => 1],
                ['statusType' => 'NONE', 'label' => 'Canceled', 'count' => 3],
                ['statusType' => 'NONE', 'label' => '', 'count' => 2], // a status the project no longer has
            ],
            'active' => [],
        ])->handle(new Request(['projectId' => 9]))->content();

        $this->assertStringContainsString('**Total Tasks:** 4', $text);
        $this->assertStringContainsString('**Completed:** 1 (25%)', $text);
        $this->assertStringContainsString('**Not Started:** 3', $text);
    }

    public function test_overdue_shows_a_lower_bound_when_not_every_open_to_do_was_listed(): void
    {
        $text = (string) $this->tool([
            'total' => 900,
            'countsByType' => ['NEW' => 900],
            'active' => [['id' => 1, 'dateToFinish' => '2020-01-01 00:00:00']],
            'activeTruncated' => true,
        ])->handle(new Request(['projectId' => 9]))->content();

        $this->assertStringContainsString('**Overdue:** 1+', $text);
    }
}
