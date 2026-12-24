<?php

declare(strict_types=1);

namespace Leantime\Domain\Reports\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Domains\BaseService;

/**
 * What the linked work says about each Logic Model item in the stakeholder report.
 *
 * The rule, in one place:
 *
 * 1. Goals decide. When an item has a linked goal in the item's own unit, the goal gives the
 *    status, and the item's milestones are not read.
 * 2. Milestones are evidence only for what the team does or delivers: activities and outputs. An
 *    outcome or impact is a change in people, and finished work doesn't show that it happened. So
 *    without a goal these stay pending (no evidence yet), also when a linked milestone is done.
 * 3. For an activity or output without a goal that counts, the linked milestones decide: all of
 *    them done = done, any of them done or started = in progress, none started = pending. A
 *    milestone is done when its status is a done status of its project, which includes archived.
 *    It is started when its status says so or when its progress is above 0.
 * 4. A deleted milestone, or one the person may not see, says nothing.
 * 5. In the outputs group, milestones count once one of them is started. The group is on track
 *    only when all of them are done and no goal pulls it down; otherwise it is in progress. The
 *    report's verdict is the worst of the goals and the outputs group.
 */
class LogicModelEvidence extends BaseService
{
    /** The Logic Model stages, by key, whose items a milestone can be evidence for. */
    private const MILESTONE_STAGES = ['activities', 'outputs'];

    /** Verdicts from best to worst; the worst one wins. */
    private const RANK = ['unknown' => 0, 'ontrack' => 1, 'inprogress' => 2, 'atrisk' => 3, 'off' => 4];

    public function __construct(private ReportEngine $reportEngine) {}

    /**
     * The goals that count, for activities and outputs without one the state of their milestones,
     * and what the milestones say about the outputs group.
     *
     * @param  array<string, mixed>  $logicModel  The report's logic model (coverageMatrix, projectLinks, linkedGoals)
     * @return array{goals: array<int, list<array<string, mixed>>>, milestones: array<int, array{state: string, done: int, total: int, percentDone: float, completedOn: ?CarbonImmutable, ids: array<int, bool>}>, groups: array{outputs: ?array{done: int, total: int, verdict: string}}} Goals and milestones by item id, groups by stage key
     */
    public function forLogicModel(array $logicModel): array
    {
        $goals = [];
        $milestoneIdsByItem = [];

        foreach ($logicModel['coverageMatrix']['stages'] ?? [] as $stageKey => $stage) {
            foreach ($stage['items'] ?? [] as $item) {
                $item = (array) $item;
                $itemId = (int) ($item['id'] ?? 0);
                $links = $logicModel['projectLinks'][$itemId] ?? [];

                $goals[$itemId] = $this->goalsInItemUnit($item, $links, $logicModel['linkedGoals'] ?? []);
                if ($goals[$itemId] === [] && in_array($stageKey, self::MILESTONE_STAGES, true)) {
                    $milestoneIdsByItem[$itemId] = $this->linkedIds($links, 'milestone');
                }
            }
        }

        $milestones = $this->reportEngine->getMilestoneStates(array_merge([], ...array_values($milestoneIdsByItem)));

        $summaries = [];
        foreach ($milestoneIdsByItem as $itemId => $milestoneIds) {
            $linked = array_intersect_key($milestones, array_flip($milestoneIds));
            if ($linked !== []) {
                $summaries[$itemId] = $this->summarize($linked);
            }
        }

        $outputs = $logicModel['coverageMatrix']['stages']['outputs']['items'] ?? [];

        return [
            'goals' => array_filter($goals),
            'milestones' => $summaries,
            'groups' => ['outputs' => $this->groupMilestones($outputs, $goals, $summaries)],
        ];
    }

    /**
     * The report's verdict with the milestones counted, or null when they change nothing. The
     * caller's verdict comes from goals only; the worst of the two is used.
     *
     * @param  array<string, mixed>  $logicModel
     * @param  array{goals: array, milestones: array, groups: array}  $evidence  From {@see forLogicModel()}
     * @return array{verdict: string, onTrack: int, total: int}|null
     */
    public function verdictWithMilestones(string $verdict, array $logicModel, array $evidence): ?array
    {
        $outputs = $evidence['groups']['outputs'];
        if ($outputs === null) {
            return null;
        }
        $verdict = $this->worst($verdict, $outputs['verdict']);

        $onTrack = 0;
        $total = 0;
        foreach ($logicModel['projectLinks'] ?? [] as $itemId => $links) {
            $milestones = $evidence['milestones'][$itemId] ?? null;
            $linkedGoals = array_intersect_key($logicModel['linkedGoals'] ?? [], array_flip($this->linkedIds($links, 'goal')));
            if ($milestones === null && $linkedGoals === []) {
                continue;
            }

            // Same goals as the item's row: one whose goals are all in another unit is pending there.
            $goals = $evidence['goals'][$itemId] ?? [];
            $total++;
            $isOnTrack = $milestones !== null
                ? $milestones['state'] === 'done'
                : $goals !== [] && array_filter($goals, fn (array $goal) => $this->goalVerdict($goal) !== 'ontrack') === [];
            $onTrack += $isOnTrack ? 1 : 0;
        }

        return ['verdict' => $verdict, 'onTrack' => $onTrack, 'total' => $total];
    }

