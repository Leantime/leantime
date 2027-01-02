<?php

namespace Unit\app\Domain\Tickets\Hxcontrollers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\UI\Template;
use Leantime\Domain\Tickets\Hxcontrollers\TableRows;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Leantime\Domain\Tickets\Services\Tickets;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Rows of the to-do table that load when they come into view, and the descriptions for its export.
 */
final class TableRowsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<int, int> */
    private array $askedFor = [];

    /** @param  array<int, array<string, mixed>>  $rows */
    private function controller(string $ids, array $rows = []): TableRows
    {
        $controller = (new \ReflectionClass(TableRows::class))->newInstanceWithoutConstructor();
        $properties = [
            'incomingRequest' => IncomingRequest::create('/hx/tickets/tableRows/rows', 'POST', ['ids' => $ids]),
            'tpl' => $this->make(Template::class, ['displayJson' => fn (object $json): Response => new Response((string) json_encode($json))]),
        ];
        foreach ($properties as $property => $value) {
            (new \ReflectionProperty(TableRows::class, $property))->setValue($controller, $value);
        }
        $controller->init($this->make(Tickets::class, [
            'getTableRowAssignments' => function (array $ids) use ($rows): array {
                $this->askedFor = $ids;

                return ['rows' => $rows];
            },
        ]));

        return $controller;
    }

    public function test_it_reads_each_posted_id_once_and_not_too_many(): void
    {
        $this->controller('5,7,5,abc,0,,-1; DROP')->descriptions();
        $this->assertSame([5, 7, -1], $this->askedFor);

        $this->controller(implode(',', range(1, 500)))->descriptions();
        $this->assertSame(range(1, 200), $this->askedFor);
    }

    public function test_descriptions_are_plain_text_a_spreadsheet_does_not_run(): void
    {
        $response = $this->controller('1,2,3', [
            ['id' => 1, 'description' => '<p>First</p><p>Second &amp; third</p>'],
            ['id' => 2, 'description' => '=1+1'],
            ['id' => 3, 'description' => null],
        ])->descriptions();

        $this->assertSame(['1' => 'First Second & third', '2' => "'=1+1", '3' => ''], json_decode((string) $response->getContent(), true));
        $this->assertSame('{}', $this->controller('')->descriptions()->getContent(), 'An object, also when it is empty.');
    }

    public function test_both_need_the_right_to_view_todos(): void
    {
        foreach (['rows', 'descriptions'] as $action) {
            $attributes = (new \ReflectionMethod(TableRows::class, $action))->getAttributes(RequiresPermission::class);
            $this->assertCount(1, $attributes, $action);
            $this->assertSame(TicketsPermissions::VIEW, $attributes[0]->newInstance()->permission);
        }
    }
}
