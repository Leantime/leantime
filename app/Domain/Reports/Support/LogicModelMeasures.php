<?php

declare(strict_types=1);

namespace Leantime\Domain\Reports\Support;

use Leantime\Core\Support\Format;
use Leantime\Domain\Goalcanvas\Support\GoalMath;

/**
 * What the goals linked to a Logic Model item say, for the Logic Model and Impact Journey pages of
 * the stakeholder report.
 *
 * Goals are only added up when that makes sense: numbers with numbers and money with money, going
 * the same way. Percentages are never added up. When all linked goals fit in one number, it is the
 * item's own number, also when the item's name doesn't say the unit. A goal that may measure
 * something else gets a line of its own, with its name, so none is left out.
 */
final class LogicModelMeasures
{
    /**
     * @param  array<string, mixed>|object  $item  Logic Model item; its name is in description
     * @param  array<int, array<string, mixed>>  $links  The item's links
     * @param  array<int, array<string, mixed>>  $linkedGoals  By goal id
     * @param  array<int, array<string, mixed>>  $projectMeta  By project id
     * @return list<array<string, mixed>> Each with label (null for the item's own number), unit, goals, start,
     *                                    current (null when nothing is recorded), target, progress, reached, source and verdict
     */
    public static function forItem(array|object $item, array $links, array $linkedGoals, array $projectMeta = []): array
    {
        $name = trim((string) (((array) $item)['description'] ?? ''));

        $groups = [];
        foreach ($links as $link) {
            $goalId = (int) ($link['linked_entity_id'] ?? 0);
            if (($link['linked_entity_type'] ?? '') !== 'goal' || ! isset($linkedGoals[$goalId])) {
                continue;
            }

            $goal = $linkedGoals[$goalId];
            $unit = self::unit($goal);
            $isDecreasing = (float) ($goal['endValue'] ?? 0) < (float) ($goal['startValue'] ?? 0);
            $key = $unit === 'percent' ? 'percent-'.$goalId : $unit.($isDecreasing ? '-down' : '');
            $groups[$key][$goalId] = $goal;
        }

        $own = self::ownGroup($name, $groups);
        if ($own !== null) {
            $groups = [$own => $groups[$own]] + $groups;
        }

        $measures = [];
        foreach ($groups as $key => $goals) {
            $measures[] = self::measure(array_values($goals), $key === $own ? null : self::label($goals, $name, $projectMeta));
        }

        return $measures;
    }

    /**
     * Whether every goal with a value and a target has reached it (and there is at least one).
     *
     * @param  iterable<array<string, mixed>>  $goals
     */
    public static function allReached(iterable $goals): bool
    {
        $measured = 0;
        foreach ($goals as $goal) {
            [$start, $value, $target] = [(float) ($goal['startValue'] ?? 0), self::value($goal), (float) ($goal['endValue'] ?? 0)];
            if (GoalMath::percent($start, $value, $target) === null) {
                continue;
            }
            if (! GoalMath::reached($start, $value, $target)) {
                return false;
            }
            $measured++;
        }

        return $measured > 0;
    }

    /**
     * Who works on a goal: the program it is in, its own project when that is the program, or the
     * project itself when it sits right under the strategy. Null for the strategy's own goals and
     * goals without a project.
     *
     * @param  array<string, mixed>  $goal
     * @param  array<int, array<string, mixed>>  $projectMeta
     * @return array{id: int, name: string, isProject: bool}|null
     */
    public static function contributor(array $goal, array $projectMeta): ?array
    {
        $projectId = $goal['projectId'] ?? null;
        $type = (string) ($goal['projectType'] ?? '');
        if ($projectId === null || $type === 'strategy') {
            return null;
        }

        $meta = $projectMeta[$projectId] ?? [];
        $programId = $goal['programId'] ?? null;
        if ($type !== 'program' && $programId !== null && ($goal['programType'] ?? $meta['programType'] ?? '') !== 'strategy') {
            return ['id' => (int) $programId, 'name' => (string) ($meta['programName'] ?? '#'.$programId), 'isProject' => false];
        }
        if ($type !== 'program' && $programId === null) {
            return null;
        }

        return ['id' => (int) $projectId, 'name' => (string) ($meta['name'] ?? '#'.$projectId), 'isProject' => $type !== 'program'];
    }

