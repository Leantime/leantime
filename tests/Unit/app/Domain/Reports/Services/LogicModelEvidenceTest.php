<?php

namespace Unit\app\Domain\Reports\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Leantime\Domain\Reports\Models\ReportPeriod;
use Leantime\Domain\Reports\Services\LogicModelEvidence;
use Leantime\Domain\Reports\Services\ReportEngine;
use Unit\TestCase;

/**
 * Which linked work gives a Logic Model item its status in the stakeholder report, and that the
 * rows, the group's word and the report's verdict agree.
 *
 * Milestones used here: 1 and 2 are done, 3 is started (60%), 4 is open, 5 no longer exists.
 */
final class LogicModelEvidenceTest extends TestCase
{
    /** @var list<int[]> The milestone ids of each lookup */
    private array $lookups = [];

    protected function setUp(): void
    {
        parent::setUp();

        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);
        app()->instance(PermissionService::class, $this->createConfiguredMock(PermissionService::class, ['currentUserCan' => true]));

        $states = [
            1 => ['state' => 'done', 'percentDone' => 100.0, 'completedOn' => CarbonImmutable::parse('2026-11-05 12:00:00', 'UTC')],
            2 => ['state' => 'done', 'percentDone' => 100.0, 'completedOn' => CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC')],
            3 => ['state' => 'started', 'percentDone' => 60.0, 'completedOn' => null],
            4 => ['state' => 'open', 'percentDone' => 0.0, 'completedOn' => null],
        ];
        $engine = $this->createMock(ReportEngine::class);
        $engine->method('getMilestoneStates')->willReturnCallback(function (array $ids) use ($states): array {
            $this->lookups[] = $ids;

            return array_intersect_key($states, array_flip($ids));
        });
        app()->instance(ReportEngine::class, $engine);
    }

    /**
     * @return array<string, array{list<int>, string}>
     */
    public static function milestoneSets(): array
    {
        return [
            'one done' => [[1], 'done'],
            'all done' => [[1, 2], 'done'],
            'done and open' => [[1, 4], 'started'],
            'one started' => [[3], 'started'],
            'one open' => [[4], 'open'],
            'done and deleted' => [[1, 5], 'done'],
        ];
    }

    /**
     * @param  list<int>  $milestoneIds
     *
     * @dataProvider milestoneSets
     */
    public function test_the_milestones_of_an_item_give_one_state(array $milestoneIds, string $state): void
    {
        $evidence = $this->evidenceFor(outputs: [10 => ['100 meals', $this->milestoneLinks(...$milestoneIds)]]);

        $this->assertSame($state, $evidence['milestones'][10]['state']);
    }

    public function test_the_last_milestone_to_finish_gives_the_date(): void
    {
        $evidence = $this->evidenceFor(outputs: [10 => ['100 meals', $this->milestoneLinks(2, 1)]]);

        $this->assertSame('2026-12-01', $evidence['milestones'][10]['completedOn']->format('Y-m-d'));
    }

    public function test_a_deleted_milestone_is_no_evidence(): void
    {
        $evidence = $this->evidenceFor(outputs: [10 => ['100 meals', $this->milestoneLinks(5)]]);

        $this->assertSame([], $evidence['milestones']);
        $this->assertNull($evidence['groups']['outputs']);
    }

    public function test_a_goal_decides_when_an_item_has_both(): void
    {
        $evidence = $this->evidenceFor(
            outputs: [10 => ['100 meals', [...$this->milestoneLinks(1), $this->goalLink(7)]]],
            goals: [7 => $this->goal('status_atrisk')],
        );

        $this->assertSame([7], array_column($evidence['goals'][10], 'id'));
        $this->assertArrayNotHasKey(10, $evidence['milestones']);
        $this->assertNull($evidence['groups']['outputs']);
    }

    public function test_a_goal_in_another_unit_or_without_a_value_decides_too(): void
    {
        foreach ([['metricType' => 'percent'], ['currentValue' => null]] as $overrides) {
            $evidence = $this->evidenceFor(
                outputs: [10 => ['100 meals', [...$this->milestoneLinks(1), $this->goalLink(7)]]],
                goals: [7 => $this->goal('status_ontrack', $overrides)],
            );

            $this->assertSame([7], array_column($evidence['goals'][10], 'id'));
            $this->assertSame([], $evidence['milestones']);
        }
    }

