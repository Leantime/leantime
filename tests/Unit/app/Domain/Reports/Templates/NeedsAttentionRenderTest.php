<?php

namespace Unit\app\Domain\Reports\Templates;

use Leantime\Core\Plugins\Plugins;
use Unit\TestCase;

/**
 * The status report's Needs attention goal metrics use the same units as the goal board.
 */
final class NeedsAttentionRenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);
    }

    public function test_goal_metrics_use_board_units_and_preserve_custom_type_fallback(): void
    {
        $missingMetricGoal = $this->goal('Missing attention', 'number', 9.0, 10.0);
        unset($missingMetricGoal->metricType);

        $html = view('reports::partials.needsAttention', [
            'needsAttention' => [
                'statusAlerts' => [],
                'staleProjects' => [],
                'overdueMilestones' => [],
                'goalsAtRisk' => [
                    $this->goal('Number attention', 'number', 58.0, 100.0),
                    $this->goal('Percent attention', 'percent', 41.0, 60.0),
                    $this->goal('Currency attention', 'currency', 25.5, 100.0),
                    $this->goal('Empty attention', '', 7.0, 10.0),
                    $this->goal('Null attention', null, 8.0, 10.0),
                    $missingMetricGoal,
                    $this->goal('Custom attention', 'custom', 1.0, 2.0),
                ],
            ],
            'showProjects' => false,
        ])->render();

        $text = $this->visibleText($html);
        $this->assertMatchesRegularExpression('/Number attention .+\\(58 of 100\\)/', $text);
        $this->assertStringNotContainsString('100 number', $text);
        $this->assertMatchesRegularExpression('/Percent attention .+\\(41% of 60%\\)/', $text);
        $this->assertStringNotContainsString('60 percent', $text);
        $this->assertMatchesRegularExpression('/Currency attention .+\\(\\$25\\.5 of \\$100\\)/', $text);
        $this->assertStringNotContainsString('100 currency', $text);
        $this->assertMatchesRegularExpression('/Empty attention .+\\(7 of 10\\)/', $text);
        $this->assertMatchesRegularExpression('/Null attention .+\\(8 of 10\\)/', $text);
        $this->assertMatchesRegularExpression('/Missing attention .+\\(9 of 10\\)/', $text);
        $this->assertMatchesRegularExpression('/Custom attention .+\\(1 of 2 custom\\)/', $text);
    }

    private function visibleText(string $html): string
    {
        return preg_replace('/\s+/', ' ', strip_tags($html)) ?? '';
    }

    private function goal(string $title, ?string $metricType, float $currentValue, float $endValue): object
    {
        return (object) [
            'title' => $title,
            'status' => 'status_atrisk',
            'metricType' => $metricType,
            'currentValue' => $currentValue,
            'endValue' => $endValue,
        ];
    }
}
