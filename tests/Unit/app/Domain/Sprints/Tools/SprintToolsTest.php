<?php

namespace Unit\app\Domain\Sprints\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Sprints\Models\Sprints as Sprint;
use Leantime\Domain\Sprints\Services\Sprints;
use Leantime\Domain\Sprints\Tools\CreateSprintTool;
use Leantime\Domain\Sprints\Tools\DeleteSprintTool;
use Leantime\Domain\Sprints\Tools\EditSprintTool;
use Leantime\Domain\Sprints\Tools\GetSprintsTool;
use Leantime\Domain\Sprints\Tools\GetSprintTool;
use Leantime\Domain\Sprints\Tools\SprintText;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Tools\FindTasksTool;
use Unit\TestCase;

/**
 * The sprint tools wrap the Sprints service's @api methods. Permissions, dates and the sprint's
 * real project are the service's job.
 */
final class SprintToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private function sprint(int $id, string $name, string $start, string $end, bool $inherited = false): Sprint
    {
        $sprint = new Sprint;
        $sprint->id = $id;
        $sprint->name = $name;
        $sprint->projectId = 9;
        $sprint->startDate = $start;
        $sprint->endDate = $end;
        $sprint->isInherited = $inherited;

        return $sprint;
    }

    private function days(int $offset): string
    {
        return dtHelper()->dbNow()->addDays($offset)->format('Y-m-d').' 12:00:00';
    }

    public function test_sprints_are_listed_as_current_upcoming_or_finished(): void
    {
        $sprints = $this->make(Sprints::class, ['getAllSprints' => fn (): array => [
            $this->sprint(3, 'Next', $this->days(10), $this->days(20)),
            $this->sprint(2, 'Now', $this->days(-3), $this->days(3), inherited: true),
            $this->sprint(1, 'Done', $this->days(-30), $this->days(-20)),
        ]]);

        $text = (string) (new GetSprintsTool($sprints))->handle(new Request(['projectId' => 9]))->content();

        $this->assertMatchesRegularExpression('/#3 Next · .* · upcoming/', $text);
        $this->assertMatchesRegularExpression('/#2 Now · .* · current · from the program; reading or changing it needs access to the program/', $text);
        $this->assertMatchesRegularExpression('/#1 Done · .* · finished/', $text);

        $this->assertTrue((new GetSprintsTool($sprints))->handle(new Request(['projectId' => 'nine']))->isError());
    }

    public function test_a_sprint_says_whether_it_is_on_track(): void
    {
        $today = dtHelper()->dbNow()->format('Y-m-d');
        $burndown = [
            ['date' => dtHelper()->dbNow()->subDay()->format('Y-m-d'), 'plannedNum' => 10, 'actualNum' => 10],
            ['date' => $today, 'plannedNum' => 5, 'actualNum' => 8],
            ['date' => dtHelper()->dbNow()->addDay()->format('Y-m-d'), 'plannedNum' => 0, 'actualNum' => ''],
        ];
        $running = $this->sprint(2, 'Now', $this->days(-1), $this->days(1));

        $this->assertSame('Started with 10 to-dos. 8 still open, where an even pace would have 5 open: behind by 3 to-dos.', SprintText::progress($running, $burndown));

        $burndown[1]['actualNum'] = 4;
        $this->assertStringEndsWith('on track.', SprintText::progress($running, $burndown));

        $tool = new GetSprintTool($this->make(Sprints::class, [
            'getSprint' => fn (int $id): Sprint|false => $id === 2 ? $running : false,
            'getSprintBurndown' => fn (): array => $burndown,
        ]));
        $text = (string) $tool->handle(new Request(['id' => 2]))->content();
        $this->assertStringContainsString('#2 Now', $text);
        $this->assertStringContainsString('on track', $text);
        $this->assertSame('There is no sprint with ID 99.', (string) $tool->handle(new Request(['id' => 99]))->content());
    }

    /**
     * A start count of 0 means no daily snapshot (not taken yet, or a program sprint whose to-dos
     * live in its projects), never "the sprint is empty". An upcoming sprint says when it starts.
     */
    public function test_progress_never_calls_a_sprint_without_a_snapshot_empty(): void
    {
        $running = $this->sprint(2, 'Now', $this->days(-1), $this->days(1));
        $noSnapshot = [['date' => dtHelper()->dbNow()->format('Y-m-d'), 'plannedNum' => 0, 'actualNum' => 0]];

        $this->assertSame('There is no daily snapshot for this sprint yet, so there is no burndown.', SprintText::progress($running, $noSnapshot));
        $this->assertSame('There is no daily snapshot for this sprint yet, so there is no burndown.', SprintText::progress($running, []));

        // A finished sprint with work left is behind, whatever its last chart point says.
        $finished = $this->sprint(1, 'Done', $this->days(-3), $this->days(-2));
        $lastRows = [
            ['date' => dtHelper()->dbNow()->subDays(3)->format('Y-m-d'), 'plannedNum' => 10, 'actualNum' => 10],
            ['date' => dtHelper()->dbNow()->subDays(2)->format('Y-m-d'), 'plannedNum' => 5, 'actualNum' => 1],
        ];
        $this->assertStringEndsWith('an even pace would have 0 open: behind by 1 to-dos.', SprintText::progress($finished, $lastRows));

        $upcoming = $this->sprint(3, 'Next', $this->days(10), $this->days(20));
        $this->assertSame('Starts on '.SprintText::day($upcoming->startDate).'.', SprintText::progress($upcoming, $noSnapshot));
    }

    public function test_create_passes_the_values_and_returns_the_services_refusal(): void
    {
        $created = [];
        $tool = new CreateSprintTool($this->make(Sprints::class, ['addSprint' => function (array $values) use (&$created): int {
            $created[] = $values;
            if ($values['endDate'] < $values['startDate']) {
                throw new ValidationException(['endDate' => ['The last day can\'t be before the first day.']], 'The last day can\'t be before the first day.');
            }

            return 12;
        }]));

        $this->assertSame('Created sprint #12 in project 9.', (string) $tool->handle(new Request(['projectId' => 9, 'name' => 'Sprint 12', 'startDate' => '2026-12-21', 'endDate' => '2027-01-03']))->content());
        $this->assertSame(['projectId' => 9, 'name' => 'Sprint 12', 'startDate' => '2026-12-21', 'endDate' => '2027-01-03'], $created[0]);
        $this->assertSame('The last day can\'t be before the first day.', (string) $tool->handle(new Request(['projectId' => 9, 'name' => 'Back', 'startDate' => '2026-12-21', 'endDate' => '2026-12-01']))->content());

        foreach ([
            ['projectId' => 9, 'name' => ['Sprint'], 'startDate' => '2026-12-21', 'endDate' => '2026-12-31'],
            ['name' => 'No project', 'startDate' => '2026-12-21', 'endDate' => '2026-12-31'],
        ] as $bad) {
            $this->assertTrue($tool->handle(new Request($bad))->isError(), json_encode($bad));
        }
        $this->assertCount(2, $created);
    }

    public function test_edit_passes_only_the_given_fields_and_returns_the_services_refusal(): void
    {
        $calls = [];
        $tool = new EditSprintTool($this->make(Sprints::class, ['patch' => function (int $id, array $params) use (&$calls): bool {
            $calls[] = [$id, $params];
            if (($params['endDate'] ?? '') === '2026-12-01') {
                throw new ValidationException(['endDate' => ['The last day can\'t be before the first day.']], 'The last day can\'t be before the first day.');
            }

            return $id === 2;
        }]));

        $this->assertSame('Saved sprint #2.', (string) $tool->handle(new Request(['id' => 2, 'name' => 'Launch week']))->content());
        $this->assertSame([2, ['name' => 'Launch week']], $calls[0]);
        $this->assertSame('The last day can\'t be before the first day.', (string) $tool->handle(new Request(['id' => 2, 'endDate' => '2026-12-01']))->content());
        $this->assertSame('There is no sprint with ID 99.', (string) $tool->handle(new Request(['id' => 99, 'name' => 'x']))->content());
        $this->assertSame('Give at least one of name, startDate or endDate.', (string) $tool->handle(new Request(['id' => 2]))->content());
    }

    public function test_delete_finds_the_sprint_first_and_keeps_its_to_dos(): void
    {
        $deleted = [];
        $service = $this->make(Sprints::class, [
            'getSprint' => fn (int $id): Sprint|false => match ($id) {
                2 => $this->sprint(2, 'Now', '2026-12-14 00:00:00', '2026-12-27 23:59:59'),
                7 => throw new AuthorizationException('You don\'t have permission to do this.'),
                default => false,
            },
            'deleteSprint' => function (int $id) use (&$deleted): void {
                $deleted[] = $id;
            },
        ]);
        $tool = new DeleteSprintTool($service);

        $unconfirmed = $tool->handle(new Request(['id' => 2]));
        $this->assertStringStartsWith('Nothing was deleted.', (string) $unconfirmed->content());
        $this->assertSame([], $deleted);

        $this->assertSame('Deleted sprint #2. Its to-dos are kept, without a sprint.', (string) $tool->handle(new Request(['id' => 2, 'confirm' => true]))->content());
        $this->assertTrue($tool->handle(new Request(['id' => 99, 'confirm' => true]))->isError());
        $this->assertTrue($tool->handle(new Request(['id' => 7, 'confirm' => true]))->isError());
        $this->assertSame([2], $deleted);
        $this->assertStringContainsString('Nothing is deleted without confirm: true.', $tool->description());
    }

    public function test_descriptions_state_facts_without_naming_tools(): void
    {
        $service = $this->make(Sprints::class);
        foreach ([GetSprintsTool::class, GetSprintTool::class, CreateSprintTool::class, EditSprintTool::class, DeleteSprintTool::class] as $class) {
            $tool = new $class($service);
            $text = $tool->description().' '.json_encode($tool->toArray()['inputSchema']);
            $this->assertDoesNotMatchRegularExpression('/\\b(get|create|edit|delete)Sprints?\\b|findTasks|editTask|addTask/', $text, $class);
        }
    }

    public function test_find_tasks_filters_by_sprint(): void
    {
        $criteria = [];
        $tickets = $this->make(Tickets::class, ['getAll' => function ($filters) use (&$criteria): array {
            $criteria[] = $filters;

            return [];
        }]);
        $tool = new FindTasksTool($tickets);

        $tool->handle(new Request(['projectIds' => [9], 'sprintId' => 2]));
        $this->assertSame('2', $criteria[0]['sprint']);

        $this->assertTrue($tool->handle(new Request(['sprintId' => 'backlog']))->isError());
        $this->assertCount(1, $criteria);
    }
}
