<?php

namespace Unit\app\Domain\Tickets\Services;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Domain\Tickets\Events\TicketListFilter;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Timesheets\Services\Timesheets;
use Unit\TestCase;

/**
 * Rows of the to-do table are asked for by id, from any browser: only to-dos the person may view come back.
 */
final class TableRowAssignmentsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<int, array<string, mixed>> */
    private array $searches = [];

    /**
     * @param  array<int, int>  $visible  Project by to-do id, as far as the person's project access goes.
     * @param  array<int, int>  $mayView  Projects where their role may view to-dos.
     * @return array<string, mixed>
     */
    private function rowsFor(array $ids, array $visible, array $mayView): array
    {
        session(['userdata' => ['id' => 7, 'role' => 'editor']]);
        $service = (new \ReflectionClass(Tickets::class))->newInstanceWithoutConstructor();
        $repository = $this->make(TicketRepository::class, [
            'simpleTicketQuery' => fn (?int $userId, ?int $projectId, array $types = [], bool $closed = false, ?int $requestor = null, ?array $ticketIds = null): array => array_map(
                fn (int $id): array => ['id' => $id, 'projectId' => $visible[$id]],
                array_values(array_filter($ticketIds, fn (int $id): bool => isset($visible[$id])))
            ),
            'getAllBySearchCriteria' => function (array $search) use ($visible): array {
                $this->searches[] = $search;
                $ids = array_filter(explode(',', $search['ids']), fn (string $id): bool => in_array((string) ($visible[$id] ?? ''), explode(',', $search['projects']), true));

                return array_map(fn (string $id): array => ['id' => (int) $id, 'projectId' => $visible[$id], 'editorId' => 0], array_values($ids));
            },
            'getStateLabels' => fn (int $projectId): array => [3 => ['name' => 'New in '.$projectId]],
            'getCollaboratorsByTicketIds' => fn (): array => [],
            'getAllMilestones' => fn (): array => [],
        ]);
        foreach (['ticketRepository' => $repository, 'timesheetService' => $this->make(Timesheets::class, ['isClocked' => false])] as $property => $value) {
            (new \ReflectionProperty(Tickets::class, $property))->setValue($service, $value);
        }
        $service->setPermissionService($this->make(PermissionService::class, [
            'currentUserCan' => fn (string $permission, ?int $projectId = null): bool => $permission === 'tickets.view' && in_array($projectId, $mayView, true),
        ]));

        return $service->getTableRowAssignments($ids);
    }

    public function test_only_todos_the_person_may_view_come_back(): void
    {
        // 1 and 2 in project 4, 3 in project 5 (no right to view to-dos), 9 in a project they can't see.
        $assignments = $this->rowsFor([1, 2, 3, 9], [1 => 4, 2 => 4, 3 => 5], [4]);

        $this->assertSame([1, 2], array_column($assignments['rows'], 'id'));
        $this->assertSame('4', $this->searches[0]['projects'], 'The project is named, so a closed one keeps its rows.');
        $this->assertSame([4], array_keys($assignments['statusLabelsByProject']));
    }

    /** A plugin that adds to the to-dos of the table adds to these, too. */
    public function test_plugins_see_the_todos(): void
    {
        $seen = [];
        EventDispatcher::add_filter_listener(TicketListFilter::class, function (array $groups) use (&$seen): array {
            $seen = array_column($groups['all']['items'], 'id');

            return ['all' => ['items' => array_map(fn (array $ticket): array => ['headline' => 'From a plugin'] + $ticket, $groups['all']['items'])]];
        });

        $this->assertSame('From a plugin', $this->rowsFor([1, 2], [1 => 4, 2 => 4], [4])['rows'][0]['headline']);
        $this->assertSame([1, 2], $seen);
    }

    public function test_nothing_to_view_searches_nothing(): void
    {
        $this->assertSame([], $this->rowsFor([9], [], [])['rows']);
        $this->assertSame([], $this->rowsFor([], [], [])['rows']);
        $this->assertSame([], $this->rowsFor([3], [3 => 5], [4])['rows']);
        $this->assertSame([], $this->searches);
    }
}
