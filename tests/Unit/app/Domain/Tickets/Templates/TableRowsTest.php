<?php

namespace Unit\app\Domain\Tickets\Templates;

use DOMDocument;
use DOMElement;
use Illuminate\Contracts\Auth\Access\Gate;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\Template;
use Unit\TestCase;

/**
 * On a long to-do table only the first rows are complete. A plain row sorts, adds up and exports like
 * a complete one, so its cells carry the same values.
 */
final class TableRowsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }
        $this->app->instance(Plugins::class, $this->createConfiguredMock(Plugins::class, ['getEnabledPluginPaths' => []]));
        $this->app->instance(PermissionService::class, $this->createConfiguredMock(PermissionService::class, ['currentUserCan' => false]));
        session(['userdata.id' => 7]);
        $this->app->instance(Gate::class, app(Gate::class)->forUser((object) ['id' => 7]));
    }

    /** @return array<int, DOMElement> The rows of the rendered table body. */
    private function rows(int $fullRows, string $view = 'tableRows'): array
    {
        $row = [
            'status' => 3, 'type' => 'task', 'projectId' => 4, 'dependingTicketId' => 9, 'parentHeadline' => 'Open the kitchen', 'milestoneid' => 2,
            'milestoneHeadline' => 'Launch R&D', 'milestoneColor' => '#1b75bb', 'storypoints' => 5, 'priority' => 2, 'editorId' => 7, 'editorFirstname' => 'Ada',
            'sprint' => 0, 'sprintName' => '', 'tags' => 'kitchen,web', 'dateToFinish' => '2026-12-24 20:00:00', 'planHours' => 3, 'hourRemaining' => 1.5,
            'bookedHours' => '2.25', 'description' => '<p>Flour  and   sugar</p>',
        ];
        $html = view('tickets::partials.'.$view, [
            'tpl' => (new \ReflectionClass(Template::class))->newInstanceWithoutConstructor(),
            'rows' => [['id' => 11, 'headline' => 'Order > "flour" & sugar'] + $row, ['id' => 12, 'headline' => 'Order > "flour" & sugar'] + $row],
            'fullRows' => $fullRows,
            'allTicketStates' => [3 => ['name' => 'New', 'class' => 'label-info', 'sortKey' => 1]],
            'efforts' => [5 => 'L'],
            'priorities' => [2 => 'High'],
            'milestones' => [],
            'users' => [],
            'sprints' => [],
            'onTheClock' => false,
        ])->render();

        $dom = new DOMDocument;
        @$dom->loadHTML('<meta charset="utf-8"><table><tbody>'.$html.'</tbody></table>');

        return iterator_to_array($dom->getElementsByTagName('tr'));
    }

    public function test_a_plain_row_has_the_values_of_a_complete_one_and_no_controls(): void
    {
        [$full, $plain] = $this->rows(1);
        $this->assertSame(['11', '12'], [$full->getAttribute('data-lt-row'), $plain->getAttribute('data-lt-row-plain')]);

        $cells = static fn (DOMElement $row): array => iterator_to_array($row->getElementsByTagName('td'));
        $this->assertCount(count($cells($full)), $cells($plain));
        foreach ([$full, $plain] as $row) {
            $parent = $cells($row)[1]->getElementsByTagName('small')->item(0);
            $this->assertTrue($parent->hasAttribute('data-lt-parent'), 'ticketTableRows.js finds the parent by this.');
        }
        foreach ($cells($full) as $column => $cell) {
            // The id differs, and descriptions come with the export.
            if ($column > 0 && $column < 14) {
                $this->assertSame($cell->getAttribute('data-order'), $cells($plain)[$column]->getAttribute('data-order'), "Column {$column}");
                $this->assertSame($cell->getAttribute('data-export'), $cells($plain)[$column]->getAttribute('data-export'), "Column {$column}");
            }
        }

        $this->assertGreaterThan(5, $full->getElementsByTagName('input')->length + $full->getElementsByTagName('ul')->length);
        $this->assertSame(0, $plain->getElementsByTagName('input')->length + $plain->getElementsByTagName('ul')->length);
        $this->assertStringContainsString('Order > "flour" & sugar', $plain->textContent);
        $this->assertStringContainsString('Launch R&D', $plain->textContent);
        $this->assertSame('Launch R&D', $cells($plain)[3]->getAttribute('data-order'));
        $this->assertStringContainsString('kitchen,web', $plain->textContent);
        $this->assertSame('Flour and sugar', $cells($full)[14]->getAttribute('data-export'));
    }

    public function test_a_short_table_is_complete(): void
    {
        foreach ($this->rows(100) as $row) {
            $this->assertTrue($row->hasAttribute('data-lt-row'));
        }
    }

    /** A plugin that adds a column to the page's table adds it to the rows that load later, too. */
    public function test_a_plugins_cell_is_in_rows_that_load_later(): void
    {
        EventDispatcher::add_event_listener(
            'leantime.domain.tickets.templates.showAll.allTicketsTable.beforeRowEnd',
            function (array $row): void {
                echo '<td>Plugin '.$row['tickets'][$row['rowNum']]['id'].'</td>';
            }
        );

        $cells = $this->rows(2, 'tableRowsLater')[1]->getElementsByTagName('td');

        $this->assertSame('Plugin 12', $cells->item($cells->length - 1)->textContent);
    }
}
