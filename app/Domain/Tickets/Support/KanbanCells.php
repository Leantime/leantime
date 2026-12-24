<?php

namespace Leantime\Domain\Tickets\Support;

/**
 * The cells of a to-do board: one per column, or one per lane and column on a grouped board.
 *
 * A board shows the first cards of each cell and gets the rest as the person scrolls, so a project
 * with thousands of to-dos opens as fast as a small one.
 */
final class KanbanCells
{
    /** Cards a cell starts with, when the board has few enough cells. */
    public const FIRST_CARDS = 20;

    /** Cards a cell starts with at least, however many lanes the board has. */
    public const MIN_FIRST_CARDS = 3;

    /** Cards one click or scroll adds to a cell. */
    public const NEXT_CARDS = 30;

    /** About how many cards the whole board starts with. */
    private const FIRST_CARDS_ON_BOARD = 150;

    /**
     * Sorts the to-dos of every lane into the board's columns, in the order they came in.
     *
     * @param  array  $lanes  Grouped to-dos as returned by getAllGrouped() (rows under 'items').
     * @param  array  $columnKeys  The keys of the board's columns. To-dos of other statuses are left out.
     * @param  string  $statusField  The row field that holds the column key.
     * @return array<int|string, array<int|string, array<int, array<string, mixed>>>> lane key => column key => to-dos
     */
    public static function fromLanes(array $lanes, array $columnKeys, string $statusField = 'status'): array
    {
        $cells = [];
        foreach ($lanes as $laneKey => $lane) {
            $cells[$laneKey] = array_fill_keys($columnKeys, []);
            foreach ($lane['items'] as $ticket) {
                $columnKey = (string) ($ticket[$statusField] ?? '');
                if (isset($cells[$laneKey][$columnKey])) {
                    $cells[$laneKey][$columnKey][] = $ticket;
                }
            }
        }

        return $cells;
    }

    /**
     * How many cards each cell starts with: fewer when many lanes share the page.
     *
     * @param  array  $cells  The board's cells, from fromLanes().
     */
    public static function firstCards(array $cells): int
    {
        $cardsPerCell = array_merge(...array_map(
            fn (array $columns): array => array_map(count(...), array_values($columns)),
            array_values($cells)
        ));

        for ($limit = self::FIRST_CARDS; $limit > self::MIN_FIRST_CARDS; $limit--) {
            if (array_sum(array_map(fn (int $cards): int => min($cards, $limit), $cardsPerCell)) <= self::FIRST_CARDS_ON_BOARD) {
                break;
            }
        }

        return $limit;
    }
}
