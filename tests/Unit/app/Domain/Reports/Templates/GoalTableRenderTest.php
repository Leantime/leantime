<?php

namespace Unit\app\Domain\Reports\Templates;

use Leantime\Core\Plugins\Plugins;
use Unit\TestCase;

/**
 * The status report's Goals & KPIs metric cell renders the goal values in the
 * unit the goal board uses. Internal type names are not user-facing units.
 */
class GoalTableRenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // View discovery otherwise asks the plugin repository which plugin paths exist.
        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);
    }

    public function test_metric_cell_uses_units_for_number_and_percent_and_preserves_other_types(): void
    {
        $html = view('reports::partials.goalTable', [
            'goals' => [
                $this->goal('Number goal', 'number', 58.0, 100.0),
                $this->goal('Percent goal', 'percent', 41.0, 60.0),
                $this->goal('Currency goal', 'currency', 25.5, 100.0),
            ],
            'showProjects' => false,
            'emptyText' => 'No goals',
            'tpl' => new class
            {
                public function escape(?string $content): string
                {
                    return htmlspecialchars((string) $content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                }
            },
        ])->render();

        $numberRow = $this->rowHtml($html, 'Number goal');
        $this->assertStringContainsString('<strong>58</strong>', $numberRow);
        $this->assertStringContainsString('of 100', $numberRow);
        $this->assertStringNotContainsString('100 number', $numberRow);

        $percentRow = $this->rowHtml($html, 'Percent goal');
        $this->assertStringContainsString('<strong>41%</strong>', $percentRow);
        $this->assertStringContainsString('of 60%', $percentRow);
        $this->assertStringNotContainsString('60% percent', $percentRow);
        $this->assertStringNotContainsString('60 percent', $percentRow);

        // Currency is outside this bug's scope: the existing presentation is unchanged.
        $currencyRow = $this->rowHtml($html, 'Currency goal');
        $this->assertStringContainsString('<strong>25.5</strong>', $currencyRow);
        $this->assertStringContainsString('of 100 currency', $currencyRow);
    }

    private function rowHtml(string $html, string $title): string
    {
        preg_match_all('/<tr>.*?<\/tr>/s', $html, $matches);
        foreach ($matches[0] as $row) {
            if (str_contains($row, $title)) {
                return $row;
            }
        }

        $this->fail('Goal row not rendered: '.$title);
    }

    private function goal(string $title, string $metricType, float $currentValue, float $endValue): object
    {
        return (object) [
            'title' => $title,
            'status' => 'status_ontrack',
            'setting' => '',
            'metricType' => $metricType,
            'currentValue' => $currentValue,
            'endValue' => $endValue,
            'goalProgress' => 50,
            'childGoalCount' => 0,
            'milestoneHeadline' => null,
        ];
    }
}
