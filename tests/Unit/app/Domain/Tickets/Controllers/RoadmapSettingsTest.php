<?php

namespace Unit\app\Domain\Tickets\Controllers;

use Leantime\Core\UI\Template;
use Leantime\Domain\Tickets\Controllers\Roadmap;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Leantime\Domain\Tickets\Services\TimelineViewSettings;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Which rows the Timeline asks for: the person's settings, a type picked in the filter, an old
 * showTasks link, or the to-dos of a project without milestones.
 */
final class RoadmapSettingsTest extends TestCase
{
    /**
     * Address, setting and whether it was chosen for this project, has milestones; then the type asked
     * for, what the menu shows, what is saved.
     */
    public static function visits(): array
    {
        return [
            'never chosen' => [[], ['milestones', false], true, 'milestone', 'milestones', []],
            'never chosen, no milestones' => [[], ['milestones', false], false, '', 'todos', ['todos']],
            'subtasks chosen elsewhere, no milestones' => [[], ['subtasks', false], false, '', 'subtasks', []],
            'milestones only chosen here, no milestones' => [[], ['milestones', true], false, 'milestone', 'milestones', []],
            'to-dos chosen' => [[], ['todos', true], true, '', 'todos', []],
            'to-dos chosen, the view\'s own type in the address' => [['type' => 'milestone'], ['todos', true], true, '', 'todos', []],
            'a type picked' => [['type' => 'bug'], ['milestones', false], false, 'bug', 'milestones', []],
            'old link' => [['showTasks' => 'true'], ['milestones', false], false, '', 'subtasks', []],
        ];
    }

    /**
     * @dataProvider visits
     */
    public function test_the_rows_follow_the_settings(array $address, array $setting, bool $hasMilestones, string $askedType, string $shown, array $saved): void
    {
        [$assigned, $rowsType, $linksType, $savedShows] = $this->visit($address, $setting, $hasMilestones);

        $this->assertSame($askedType, $rowsType);
        $this->assertSame($shown, $assigned['timelineView']['show']);
        $this->assertSame($saved, $savedShows);
        $this->assertSame($address['type'] ?? 'milestone', $linksType, 'The tabs keep the view\'s own type, or the Calendar would list every to-do.');
    }

    /** @return array{array<string, mixed>, string, string, list<string>} */
    private function visit(array $address, array $setting, bool $hasMilestones): array
    {
        session(['currentProject' => 5]);
        $assigned = [];
        $rowsType = $linksType = '';
        $saved = [];

        $tpl = $this->createMock(Template::class);
        $tpl->method('assign')->willReturnCallback(function (string $name, mixed $value) use (&$assigned): void {
            $assigned[$name] = $value;
        });
        $tpl->method('display')->willReturn(new Response);

        $tickets = $this->createMock(TicketService::class);
        $tickets->method('normalizeRoadmapParams')->willReturnCallback(fn (array $params): array => $params + ['type' => 'milestone']);
        $tickets->method('getTicketTemplateAssignments')->willReturnCallback(function (array $params) use (&$linksType, $hasMilestones): array {
            $linksType = $params['type'];

            return ['searchCriteria' => ['type' => $params['type']], 'milestones' => $hasMilestones ? [(object) ['id' => 1]] : [], 'allTicketStates' => []];
        });
        $tickets->method('getAllMilestones')->willReturnCallback(function (array $criteria) use (&$rowsType): array {
            $rowsType = $criteria['type'];

            return [(object) ['id' => 9, 'type' => 'task', 'status' => 3]];
        });
        $tickets->method('getBulkMilestoneProgress')->willReturnArgument(0);

        $settings = $this->createMock(TimelineViewSettings::class);
        $settings->method('getForCurrentUser')->willReturn(['show' => $setting[0], 'finished' => true, 'lines' => true, 'chosen' => $setting[1]]);
        $settings->method('saveForCurrentUser')->willReturnCallback(function (int $projectId, mixed $show) use (&$saved): bool {
            $saved[] = $show;

            return true;
        });

        $class = new \ReflectionClass(Roadmap::class);
        $controller = $class->newInstanceWithoutConstructor();
        foreach (['tpl' => $tpl, 'ticketService' => $tickets, 'timelineViewSettings' => $settings] as $name => $value) {
            $class->getProperty($name)->setValue($controller, $value);
        }
        $controller->get($address);

        return [$assigned, $rowsType, $linksType, $saved];
    }
}
