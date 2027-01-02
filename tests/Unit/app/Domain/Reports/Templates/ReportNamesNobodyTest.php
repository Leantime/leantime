<?php

namespace Unit\app\Domain\Reports\Templates;

use Leantime\Core\Plugins\Plugins;
use Leantime\Core\Resources\Models\PersonAllocation;
use Leantime\Core\Resources\Models\ResourceSummary;
use Unit\TestCase;

/**
 * The strategy and program report goes to boards and funders: it shows the hours of the team, not
 * who has too much or too little to do.
 */
final class ReportNamesNobodyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // View discovery otherwise asks the plugin repository which plugin paths exist.
        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);
    }

    /**
     * @dataProvider scopes
     */
    public function test_capacity_is_shown_in_hours_without_names(string $scope, bool $showsOverplanned): void
    {
        $people = [
            new PersonAllocation(1, 1, 'Maya Chen', 40.0, [7 => 12.4]),
            new PersonAllocation(2, 2, 'Priya Nair', 20.0, [7 => 25.0]),
        ];

        $html = view('reports::partials.stakeholder.page-resources', [
            'scope' => $scope,
            'projectId' => 5,
            'logicModel' => null,
            'hasLM' => false,
            'report' => ['summaries' => [7 => (object) ['id' => 7, 'name' => 'Book fair']]],
            'resourceSummary' => new ResourceSummary([7], $people, [], [], 60.0, 37.4, 0.0, 0.0),
            'capacityAnalysis' => null,
            'programMeta' => [],
            'programChildMap' => [],
            'capacityByProgram' => null,
        ])->render();

        $this->assertStringContainsString('About 28 hours a week are open', $html);
        $this->assertSame($showsOverplanned, str_contains($html, 'About 5 hours a week are planned beyond'));
        $this->assertStringNotContainsString('Maya', $html);
        $this->assertStringNotContainsString('Priya', $html);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function scopes(): array
    {
        return ['program report' => ['program', true], 'strategy report' => ['strategy', false]];
    }
}
