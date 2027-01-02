<?php

declare(strict_types=1);

namespace Leantime\Domain\Reports\Support;

use Leantime\Core\Support\Format;
use Leantime\Domain\Goalcanvas\Permissions\GoalcanvasPermissions;
use Leantime\Domain\Goalcanvas\Support\GoalMath;

/**
 * What the goals linked to a Logic Model item say, for the Logic Model and Impact Journey pages of
 * the stakeholder report.
 *
 * Recorded numbers are added to numbers and money to money, going the same way; percentages never.
 * What fits in one number is the item's own; any other goal gets a line with its name.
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
            $kind = self::kind($goal);
            $state = self::achieved($goal) !== null ? '' : (self::number($goal, 'currentValue') === null ? '/none' : '/start');
            $groups[($kind === 'percent' ? 'percent-'.$goalId : $kind).$state][$goalId] = $goal;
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
     * How many goals can be measured (a value and a target), and how many reached the target.
     *
     * @param  array<int, array<string, mixed>>  $goals
     * @return array{measured: int, reached: int}
     */
    public static function countReached(array $goals): array
    {
        $counts = ['measured' => 0, 'reached' => 0];
        foreach ($goals as $goal) {
            $numbers = [(float) ($goal['startValue'] ?? 0), self::number($goal, 'currentValue'), self::number($goal, 'endValue')];
            $counts['measured'] += GoalMath::percent(...$numbers) === null ? 0 : 1;
            $counts['reached'] += GoalMath::reached(...$numbers) ? 1 : 0;
        }

        return $counts;
    }

    /**
     * Whether the values add up and so have shares: all counts or all money, going the same way.
     */
    public static function canAddUp(array $goals): bool
    {
        $kinds = array_unique(array_map(self::kind(...), $goals));

        return count($kinds) === 1 && reset($kinds) !== 'percent';
    }

    /**
     * What somebody recorded for the goal. Null for a start value: nothing is achieved yet.
     */
    public static function achieved(array $goal): ?float
    {
        return ($goal['valueSource'] ?? '') === 'start' ? null : self::number($goal, 'currentValue');
    }

    /**
     * Who works on a goal: its program, or its project when that sits right under the strategy.
     * Null for the strategy's own goals and goals without a project.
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

        $name = $type === 'program' ? (string) ($meta['name'] ?? '#'.$projectId) : self::projectName((int) $projectId, $projectMeta);

        return ['id' => (int) $projectId, 'name' => $name, 'isProject' => $type !== 'program'];
    }

    /**
     * Names follow the reader's access: just "Project" when they can't open its goals.
     */
    public static function projectName(int $projectId, array $projectMeta): string
    {
        return can(GoalcanvasPermissions::VIEW, $projectId) ? (string) ($projectMeta[$projectId]['name'] ?? '#'.$projectId) : __('label.project');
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
     * A measure's value as the report prints it: "58% so far", "Start 41%" or "no value recorded".
     */
    public static function valueText(array $measure, string $textKey = 'stakeholder.ij.fill_lbl_progress'): string
    {
        if ($measure['current'] === null) {
            return __('stakeholder.ij.no_value');
        }

        $value = self::format($measure['current'], $measure['unit']);

        return $measure['source'] === 'start' ? __('goalcanvas.v_start').' '.$value : sprintf(__($textKey), $value);
    }

    /**
     * Which group is the item's own number. A unit in the item's name decides; without one, the
     * only group there is, or the plain numbers next to other units; recorded values go first.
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
        if (count($candidates) > 1 && $unitInName !== 'percent') {
            $candidates = array_filter($candidates, fn (string $key): bool => ! str_contains($key, '/')) ?: $candidates;
        }

        return count($candidates) === 1 ? (string) reset($candidates) : null;
    }

    /**
     * @param  non-empty-list<array<string, mixed>>  $goals  All with a recorded value, all with only a start value, or all without
     * @return array<string, mixed>
     */
    private static function measure(array $goals, ?string $label): array
    {
        $targets = array_map(fn (array $goal): ?float => self::number($goal, 'endValue'), $goals);
        $start = (float) array_sum(array_column($goals, 'startValue'));
        // One goal without a target: the others' targets don't fit the sum.
        $target = in_array(null, $targets, true) ? null : (float) array_sum($targets);
        $current = self::number($goals[0], 'currentValue') === null ? null : (float) array_sum(array_column($goals, 'currentValue'));
        $progress = GoalMath::percent($start, $current, $target);

        return [
            'label' => $label,
            'unit' => self::unit($goals[0]),
            'goals' => $goals,
            'start' => $start,
            'current' => $current,
            'target' => $target,
            'progress' => $progress === null ? null : (int) $progress,
            'reached' => GoalMath::reached($start, $current, $target),
            'source' => $goals[0]['valueSource'] ?? 'today',
            'verdict' => $current === null ? 'pending' : self::verdict($goals),
        ];
    }

    /**
     * What an item's goals say together: pending while none of them has a value.
     *
     * @param  non-empty-array<int, array<string, mixed>>  $goals
     */
    public static function itemVerdict(array $goals): string
    {
        $withValue = array_filter($goals, fn (array $goal): bool => self::number($goal, 'currentValue') !== null);

        return $withValue === [] ? 'pending' : self::verdict($goals);
    }

    /** risk when one goal is at risk or missed, ok when all are on track, wip otherwise. */
    public static function verdict(array $goals): string
    {
        $statuses = array_map(fn (array $goal): string => (string) ($goal['status'] ?? ''), $goals);
        if (array_intersect($statuses, ['status_atrisk', 'status_miss', 'status_offtrack']) !== []) {
            return 'risk';
        }

        return array_unique($statuses) === ['status_ontrack'] ? 'ok' : 'wip';
    }

    /**
     * The goal's own name, or its project's when the goal is called like the item. Names follow the
     * reader's access: just "Goal" for one they can't open.
     */
    private static function label(array $goals, string $itemName, array $projectMeta): string
    {
        return implode(', ', array_unique(array_map(function (array $goal) use ($itemName, $projectMeta): string {
            if (! can(GoalcanvasPermissions::VIEW, (int) ($goal['projectId'] ?? 0))) {
                return __('label.goal');
            }

            $title = trim((string) ($goal['title'] ?? '')) ?: trim((string) ($goal['description'] ?? ''));

            return $title === $itemName || $title === ''
                ? (string) ($projectMeta[$goal['projectId'] ?? 0]['name'] ?? $title)
                : $title;
        }, $goals)));
    }

    private static function unit(array $goal): string
    {
        return in_array($goal['metricType'] ?? '', ['percent', 'currency'], true) ? $goal['metricType'] : 'number';
    }

    /** The unit, with the direction for goals that count down. */
    private static function kind(array $goal): string
    {
        $unit = self::unit($goal);
        $target = self::number($goal, 'endValue');

        return $unit !== 'percent' && $target !== null && $target < (float) ($goal['startValue'] ?? 0) ? $unit.'-down' : $unit;
    }

    private static function number(array $goal, string $field): ?float
    {
        return is_numeric($goal[$field] ?? null) ? (float) $goal[$field] : null;
    }
}
