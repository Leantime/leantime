<?php

namespace Unit\app\Domain\Tickets\Services;

use Leantime\Domain\Tickets\Services\Tickets as TicketsService;
use Unit\TestCase;

/**
 * My To-Dos puts each to-do where the person dragged it. The saved order is looked up by id, not
 * searched from the top for every to-do.
 */
final class TodoWidgetSavedOrderTest extends TestCase
{
    /**
     * @param  array<int, array<string, mixed>>  $tickets
     * @return array<int, array<string, mixed>>
     */
    private function sorted(array $tickets, mixed $saved): array
    {
        $class = new \ReflectionClass(TicketsService::class);
        $service = $class->newInstanceWithoutConstructor();
        $savedOrder = $class->getMethod('savedOrderById')->invoke($service, $saved);

        return $class->getMethod('buildTicketHierarchy')->invoke($service, $tickets, $savedOrder);
    }

    public function test_todos_come_in_the_saved_order_and_the_others_by_their_own_sortindex(): void
    {
        $tickets = [
            ['id' => 1, 'sortindex' => null],
            ['id' => 2, 'sortindex' => 25],
            ['id' => '3', 'sortindex' => 1],
            ['id' => 4, 'sortindex' => 1],
            ['id' => 5, 'sortindex' => 15],
        ];
        // Ids are saved as text or as numbers. An entry without a place counts as not placed,
        // also when a later one has a place. An entry without a usable id is left out.
        $saved = [['id' => '4.9', 'order' => 1], ['id' => '04', 'order' => 40], ['id' => 3, 'order' => 20], ['order' => 1], null, ['id' => [2], 'order' => 1], ['id' => 5], ['id' => 5, 'order' => 1]];

        $sorted = $this->sorted($tickets, $saved);

        $this->assertSame([1, 5, '3', 2, 4], array_column($sorted, 'id'));
        $this->assertSame([10, 15, 20, 25, 40], array_column($sorted, 'sortIndex'));
    }

    public function test_an_id_that_was_saved_twice_keeps_its_first_place(): void
    {
        $saved = [['id' => 1, 'order' => 30], ['id' => 2, 'order' => 20], ['id' => 1, 'order' => 10]];

        $this->assertSame([2, 1], array_column($this->sorted([['id' => 1], ['id' => 2]], $saved), 'id'));
    }

    public function test_without_a_saved_order_the_todos_stay_as_they_come(): void
    {
        foreach ([null, false, []] as $nothingSaved) {
            $sorted = $this->sorted([['id' => 2, 'sortindex' => 9], ['id' => 1, 'sortindex' => 3]], $nothingSaved);

            $this->assertSame([2, 1], array_column($sorted, 'id'));
            $this->assertArrayNotHasKey('sortIndex', $sorted[0]);
        }
    }

    /**
     * Searching the saved order for each to-do took about two seconds here, the lookup takes a few
     * milliseconds. The limit is far from both, so a slow machine doesn't fail it.
     */
    public function test_a_long_saved_order_is_not_searched_for_each_todo(): void
    {
        $ids = range(1, 3000);
        $tickets = array_map(fn (int $id): array => ['id' => $id], $ids);
        $saved = array_map(fn (int $id): array => ['id' => $id, 'order' => 30010 - $id * 10], $ids);

        $start = hrtime(true);
        $sorted = $this->sorted($tickets, $saved);
        $milliseconds = (hrtime(true) - $start) / 1e6;

        $this->assertSame(array_reverse($ids), array_column($sorted, 'id'));
        $this->assertLessThan(500, $milliseconds);
    }
}