    public static function format(float $value, string $unit): string
    {
        return match ($unit) {
            'percent' => Format::number($value, 1).'%',
            'currency' => __('language.currency').Format::number($value, 2),
            default => Format::number($value, 1),
        };
    }

    /**
     * The value as the report prints it: "58% so far", "started at 41%" or "no value recorded".
     *
     * @param  array<string, mixed>  $measure  From forItem()
     */
    public static function valueText(array $measure, string $textKey = 'stakeholder.ij.fill_lbl_progress'): string
    {
        if ($measure['current'] === null) {
            return __('stakeholder.ij.no_value');
        }

        return sprintf(
            __($measure['source'] === 'start' ? 'stakeholder.ij.fill_lbl_start' : $textKey),
            self::format($measure['current'], $measure['unit'])
        );
    }

    /**
     * Which group is the item's own number. A unit in the item's name decides; without one, the
     * only group there is, or the plain numbers next to other units.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $groups
     */
    private static function ownGroup(string $name, array $groups): ?string
    {
        $unitInName = match (true) {
            str_contains($name, '%') => 'percent',
            str_contains($name, '$') => 'currency',
            default => null,
        };

        $candidates = array_keys($groups);
        if ($unitInName !== null) {
            $candidates = array_filter($candidates, fn (string $key): bool => str_starts_with($key, $unitInName));
        } elseif (count($candidates) > 1) {
            $candidates = array_filter($candidates, fn (string $key): bool => str_starts_with($key, 'number'));
        }

        return count($candidates) === 1 ? (string) reset($candidates) : null;
    }

    /**
     * @param  list<array<string, mixed>>  $goals
     * @return array<string, mixed>
     */
    private static function measure(array $goals, ?string $label): array
    {
        $values = array_filter(array_map(self::value(...), $goals), fn (?float $value): bool => $value !== null);
        $start = (float) array_sum(array_column($goals, 'startValue'));
        $target = (float) array_sum(array_column($goals, 'endValue'));
        $current = $values === [] ? null : (float) array_sum($values);
        $progress = GoalMath::percent($start, $current, $target);
        $sources = array_unique(array_map(fn (array $goal): string => (string) ($goal['valueSource'] ?? 'today'), $goals));

        return [
            'label' => $label,
            'unit' => self::unit($goals[0]),
            'goals' => $goals,
            'start' => $start,
            'current' => $current,
            'target' => $target,
            'progress' => $progress === null ? null : (int) $progress,
            'reached' => GoalMath::reached($start, $current, $target),
            'source' => count($sources) === 1 ? reset($sources) : 'recorded',
            'verdict' => $current === null ? 'pending' : self::verdict($goals),
        ];
    }

    /**
     * risk when one goal is at risk or missed, ok when all are on track, wip otherwise.
     *
     * @param  list<array<string, mixed>>  $goals
     */
    public static function verdict(array $goals): string
    {
        $statuses = array_map(fn (array $goal): string => (string) ($goal['status'] ?? ''), $goals);
        if (array_intersect($statuses, ['status_atrisk', 'status_miss', 'status_offtrack']) !== []) {
            return 'risk';
        }

        return array_unique($statuses) === ['status_ontrack'] ? 'ok' : 'wip';
    }

    /**
     * The goal's own name, or its project's when the goal is called like the item.
     *
     * @param  array<int, array<string, mixed>>  $goals
     * @param  array<int, array<string, mixed>>  $projectMeta
     */
    private static function label(array $goals, string $itemName, array $projectMeta): string
    {
        return implode(', ', array_map(function (array $goal) use ($itemName, $projectMeta): string {
            $title = trim((string) ($goal['title'] ?? '')) ?: trim((string) ($goal['description'] ?? ''));

            return $title === $itemName || $title === ''
                ? (string) ($projectMeta[$goal['projectId'] ?? 0]['name'] ?? $title)
                : $title;
        }, $goals));
    }

    /**
     * @param  array<string, mixed>  $goal
     */
    private static function unit(array $goal): string
    {
        return in_array($goal['metricType'] ?? '', ['percent', 'currency'], true) ? $goal['metricType'] : 'number';
    }

    /**
     * @param  array<string, mixed>  $goal
     */
    private static function value(array $goal): ?float
    {
        return is_numeric($goal['currentValue'] ?? null) ? (float) $goal['currentValue'] : null;
    }
}
