<?php

namespace Unit\app\Domain\Reports\Templates;

use Leantime\Core\Plugins\Plugins;
use Unit\TestCase;

/**
 * The status report's Goals & KPIs metric cell renders the goal values in the
 * unit the goal board uses. Internal type names are not user-facing units.
 */
final class GoalTableRenderTest extends TestCase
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
        $html = $this->renderGoals([
            $this->goal('Number goal', 'number', 58.0, 100.0),
            $this->goal('Percent goal', 'percent', 41.0, 60.0),
            $this->goal('Currency goal', 'currency', 25.5, 100.0),
            $this->goal('Escaped type goal', 'custom<script>alert(1)</script>', 1.0, 2.0),
        ]);

        $numberRow = $this->rowHtml($html, 'Number goal');
        $this->assertStringContainsString('<strong>58</strong>', $numberRow);
        $this->assertStringContainsString('of 100', $numberRow);
        $this->assertStringNotContainsString('100 number', $numberRow);

        $percentRow = $this->rowHtml($html, 'Percent goal');
        $this->assertStringContainsString('<strong>41%</strong>', $percentRow);
        $this->assertStringContainsString('of 60%', $percentRow);
        $this->assertStringNotContainsString('60% percent', $percentRow);
        $this->assertStringNotContainsString('60 percent', $percentRow);

        $currencyRow = $this->rowHtml($html, 'Currency goal');
        $this->assertStringContainsString('<strong>$25.5</strong>', $currencyRow);
        $this->assertStringContainsString('of $100</span>', $currencyRow);
        $this->assertStringNotContainsString('currency', $currencyRow);

        $escapedTypeRow = $this->rowHtml($html, 'Escaped type goal');
        $this->assertStringNotContainsString('<script>', $escapedTypeRow);
    }

    public function test_currency_prefix_is_translated(): void
    {
        $language = app(\Leantime\Core\Language::class);
        $language->setLanguage('de-DE');

        try {
            $html = $this->renderGoals([
                $this->goal('Translated currency goal', 'currency', 25.5, 100.0),
            ]);

            $currencyRow = $this->rowHtml($html, 'Translated currency goal');
            $this->assertStringContainsString('<strong>€25.5</strong>', $currencyRow);
            $this->assertStringContainsString('of €100</span>', $currencyRow);
        } finally {
            $language->setLanguage('en-US');
        }
    }

    /**
     * @dataProvider emptyMetricTypeProvider
     */
    public function test_empty_metric_type_does_not_emit_trailing_space(?string $metricType): void
    {
        $html = $this->renderGoals([
            $this->goal('Legacy type goal', $metricType, 7.0, 10.0),
        ]);

        $legacyTypeRow = $this->rowHtml($html, 'Legacy type goal');
        $this->assertStringContainsString('<strong>7</strong>', $legacyTypeRow);
        $this->assertStringContainsString('<span class="tw-opacity-60">of 10</span>', $legacyTypeRow);
    }

    public static function emptyMetricTypeProvider(): array
    {
        return [
            'empty string' => [''],
            'null' => [null],
        ];
    }

    public function test_missing_metric_type_acts_like_number(): void
    {
        $goal = $this->goal('Missing type goal', 'number', 9.0, 10.0);
        unset($goal->metricType);

        $html = $this->renderGoals([$goal]);

        $missingTypeRow = $this->rowHtml($html, 'Missing type goal');
        $this->assertStringContainsString('<strong>9</strong>', $missingTypeRow);
        $this->assertStringContainsString('<span class="tw-opacity-60">of 10</span>', $missingTypeRow);
    }

    private function renderGoals(array $goals): string
    {
        return view('reports::partials.goalTable', [
            'goals' => $goals,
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

    private function goal(string $title, ?string $metricType, float $currentValue, float $endValue): object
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
