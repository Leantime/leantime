<?php

namespace Unit\app\Domain\Tickets\Services;

use Leantime\Domain\Tickets\Services\Tickets;
use Unit\TestCase;

/**
 * "New > Add To-Do" on a view that shows one milestone opens with that milestone picked, so the new to-do
 * shows up where it was added.
 */
final class NewTodoOnMilestoneBoardTest extends TestCase
{
    private const OPTIONS = [
        ['url' => '#/tickets/newTicket', 'text' => 'links.add_todo'],
        ['url' => '#/tickets/editMilestone', 'text' => 'links.add_milestone'],
    ];

    /** @return array<string, array{mixed, string}> */
    public static function filters(): array
    {
        return [
            'one milestone' => ['12', '#/tickets/newTicket?milestone=12'],
            'several: the first, as quick add' => ['12,7', '#/tickets/newTicket?milestone=12'],
            'no filter' => ['', '#/tickets/newTicket'],
            'missing' => [null, '#/tickets/newTicket'],
            'not a number' => ['"><script>', '#/tickets/newTicket'],
        ];
    }

    /**
     * @dataProvider filters
     */
    public function test_the_new_menu_passes_the_milestone_on(mixed $filter, string $expected): void
    {
        $options = (new \ReflectionMethod(Tickets::class, 'withMilestoneFilter'))->invoke(null, self::OPTIONS, $filter);

        $this->assertSame($expected, $options[0]['url']);
        $this->assertSame('#/tickets/editMilestone', $options[1]['url'], 'only a new to-do goes into a milestone');
    }
}
