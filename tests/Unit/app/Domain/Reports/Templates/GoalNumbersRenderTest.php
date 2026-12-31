<?php

declare(strict_types=1);

namespace Unit\app\Domain\Reports\Templates;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Unit\TestCase;

/**
 * The goal numbers on the Logic Model and Impact Journey pages of the stakeholder report. They end
 * up with a funder, so they are what was recorded, never the target.
 */
final class GoalNumbersRenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        app()->instance(Plugins::class, $this->createConfiguredMock(Plugins::class, ['getEnabledPluginPaths' => []]));
        app()->instance(PermissionService::class, $this->createConfiguredMock(PermissionService::class, ['currentUserCan' => true]));
    }

    public function test_the_journey_prints_what_was_delivered_and_not_the_target(): void
    {
        $html = $this->journey([$this->goal(1, 240, 300), $this->goal(2, 47, 40)]);

        $this->assertStringContainsString('data-active-lens="progress"', $html);
        $this->assertStringContainsString('data-impact-lbl="240 delivered"', $html);
        $this->assertStringContainsString('data-impact-fill="80"', $html);
        $this->assertStringContainsString('data-impact-lbl="47 delivered"', $html);
        $this->assertStringNotContainsString('This is what we delivered', $html);
    }

    public function test_the_difference_made_never_opens_while_its_button_is_off(): void
    {
        foreach (['progress' => 0.0, 'impact' => null] as $lens => $second) {
            $data = $this->data([$this->goal(1, 100, 100), $this->goal(2, $second, 100)]);
            // Both goals belong to the first item: together they are not at their target.
            $data['logicModel']['projectLinks'] = [1 => array_merge(...array_values($data['logicModel']['projectLinks']))];
            $html = view('reports::partials.stakeholder.page-impact-journey', $data)->render();

            $this->assertStringContainsString('data-active-lens="'.$lens.'"', $html);
            $this->assertSame($lens === 'impact', str_contains($html, 'This is what we delivered'));
            $this->assertDoesNotMatchRegularExpression('/data-lens-target="impact"\s+disabled/', $html);
        }
    }

    public function test_shares_are_only_shown_for_values_that_add_up(): void
    {
        $render = function (string $unit, string $source = 'today', string $status = 'status_atrisk'): string {
            $data = $this->data([$this->goal(1, 100, 200), ['projectId' => 4, 'status' => $status, 'valueSource' => $source] + $this->goal(2, 50, 90, 0, $unit)]);
            $data['logicModel']['projectMeta'][4] = ['name' => 'Summer Program', 'type' => 'program'];

            return $this->text(view('reports::partials.stakeholder.page-lm', $data + ['report' => []])->render());
        };

        $this->assertStringContainsString('67%', $render('number'));
        // Shares or not, the badge says that somebody is at risk; without a mark it is in progress.
        $this->assertStringContainsString('Producing · Outputs at risk', $render('number'));
        $this->assertStringContainsString('Producing · Outputs in progress', $render('number', 'today', ''));
        // The line and its label say the same: only a program at risk is "critical".
        $this->assertMatchesRegularExpression("/Critical: Summer Program [^.]*at 33% of output, it's the driver/", $render('number'));
        $this->assertMatchesRegularExpression('/Watch: Summer Program [^.]*at 33% of output, low concern/', $render('number', 'today', ''));
        $this->assertStringContainsString('100%', $render('number', 'start'));
        $mixed = $render('percent');
        $this->assertStringNotContainsString('67%', $mixed);
        $this->assertStringNotContainsString('linked to a program yet', $mixed);
        $this->assertStringContainsString('Producing · Outputs at risk', $mixed);
        $this->assertStringContainsString('Summer Program', $mixed);
    }

    public function test_the_breakdown_names_only_projects_the_reader_can_open(): void
    {
        app()->instance(PermissionService::class, $this->createConfiguredMock(PermissionService::class, ['currentUserCan' => false]));
        $data = $this->data([['projectId' => 5, 'projectType' => 'project', 'programId' => 3, 'programType' => 'program'] + $this->goal(1, 100, 200)]);
        $data['logicModel']['projectMeta'] = [5 => ['name' => 'Reading Clubs', 'programName' => 'Riverside Reads']];
        $text = $this->text(view('reports::partials.stakeholder.page-lm', $data + ['report' => []])->render());

        $this->assertStringContainsString('Riverside Reads', $text);
        $this->assertStringNotContainsString('Reading Clubs', $text);
    }

    public function test_the_logic_model_page_shows_every_goal_and_the_program_by_its_name(): void
    {
        $text = $this->text(view('reports::partials.stakeholder.page-lm', $this->data([
            $this->goal(1, 66, 80, 35, 'percent'),
            ['status' => 'status_miss'] + $this->goal(2, 10, 80),
        ]) + ['report' => []])->render());

        $this->assertStringContainsString('Item 1 66% so far on track', $text);
        $this->assertStringContainsString('Item 2 10 so far at risk', $text);
        $this->assertStringContainsString('Riverside Reads is the only program on the outputs here', $text);
        $this->assertStringNotContainsString('Literacy Grant', $text);
    }

    private function journey(array $goals): string
    {
        return view('reports::partials.stakeholder.page-impact-journey', $this->data($goals))->render();
    }

    /**
     * One output per goal, all on the goal board of a program under a strategy.
     */
    private function data(array $goals): array
    {
        $ids = array_column($goals, 'id');

        return ['hasLM' => true, 'scope' => 'strategy', 'logicModel' => [
            'canvasId' => 5,
            'coverageMatrix' => ['stages' => [
                'outputs' => ['items' => array_map(fn (int $id): array => ['id' => $id, 'description' => 'Item '.$id], $ids)],
                'impact' => ['items' => [['id' => 90, 'description' => 'Every child reads']]],
            ]],
            'projectLinks' => array_combine($ids, array_map(fn (int $id): array => [['linked_entity_type' => 'goal', 'linked_entity_id' => $id]], $ids)),
            'linkedGoals' => array_combine($ids, $goals),
            'projectMeta' => [3 => ['name' => 'Riverside Reads', 'type' => 'program', 'programName' => 'Literacy Grant', 'programType' => 'strategy']],
        ]];
    }

    private function goal(int $id, ?float $value, float $target, float $start = 0, string $unit = 'number'): array
    {
        return [
            'id' => $id, 'title' => 'Goal '.$id, 'metricType' => $unit, 'startValue' => $start, 'currentValue' => $value, 'endValue' => $target,
            'status' => 'status_ontrack', 'projectId' => 3, 'projectType' => 'program', 'programId' => 2, 'programType' => 'strategy',
            'snapshots' => $value === null ? [] : [['value' => $value, 'date' => '2026-06-30']],
        ];
    }

    private function text(string $html): string
    {
        return trim((string) preg_replace('/\s+/', ' ', strip_tags($html)));
    }
}
