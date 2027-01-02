<?php

namespace Unit\app\Domain\Search;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Domain\Search\Models\SearchQuery;
use Leantime\Domain\Search\Providers\TicketsProvider;
use Leantime\Domain\Search\Repositories\Search as SearchRepository;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Unit\TestCase;

/**
 * Only finished work gets a tick and "Done" in the search results. Projects name their own statuses, so the
 * same status number can mean done in one project and open in another.
 */
final class TicketsProviderDoneTest extends TestCase
{
    public function test_done_follows_the_statuses_of_each_project(): void
    {
        $search = $this->createMock(SearchRepository::class);
        $search->method('searchTickets')->willReturn([
            $this->row(1, 10, 0, 'task'),
            $this->row(2, 10, 3, 'task'),
            $this->row(3, 20, 3, 'task'),
            $this->row(4, 20, 9, 'task'),
            $this->row(5, 10, 0, 'milestone'),
        ]);

        $tickets = $this->createMock(TicketRepository::class);
        $tickets->expects($this->exactly(2))->method('getStateLabels')->willReturnMap([
            [10, false, [0 => ['statusType' => 'DONE'], 3 => ['statusType' => 'NEW']]],
            [20, false, [0 => ['statusType' => 'NEW'], 3 => ['statusType' => 'DONE']]],
        ]);

        $results = (new TicketsProvider($search, $this->createMock(PermissionService::class), $tickets))
            ->search(new SearchQuery('book', 1, [10, 20], 5));

        $this->assertSame([true, false, true, false, true], array_column($results, 'done'));
        $this->assertSame('fa-solid fa-circle-check', $results[0]->icon);
        $this->assertSame('fa-regular fa-circle', $results[1]->icon);
        $this->assertSame('fa-solid fa-flag', $results[4]->icon, 'a milestone keeps its flag');
    }

    /** @return array<string, mixed> */
    private function row(int $id, int $projectId, int $status, string $type): array
    {
        return ['id' => $id, 'headline' => 'Books', 'description' => '', 'projectId' => $projectId, 'type' => $type, 'status' => $status, 'modified' => null, 'projectName' => 'Reading'];
    }
}
