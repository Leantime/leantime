<?php

namespace Unit\app\Domain\Timesheets\Controllers;

use Leantime\Core\UI\Template;
use Leantime\Domain\Timesheets\Controllers\ShowAll;
use Leantime\Domain\Timesheets\Services\Timesheets;
use Unit\TestCase;

/**
 * Save in All Timesheets marks the entries ticked on screen and those of the other table pages.
 */
final class ShowAllTicksTest extends TestCase
{
    protected function tearDown(): void
    {
        $_POST = [];
        parent::tearDown();
    }

    public function test_the_ticks_of_all_pages_are_saved(): void
    {
        $_POST = [
            'saveInvoice' => 'Save',
            'invoicedComp' => ['21'],
            'otherPages' => ['invoicedComp' => '11,13,x', 'paid' => implode(',', range(1, 1500))],
        ];

        $saved = [];
        $timesheets = $this->createMock(Timesheets::class);
        $timesheets->method('updateInvoices')->willReturnCallback(function (array ...$ids) use (&$saved): bool {
            $saved = $ids;

            return true;
        });
        // The list after saving is not part of this test.
        $timesheets->method('buildShowAllFilters')->willThrowException(new \DomainException('saved'));

        $controller = (new \ReflectionClass(ShowAll::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ShowAll::class, 'tpl'))->setValue($controller, $this->createMock(Template::class));
        (new \ReflectionProperty(ShowAll::class, 'timesheetService'))->setValue($controller, $timesheets);

        try {
            $controller->post([]);
        } catch (\DomainException) {
        }

        $this->assertSame([], $saved[0]);
        $this->assertSame(['21', '11', '13'], $saved[1]);
        $this->assertCount(1500, $saved[2]);
    }
}