    /**
     * Whether a goal can be counted for a program: a goal on the strategy's own board, or in a
     * project without a program, can't.
     *
     * @param  array<string, mixed>  $goal
     */
    public static function belongsToProgram(array $goal): bool
    {
        return ($goal['projectId'] ?? null) !== null
            && ($goal['programId'] ?? null) !== null
            && ($goal['projectType'] ?? '') !== 'strategy';
    }

    /**
     * The item's linked goals that measure in the item's own unit. A goal in another unit can't be
     * added up with the rest, so it is logged and left out.
     *
     * @param  array<string, mixed>  $item
     * @param  array<int, array<string, mixed>>  $links
     * @param  array<int, array<string, mixed>>  $linkedGoals
     * @return list<array<string, mixed>>
     */
    private function goalsInItemUnit(array $item, array $links, array $linkedGoals): array
    {
        $description = (string) ($item['description'] ?? '');
        $itemUnit = match (true) {
            str_contains($description, '%') => 'percent',
            str_contains($description, '$') => 'currency',
            default => 'number',
        };

        $goals = [];
        foreach ($this->linkedIds($links, 'goal') as $goalId) {
            if (! isset($linkedGoals[$goalId])) {
                continue;
            }

            $metricType = $linkedGoals[$goalId]['metricType'] ?? 'number';
            $goalUnit = in_array($metricType, ['percent', 'currency'], true) ? $metricType : 'number';
            if ($goalUnit !== $itemUnit) {
                Log::info('page2: unit mismatch on link', [
                    'itemId' => (int) $item['id'], 'expected' => $itemUnit,
                    'goalId' => $goalId, 'goalUnit' => $goalUnit,
                ]);

                continue;
            }

            $goals[] = $linkedGoals[$goalId];
        }

        return $goals;
    }

    /**
     * @param  array<int, array<string, mixed>>  $links
     * @return list<int>
     */
    private function linkedIds(array $links, string $type): array
    {
        $ids = [];
        foreach ($links as $link) {
            if (($link['linked_entity_type'] ?? '') === $type) {
                $ids[] = (int) ($link['linked_entity_id'] ?? 0);
            }
        }

        return array_values(array_filter($ids));
    }

    /**
     * One item's milestones as one state.
     *
     * @param  non-empty-array<int, array{state: string, percentDone: float, completedOn: ?CarbonImmutable}>  $milestones  Keyed by milestone id
     * @return array{state: string, done: int, total: int, percentDone: float, completedOn: ?CarbonImmutable, ids: array<int, bool>}
     */
    private function summarize(array $milestones): array
    {
        $isDone = array_map(fn (array $milestone) => $milestone['state'] === 'done', $milestones);
        $done = count(array_filter($isDone));
        $anyStarted = array_filter($milestones, fn (array $milestone) => $milestone['state'] !== 'open') !== [];

        $state = match (true) {
            $done === count($milestones) => 'done',
            $anyStarted => 'started',
            default => 'open',
        };

        $completedOn = null;
        if ($state === 'done') {
            foreach ($milestones as $milestone) {
                if ($milestone['completedOn'] !== null && ($completedOn === null || $milestone['completedOn']->greaterThan($completedOn))) {
                    $completedOn = $milestone['completedOn'];
                }
            }
        }

        return [
            'state' => $state,
            'done' => $done,
            'total' => count($milestones),
            'percentDone' => array_sum(array_column($milestones, 'percentDone')) / count($milestones),
            'completedOn' => $completedOn,
            // Milestone id => done: a milestone linked to two items counts once in the group.
            'ids' => $isDone,
        ];
    }

    /**
     * What the milestones say about the outputs group, or null when none of them is
     * started. Goals outside any program have no sentence of their own in the group, so one that
     * isn't on track is taken into account here.
     *
     * @param  array<int, mixed>  $items  The group's items
     * @param  array<int, list<array<string, mixed>>>  $goals  The goals that count, by item id
     * @param  array<int, array<string, mixed>>  $summaries  The milestones of items without a goal, by item id
     * @return array{done: int, total: int, verdict: string}|null
     */
    private function groupMilestones(array $items, array $goals, array $summaries): ?array
    {
        $states = [];
        $verdict = 'ontrack';
        $anyStarted = false;

        foreach ($items as $item) {
            $itemId = (int) (((array) $item)['id'] ?? 0);

            foreach ($goals[$itemId] ?? [] as $goal) {
                if (! self::belongsToProgram($goal)) {
                    $verdict = $this->worst($verdict, $this->goalVerdict($goal));
                }
            }

            if (isset($summaries[$itemId])) {
                $states += $summaries[$itemId]['ids'];
                $anyStarted = $anyStarted || $summaries[$itemId]['state'] !== 'open';
            }
        }

        if (! $anyStarted) {
            return null;
        }

        $done = count(array_filter($states));

        return [
            'done' => $done,
            'total' => count($states),
            'verdict' => $this->worst($verdict, $done === count($states) ? 'ontrack' : 'inprogress'),
        ];
    }

    /**
     * The same reading of a goal's status as its row in the report.
     *
     * @param  array<string, mixed>  $goal
     */
    private function goalVerdict(array $goal): string
    {
        return match ($goal['status'] ?? '') {
            'status_ontrack' => 'ontrack',
            'status_atrisk', 'status_offtrack' => 'atrisk',
            default => 'inprogress',
        };
    }

    private function worst(string $a, string $b): string
    {
        return (self::RANK[$b] ?? 0) > (self::RANK[$a] ?? 0) ? $b : $a;
    }
}
