<?php

declare(strict_types=1);

namespace Unit\app\Domain\Reports\Templates;

use Leantime\Core\Plugins\Plugins;
use Unit\TestCase;

/**
 * "What the team is saying" on the first page of the strategy and program report.
 */
final class OverviewUpdatesRenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);
    }

    public function test_the_updates_of_the_projects_below_are_shown_with_their_names(): void
    {
        $text = $this->overview([
            5 => [$this->update('Spring clubs are done.', '2026-06-16'), $this->update('Older news.', '2026-05-01')],
            4 => [$this->update('All volunteers are trained.', '2026-03-31')],
        ], [4 => 'Volunteer Tutors', 5 => 'Reading Clubs']);

        $this->assertMatchesRegularExpression('/Riverside Reads — Own note\\..*Reading Clubs — Spring clubs are done\\..*Volunteer Tutors — All volunteers are trained\\./', $text);
        $this->assertStringNotContainsString('Older news', $text);
        $this->assertStringNotContainsString('No status updates yet', $text);
    }

    public function test_an_update_of_a_project_the_reader_may_not_see_is_left_out(): void
    {
        $text = $this->overview([4 => [$this->update('Secret plans.', '2026-06-16')]], []);

        $this->assertStringNotContainsString('Secret plans', $text);
    }

    public function test_an_update_reads_as_plain_text(): void
    {
        $text = $this->overview([5 => [(object) ['text' => '<p>Tom &amp; Ana&nbsp;are back.</p><p>Doors open at 5.</p>', 'date' => '2026-06-16 16:00:00']]], [5 => 'Reading Clubs']);

        $this->assertStringContainsString('Tom &amp; Ana are back. Doors open at 5.', $text);
    }

    public function test_more_than_six_are_counted(): void
    {
        $updates = array_fill(1, 8, [$this->update('Fine.', '2026-06-16')]);

        $this->assertStringContainsString('+ 3 more', $this->overview($updates, array_fill(1, 8, 'A project')));
    }

    public function test_a_project_at_risk_is_named(): void
    {
        $text = $this->overview([], [], ['statusAlerts' => [(object) ['name' => 'Family Nights', 'latestStatus' => 'yellow']]]);

        $this->assertStringContainsString('Family Nights at risk', $text);
    }

    /**
     * @param  array<int, list<object>>  $updates
     * @param  array<int, string>  $names
     * @param  array<string, list<object>>  $needsAttention
     */
    private function overview(array $updates, array $names, array $needsAttention = []): string
    {
        $html = view('reports::partials.stakeholder.page-overview', [
            'scope' => 'program', 'subject' => 'Riverside Reads', 'hasLM' => false, 'logicModel' => null,
            'completedCount' => 0, 'completedDelta' => 0, 'goalsOnTrack' => 0, 'goalsTotal' => 0, 'overdueCount' => 0, 'hoursLogged' => 0.0,
            'needsAttn' => $needsAttention, 'stats' => [], 'goalsGroup' => [], 'programRows' => [], 'programUpdates' => [],
            'strategyUpdates' => [3 => [$this->update('Own note.', '2026-01-01')]],
            'report' => [
                'statusUpdates' => $updates,
                'summaries' => array_map(fn (int $id, string $name): object => (object) ['id' => $id, 'name' => $name], array_keys($names), $names),
            ],
        ])->render();

        return trim((string) preg_replace('/\s+/', ' ', strip_tags($html)));
    }

    private function update(string $text, string $date): object
    {
        return (object) ['text' => '<p>'.$text.'</p>', 'date' => $date.' 16:00:00'];
    }
}
