<?php

declare(strict_types=1);

namespace Unit\app\Domain\Reports\Templates;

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

        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);
    }

    public function test_the_journey_prints_what_was_delivered_and_not_the_target(): void
    {
        $html = $this->journey([$this->goal(1, 240, 300), $this->goal(2, 47, 40)]);

        $this->assertStringContainsString('data-active-lens="progress"', $html);
        $this->assertStringContainsString('data-impact-lbl="240 delivered"', $html);
        $this->assertStringContainsString('data-impact-fill="80"', $html);
        $this->assertStringContainsString('data-impact-lbl="47 delivered"', $html);
        $this->assertStringNotContainsString('300 delivered', $html);
        $this->assertStringNotContainsString('This is what we delivered', $html);
    }

    public function test_the_difference_made_opens_once_every_measured_goal_is_there(): void
    {
        $html = $this->journey([$this->goal(1, 300, 300), $this->goal(2, 0, 0, 8), $this->goal(3, null, 50)]);

        $this->assertStringContainsString('data-active-lens="impact"', $html);
        $this->assertStringContainsString('This is what we delivered', $html);
        $this->assertStringContainsString('no value recorded', $html);
    }

    public function test_the_difference_made_never_opens_while_its_button_is_off(): void
    {
        foreach (['progress' => 0.0, 'impact' => null] as $lens => $second) {
            $data = $this->data([$this->goal(1, 100, 100), $this->goal(2, $second, 100)]);
            // Both goals belong to the first item: together they are not at their target.
            $data['logicModel']['projectLinks'] = [1 => array_merge(...array_values($data['logicModel']['projectLinks']))];
            $html = view('reports::partials.stakeholder.page-impact-journey', $data)->render();

            $this->assertStringContainsString('data-active-lens="'.$lens.'"', $html);
            $this->assertDoesNotMatchRegularExpression('/data-lens-target="impact"\s+disabled/', $html);
        }
    }

    public function test_shares_are_only_shown_for_values_that_add_up(): void
    {
        $render = function (string $unit): string {
            $data = $this->data([$this->goal(1, 100, 200), ['projectId' => 4, 'status' => 'status_atrisk'] + $this->goal(2, 50, 90, 0, $unit)]);
            $data['logicModel']['projectMeta'][4] = ['name' => 'Summer Program', 'type' => 'program'];

            return $this->text(view('reports::partials.stakeholder.page-lm', $data + ['report' => []])->render());
        };

        $this->assertStringContainsString('67%', $render('number'));
        $mixed = $render('percent');
        $this->assertStringNotContainsString('67%', $mixed);
        $this->assertStringNotContainsString('of output', $mixed);
        $this->assertStringNotContainsString('linked to a program yet', $mixed);
        $this->assertStringContainsString('Producing · Outputs at risk', $mixed);
        $this->assertStringContainsString('Summer Program', $mixed);
    }

    public function test_progress_counts_from_the_start_value(): void
    {
        $html = $this->journey([$this->goal(1, 58, 70, 41, 'percent')]);

        $this->assertStringContainsString('59% of the way', $html);
        $this->assertStringContainsString('data-progress-fill="59"', $html);
    }

    public function test_a_start_value_is_not_called_a_result(): void
    {
        $html = $this->journey([['valueSource' => 'start'] + $this->goal(1, 41, 70, 41, 'percent')]);

        $this->assertStringContainsString('data-progress-lbl="Start 41%"', $html);
        $this->assertStringNotContainsString('41% so far', $html);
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

    /**
     * @param  list<array<string, mixed>>  $goals
     */
    private function journey(array $goals): string
    {
        return view('reports::partials.stakeholder.page-impact-journey', $this->data($goals))->render();
    }

    /**
     * One output per goal, all on the goal board of a program under a strategy.
     *
     * @param  list<array<string, mixed>>  $goals
     * @return array<string, mixed>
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

    /**
     * @return array<string, mixed>
     */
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
