<?php

namespace Unit\app\Domain\Tickets\Hxcontrollers;

use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\UI\Template;
use Leantime\Domain\Tickets\Hxcontrollers\KanbanCards;
use Leantime\Domain\Tickets\Services\KanbanViewSettings;
use Leantime\Domain\Tickets\Services\Tickets;
use Unit\TestCase;

/**
 * The next cards of a long board column.
 */
final class KanbanCardsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<int, mixed> What the board's to-dos were asked with. */
    private array $askedFor = [];

    /**
     * @param  array<string, string>  $form  The posted fields; the project another tab may have switched to is not one of them.
     * @return array<string, mixed> What the template gets.
     */
    private function load(array $form, array $lanes): array
    {
        $assigned = [];
        $controller = (new \ReflectionClass(KanbanCards::class))->newInstanceWithoutConstructor();
        $properties = [
            'incomingRequest' => IncomingRequest::create('/hx/tickets/kanbanCards/more?groupBy=editorId&term=ship&act=tickets.kanbanCards.more', 'POST', $form + ['projectId' => '7', 'sprint' => '5']),
            'tpl' => $this->make(Template::class, [
                'assign' => function (string $name, $value) use (&$assigned): void {
                    $assigned[$name] = $value;
                },
            ]),
        ];
        foreach ($properties as $property => $value) {
            (new \ReflectionProperty(KanbanCards::class, $property))->setValue($controller, $value);
        }
        $controller->init(
            $this->make(Tickets::class, [
                'getKanbanCardAssignments' => function (...$arguments) use ($lanes): array {
                    $this->askedFor = $arguments;

                    return ['allTickets' => $lanes];
                },
            ]),
            $this->make(KanbanViewSettings::class, ['getForCurrentUser' => fn (int $projectId): array => ['sort' => 'title', 'fields' => []]]),
        );
        $controller->more();

        return $assigned;
    }

    /** @param int[] $ids */
    private function lane(string $value, array $ids, int $status = 3): array
    {
        return ['id' => 'same-name', 'value' => $value, 'items' => array_map(fn (int $id): array => ['id' => $id, 'status' => $status], $ids)];
    }

    public function test_it_returns_the_next_cards_and_how_many_are_left(): void
    {
        $assigned = $this->load(
            // 2 was dragged down and 50 was added by someone since the page loaded.
            ['lane' => '4', 'column' => '3', 'onPage' => '1,3,2'],
            [$this->lane('4', [50, 1, 3, ...range(4, 44), 2])]
        );

        $this->assertSame([50, ...range(4, 32)], array_column($assigned['cards'], 'id'), 'every card that is not on the page, none twice');
        $this->assertSame(12, $assigned['moreCards']);
    }

    public function test_it_only_reads_the_column_and_lane_it_was_asked_for(): void
    {
        $assigned = $this->load(
            ['lane' => '8', 'column' => '3', 'onPage' => ''],
            // Two lanes can share an id (two parent to-dos with the same name), not a value.
            [$this->lane('4', [1, 2]), $this->lane('8', [3, 4]), $this->lane('9', [5], status: 0)]
        );

        $this->assertSame([3, 4], array_column($assigned['cards'], 'id'));
        $this->assertSame(0, $assigned['moreCards']);
    }

    public function test_a_lane_that_is_gone_returns_nothing(): void
    {
        $assigned = $this->load(['lane' => '4', 'column' => '3', 'onPage' => '1'], []);

        $this->assertSame([], $assigned['cards']);
        $this->assertSame(0, $assigned['moreCards']);
    }

    public function test_it_uses_the_boards_project_sprint_filters_and_sort(): void
    {
        $assigned = $this->load(['lane' => '4', 'column' => '3', 'onPage' => ''], []);

        $this->assertSame([['sprint' => '5', 'groupBy' => 'editorId', 'term' => 'ship'], 7, 'title'], $this->askedFor);
        $this->assertStringEndsWith('/hx/tickets/kanbanCards/more?groupBy=editorId&term=ship', $assigned['moreCardsUrl']);
    }
}
