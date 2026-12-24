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
 * 2. Without such a goal, the linked milestones decide: all of them done = done, any of them done
 *    or started = in progress, none started = pending (no evidence yet). A milestone is done when
 *    its status is a done status of its project, which includes archived. It is started when its
 *    status says so or when its progress is above 0.
 * 3. A deleted milestone, or one the person may not see, says nothing.
 * 4. In a group, milestones count once one of them is started. The group is on track only when
 *    all of them are done and no goal pulls it down; otherwise it is in progress. The report's
 *    verdict follows the same rule over both groups together.
 */
class LogicModelEvidence extends BaseService
{
    /** Verdicts from best to worst; the worst one wins. */
    private const RANK = ['unknown' => 0, 'ontrack' => 1, 'inprogress' => 2, 'atrisk' => 3, 'off' => 4];

    public function __construct(private ReportEngine $reportEngine) {}

    /**
     * The goals that count, for items without one the state of their milestones, and what the
     * milestones say about the two groups the report shows.
     *
     * @param  array<string, mixed>  $logicModel  The report's logic model (coverageMatrix, projectLinks, linkedGoals)
     * @return array{goals: array<int, list<array<string, mixed>>>, milestones: array<int, array{state: string, done: int, total: int, percentDone: float, completedOn: ?CarbonImmutable, ids: array<int, bool>}>, groups: array<string, ?array{done: int, total: int, verdict: string}>} Goals and milestones by item id, groups by stage key
     */
    public function forLogicModel(array $logicModel): array
    {
        $goals = [];
        $milestoneIdsByItem = [];

        foreach ($logicModel['coverageMatrix']['stages'] ?? [] as $stage) {
            foreach ($stage['items'] ?? [] as $item) {
                $item = (array) $item;
                $itemId = (int) ($item['id'] ?? 0);
                $links = $logicModel['projectLinks'][$itemId] ?? [];

                $goals[$itemId] = $this->goalsInItemUnit($item, $links, $logicModel['linkedGoals'] ?? []);
                if ($goals[$itemId] === []) {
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

        $groups = [];
        foreach (['outputs', 'outcomes'] as $stage) {
            $groups[$stage] = $this->groupMilestones($logicModel['coverageMatrix']['stages'][$stage]['items'] ?? [], $goals, $summaries);
        }

        return ['goals' => array_filter($goals), 'milestones' => $summaries, 'groups' => $groups];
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
        $groups = array_filter($evidence['groups']);
        if ($groups === []) {
            return null;
        }

        foreach ($groups as $group) {
            $verdict = $this->worst($verdict, $group['verdict']);
        }

        // A group with only open milestones has no word of its own, but its work isn't done either.
        foreach (['outputs', 'outcomes'] as $stage) {
            foreach ($logicModel['coverageMatrix']['stages'][$stage]['items'] ?? [] as $item) {
                $state = $evidence['milestones'][(int) (((array) $item)['id'] ?? 0)]['state'] ?? 'done';
                $verdict = $this->worst($verdict, $state === 'done' ? 'ontrack' : 'inprogress');
            }
        }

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
     * What the milestones say about one group (outputs or outcomes), or null when none of them is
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