    public function test_a_group_with_only_open_milestones_has_no_evidence(): void
    {
        $open = $this->evidenceFor(outputs: [10 => ['A', $this->milestoneLinks(4)]]);
        $this->assertNull($open['groups']['outputs']);
    }

    public function test_a_group_is_on_track_only_when_every_milestone_is_done(): void
    {
        $evidence = $this->evidenceFor(
            outputs: [10 => ['A', $this->milestoneLinks(1)], 11 => ['B', $this->milestoneLinks(1, 4)]],
        );

        // One lookup for the whole model. Milestone 1 is linked to two items and counts once.
        $this->assertSame([[1, 1, 4]], $this->lookups);
        $this->assertSame(['done' => 1, 'total' => 2, 'verdict' => 'inprogress'], $evidence['groups']['outputs']);
    }

    public function test_a_goal_without_a_program_pulls_a_group_of_done_milestones_down(): void
    {
        $evidence = $this->evidenceFor(
            outputs: [10 => ['A', $this->milestoneLinks(1)], 11 => ['B', [$this->goalLink(7)]]],
            goals: [7 => $this->goal('status_atrisk', ['projectType' => 'strategy'])],
        );

        $this->assertSame('atrisk', $evidence['groups']['outputs']['verdict']);
    }

    /**
     * @return array<string, array{string, list<int>, ?array{verdict: string, onTrack: int, total: int}}>
     */
    public static function verdicts(): array
    {
        return [
            'no goals, all done' => ['unknown', [1, 2], ['verdict' => 'ontrack', 'onTrack' => 2, 'total' => 2]],
            'goals on track, one milestone started' => ['ontrack', [1, 3], ['verdict' => 'inprogress', 'onTrack' => 1, 'total' => 2]],
            'goals at risk stay at risk' => ['atrisk', [1], ['verdict' => 'atrisk', 'onTrack' => 1, 'total' => 1]],
            'nothing started changes nothing' => ['unknown', [4], null],
        ];
    }

