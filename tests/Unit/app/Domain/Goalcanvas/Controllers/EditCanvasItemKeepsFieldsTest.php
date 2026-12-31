<?php

namespace Unit\app\Domain\Goalcanvas\Controllers;

use Carbon\CarbonImmutable;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Core\UI\Template;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Goalcanvas\Controllers\EditCanvasItem;
use Leantime\Domain\Goalcanvas\Repositories\Goalcanvas as GoalcanvasRepository;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas as GoalcanvasService;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Unit\TestCase;

/**
 * Saving the goal window sends only the fields the form shows. Fields it doesn't show
 * (the reporting setting, parent goal, owner, and the parent KPI when no plugin adds
 * that field) must be left out of the update, so they keep their stored values.
 */
final class EditCanvasItemKeepsFieldsTest extends TestCase
{
    /** @var array<string, mixed>|null */
    private ?array $savedItem = null;

    protected function setUp(): void
    {
        parent::setUp();

        session([
            'usersettings.timezone' => 'UTC',
            'usersettings.language' => 'en-US',
            'usersettings.date_format' => 'm/d/Y',
            'usersettings.time_format' => 'h:i A',
            'userdata.id' => 1,
            'userdata.name' => 'Test User',
            'currentProject' => 7,
        ]);

        CarbonImmutable::mixin(new CarbonMacros('UTC', 'en-US', 'm/d/Y', 'h:i A'));
    }

    private function controller(): EditCanvasItem
    {
        $goalService = $this->createMock(GoalcanvasService::class);
        $goalService->method('getGoalItem')->willReturn(['id' => 5, 'projectId' => 7]);
        $goalService->method('updateGoalItem')->willReturnCallback(function (array $values): void {
            $this->savedItem = $values;
        });
        app()->instance(GoalcanvasService::class, $goalService);

        $canvasRepo = $this->createMock(GoalcanvasRepository::class);
        $canvasRepo->method('getCanvasTypes')->willReturn(['goal' => ['title' => 'Goal']]);
        app()->instance(GoalcanvasRepository::class, $canvasRepo);

        app()->instance(CommentRepository::class, $this->createMock(CommentRepository::class));
        app()->instance(TicketService::class, $this->createMock(TicketService::class));
        app()->instance(ProjectService::class, $this->createMock(ProjectService::class));

        return new EditCanvasItem(
            $this->createMock(IncomingRequest::class),
            $this->createMock(Template::class),
            $this->createMock(Language::class),
        );
    }

    /**
     * What the goal window posts for an existing goal (no plugin fields).
     *
     * @return array<string, mixed>
     */
    private function windowPost(): array
    {
        return [
            'changeItem' => 1,
            'itemId' => '5',
            'canvasId' => 3,
            'box' => 'goal',
            'title' => 'Grow revenue',
            'description' => 'Monthly revenue',
            'metricType' => 'currency',
            'startValue' => '0',
            'currentValue' => '10',
            'endValue' => '100',
            'status' => 'status_ontrack',
            'relates' => 'relates_none',
            'startDate' => '11/02/2026',
            'endDate' => '03/31/2027',
        ];
    }

    public function test_save_leaves_out_fields_the_window_does_not_show(): void
    {
        $this->controller()->post($this->windowPost());

        $this->assertNotNull($this->savedItem, 'The goal was not saved.');
        foreach (['setting', 'parent', 'assignedTo', 'kpi', 'milestoneId'] as $field) {
            $this->assertArrayNotHasKey($field, $this->savedItem, "Saving the window must not write $field.");
        }
    }

    public function test_save_keeps_the_posted_relates_value(): void
    {
        $this->controller()->post($this->windowPost());

        $this->assertSame('relates_none', $this->savedItem['relates']);
    }

    public function test_save_writes_the_fields_the_window_sent(): void
    {
        $this->controller()->post($this->windowPost());

        $this->assertSame('Grow revenue', $this->savedItem['title']);
        $this->assertSame('Monthly revenue', $this->savedItem['description']);
        $this->assertSame('currency', $this->savedItem['metricType']);
        $this->assertSame('0', $this->savedItem['startValue']);
        $this->assertSame('10', $this->savedItem['currentValue']);
        $this->assertSame('100', $this->savedItem['endValue']);
        $this->assertSame('status_ontrack', $this->savedItem['status']);
        $this->assertSame('2026-11-02 00:00:00', $this->savedItem['startDate']);
        $this->assertSame('2027-03-31 23:59:59', $this->savedItem['endDate']);
    }

    public function test_save_writes_the_kpi_when_a_plugin_adds_the_field(): void
    {
        $this->controller()->post(array_merge($this->windowPost(), ['kpi' => '42']));

        $this->assertSame('42', $this->savedItem['kpi']);
    }
}