    /**
     * @param  list<int>  $milestoneIds  One output per milestone
     * @param  array{verdict: string, onTrack: int, total: int}|null  $expected
     *
     * @dataProvider verdicts
     */
    public function test_the_verdict_is_the_worst_of_goals_and_milestones(string $fromGoals, array $milestoneIds, ?array $expected): void
    {
        $outputs = [];
        foreach ($milestoneIds as $milestoneId) {
            $outputs[100 + $milestoneId] = ['Output '.$milestoneId, $this->milestoneLinks($milestoneId)];
        }
        $logicModel = $this->logicModel($outputs);
        $service = app()->make(LogicModelEvidence::class);

        $this->assertSame($expected, $service->verdictWithMilestones($fromGoals, $logicModel, $service->forLogicModel($logicModel)));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function stages(): array
    {
        return [
            'inputs' => ['inputs', false],
            'activities' => ['activities', true],
            'outputs' => ['outputs', true],
            'outcomes' => ['outcomes', false],
            'impact' => ['impact', false],
        ];
    }

    /**
     * @dataProvider stages
     */
    public function test_a_done_milestone_is_evidence_only_for_what_the_team_does_or_delivers(string $stage, bool $counts): void
    {
        $evidence = app()->make(LogicModelEvidence::class)->forLogicModel([
            'coverageMatrix' => ['stages' => [$stage => ['items' => [['id' => 10, 'description' => 'Same words in every stage']]]]],
            'projectLinks' => [10 => $this->milestoneLinks(1)],
        ]);

        $this->assertSame($counts, isset($evidence['milestones'][10]));
    }

    public function test_a_done_milestone_does_not_prove_an_outcome_on_the_page_or_in_the_header(): void
    {
        $outcome = [20 => ['Children read at grade level', $this->milestoneLinks(1)]];

        $text = $this->renderDeck($this->logicModel([], $outcome));
        $this->assertStringContainsString('Achieving · Outcomes no evidence yet', $text);
        $this->assertStringContainsString('Children read at grade level pending', $text);
        $this->assertStringNotContainsString('milestones done', $text);
        $this->assertStringContainsString('VERDICT Caller verdict', $text);

        // Next to a done output: only the output counts.
        $text = $this->renderDeck($this->logicModel([10 => ['Finished output', $this->milestoneLinks(2)]], $outcome));
        $this->assertStringContainsString('Producing · Outputs on track', $text);
        $this->assertStringContainsString('Achieving · Outcomes no evidence yet', $text);
        $this->assertStringContainsString('from metrics · 1 of 1 items on track', $text);
    }

    public function test_a_goal_still_gives_an_outcome_its_status(): void
    {
        $text = $this->renderDeck($this->logicModel(
            outputs: [],
            outcomes: [20 => ['Children read at grade level', [...$this->milestoneLinks(4), $this->goalLink(7)]]],
            goals: [7 => $this->goal('status_ontrack')],
        ));

        $this->assertStringContainsString('Children read at grade level 5 so far on track', $text);
        $this->assertStringContainsString('Achieving · Outcomes on track', $text);
    }

    public function test_the_header_counts_the_same_goals_as_the_rows(): void
    {
        $logicModel = $this->logicModel(
            outputs: [
                10 => ['A', $this->milestoneLinks(1)],
                11 => ['B', [$this->goalLink(7)]],
                // A goal in another unit has its own line in the row, so the row is at risk.
                12 => ['C', [$this->goalLink(7), $this->goalLink(8)]],
                // Nobody recorded a value: the row is pending.
                13 => ['D', [$this->goalLink(9)]],
            ],
            goals: [
                7 => $this->goal('status_ontrack'),
                8 => $this->goal('status_atrisk', ['id' => 8, 'metricType' => 'percent']),
                9 => $this->goal('status_ontrack', ['id' => 9, 'currentValue' => null]),
            ],
        );
        $service = app()->make(LogicModelEvidence::class);

        $this->assertSame(
            ['verdict' => 'atrisk', 'onTrack' => 2, 'total' => 4],
            $service->verdictWithMilestones('atrisk', $logicModel, $service->forLogicModel($logicModel))
        );
        $text = $this->renderDeck($logicModel);
        $this->assertStringContainsString('B 5 so far on track', $text);
        $this->assertStringContainsString('C 5 so far at risk', $text);
        $this->assertStringContainsString('D no value recorded pending', $text);
    }

    public function test_a_done_milestone_does_not_hide_a_goal_at_risk_that_has_no_sentence(): void
    {
        // A project right under the strategy has rows and a badge, but no sentence in the group.
        $text = $this->renderDeck($this->logicModel(
            outputs: [10 => ['Finished output', $this->milestoneLinks(1)], 11 => ['Goal output', [$this->goalLink(7)]]],
            goals: [7 => $this->goal('status_atrisk', ['programType' => 'strategy'])],
        ));

        $this->assertStringContainsString('Producing · Outputs at risk', $text);
        $this->assertStringContainsString('1 of 1 milestones done', $text);
    }

    public function test_the_page_shows_done_started_open_and_goal_rows_and_the_header_agrees(): void
    {
        $text = $this->renderDeck($this->logicModel(
            outputs: [
                10 => ['Finished output', $this->milestoneLinks(1)],
                11 => ['Started output', $this->milestoneLinks(3)],
                12 => ['Open output', $this->milestoneLinks(4)],
                13 => ['Goal output', [$this->goalLink(7)]],
                14 => ['Unlinked output', []],
            ],
            goals: [7 => $this->goal('status_ontrack')],
        ));

        $this->assertMatchesRegularExpression('/Producing · Outputs in progress/', $text);
        $this->assertStringContainsString('1 of 3 milestones done', $text);
        $this->assertMatchesRegularExpression('/Finished output \S+ done/', $text);
        $this->assertStringContainsString('Started output 60% in progress', $text);
        $this->assertStringContainsString('Open output pending', $text);
        $this->assertStringContainsString('Goal output 5 so far on track', $text);
        $this->assertStringNotContainsString('Unlinked output', $text);
        $this->assertStringContainsString('VERDICT In progress', $text);
        $this->assertStringContainsString('from metrics · 2 of 4 items on track', $text);
    }

    public function test_only_done_milestones_read_on_track_instead_of_no_evidence(): void
    {
        $text = $this->renderDeck($this->logicModel([10 => ['Finished output', $this->milestoneLinks(1)]]));

        $this->assertMatchesRegularExpression('/Producing · Outputs on track/', $text);
        $this->assertStringNotContainsString('no evidence yet', $text);
        $this->assertStringContainsString('VERDICT On track', $text);
    }

    public function test_open_milestones_leave_the_page_as_it_was(): void
    {
        $text = $this->renderDeck($this->logicModel([10 => ['Open output', $this->milestoneLinks(4)]]));

        $this->assertMatchesRegularExpression('/Producing · Outputs no evidence yet/', $text);
        $this->assertStringNotContainsString('milestones done', $text);
        $this->assertStringContainsString('VERDICT Caller verdict', $text);
    }

    public function test_a_verdict_set_by_hand_is_kept(): void
    {
        $text = $this->renderDeck($this->logicModel([10 => ['Started output', $this->milestoneLinks(3)]]), 'green');

        $this->assertStringContainsString('VERDICT Caller verdict', $text);
    }

    /**
     * The deck as text, with the header's verdict after "VERDICT" and its tooltip readable.
     */
    private function renderDeck(array $logicModel, ?string $verdictOverride = null): string
    {
        $html = view('reports::partials.stakeholder.deck', [
            'scope' => 'strategy', 'subject' => 'Strategy', 'period' => ReportPeriod::lastQuarter(), 'updatedAt' => '',
            'verdict' => 'unknown', 'verdictLabel' => 'Caller verdict', 'verdictSource' => '', 'verdictOverride' => $verdictOverride,
            'report' => [], 'stats' => [], 'deltas' => [], 'needsAttn' => [], 'logicModel' => $logicModel,
            'goalsGroup' => ['goals' => []], 'programRows' => [], 'programUpdates' => [], 'strategyUpdates' => [],
            'resourceSummary' => null, 'capacityAnalysis' => null, 'programMeta' => [], 'programChildMap' => [],
            'capacityByProgram' => null, 'rdDark' => false,
        ])->render();
        $html = preg_replace('/<div class="v" data-tippy-content="([^"]*)">/', '$1 VERDICT ', $html);

        return html_entity_decode((string) preg_replace('/\s+/', ' ', strip_tags((string) $html)));
    }

    private function evidenceFor(array $outputs = [], array $outcomes = [], array $goals = []): array
    {
        return app()->make(LogicModelEvidence::class)->forLogicModel($this->logicModel($outputs, $outcomes, $goals));
    }

    /**
     * @param  array<int, array{string, list<array<string, mixed>>}>  $outputs  Item id => [description, links]
     * @param  array<int, array{string, list<array<string, mixed>>}>  $outcomes
     */
    private function logicModel(array $outputs, array $outcomes = [], array $goals = []): array
    {
        $items = fn (array $stage) => array_map(fn (int $id) => ['id' => $id, 'description' => $stage[$id][0]], array_keys($stage));

        return [
            'coverageMatrix' => ['stages' => ['outputs' => ['items' => $items($outputs)], 'outcomes' => ['items' => $items($outcomes)]]],
            'projectLinks' => array_filter(array_map(fn (array $item) => $item[1], $outputs + $outcomes)),
            'linkedGoals' => $goals,
            'projectMeta' => [30 => ['name' => 'Project', 'programName' => 'Program']],
        ];
    }

    private function milestoneLinks(int ...$ids): array
    {
        return array_map(fn (int $id) => ['linked_entity_type' => 'milestone', 'linked_entity_id' => $id], array_values($ids));
    }

    private function goalLink(int $id): array
    {
        return ['linked_entity_type' => 'goal', 'linked_entity_id' => $id];
    }

    private function goal(string $status, array $overrides = []): array
    {
        return array_merge([
            'id' => 7, 'status' => $status, 'metricType' => 'number', 'currentValue' => 5.0, 'endValue' => 10.0,
            'projectId' => 30, 'programId' => 40, 'projectType' => 'project', 'authorName' => '', 'modified' => '',
        ], $overrides);
    }
}
