<?php

declare(strict_types=1);

namespace Unit\app\Domain\Reports\Support;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Domain\Reports\Support\LogicModelMeasures;
use Unit\TestCase;

/**
 * Which numbers a Logic Model item shows in the report. No linked goal may be left out.
 */
final class LogicModelMeasuresTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The reader can open every project but 9.
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturnCallback(fn (string $permission, ?int $projectId = null): bool => $projectId !== 9);
        app()->instance(PermissionService::class, $permissions);
    }

    public function test_goal_names_follow_the_readers_access(): void
    {
        $measures = $this->measures('Children tutored', [$this->goal('number', 100, 200), $this->goal('percent', 50, 90, 0, 'Attendance', 9), $this->goal('percent', 40, 90, 0, 'Trust')]);

        $this->assertSame([null, 'Goal', 'Trust'], array_column($measures, 'label'));
    }

    public function test_a_percent_goal_counts_for_an_item_without_a_percent_sign(): void
    {
        $measures = $this->measures('Families feel confident', [$this->goal('percent', 66, 80, 35)]);

        $this->assertCount(1, $measures);
        $this->assertSame(['label' => null, 'unit' => 'percent', 'current' => 66.0, 'progress' => 69], array_intersect_key($measures[0], ['label' => 1, 'unit' => 1, 'current' => 1, 'progress' => 1]));
    }

    public function test_plain_numbers_add_up_and_a_goal_in_another_unit_gets_its_own_line(): void
    {
        $measures = $this->measures('Children tutored', [
            $this->goal('number', 100, 200),
            $this->goal('percent', 50, 90, 0, 'Attendance'),
            $this->goal('', 40, 100),
        ]);

        $this->assertSame([[null, 140.0], ['Attendance', 50.0]], array_map(fn (array $m): array => [$m['label'], $m['current']], $measures));
    }

    public function test_the_unit_in_the_name_decides_which_goal_is_the_items_own(): void
    {
        $measures = $this->measures('70% read at grade level', [$this->goal('number', 210, 300, 0, 'Readers'), $this->goal('percent', 58, 70)]);
        $this->assertSame([null, 'Readers'], array_column($measures, 'label'));

        $measures = $this->measures('Raise $20,000', [$this->goal('number', 3, 5, 0, 'Events')]);
        $this->assertSame(['Events'], array_column($measures, 'label'));
    }

    public function test_percentages_are_never_added_up(): void
    {
        $measures = $this->measures('70% read at grade level', [
            $this->goal('percent', 58, 70, 0, '70% read at grade level', 5),
            $this->goal('percent', 40, 70, 0, '70% read at grade level', 6),
        ]);

        // Goals called like the item are told apart by their project.
        $this->assertSame([['Oak School', 58.0], ['Elm School', 40.0]], array_map(fn (array $m): array => [$m['label'], $m['current']], $measures));
    }

    public function test_goals_nobody_recorded_a_value_for_are_in_no_sum(): void
    {
        $lines = fn (array $goals): array => array_map(
            fn (array $m): array => [$m['label'], LogicModelMeasures::valueText($m, '%s delivered'), $m['progress'], $m['verdict']],
            $this->measures('Item', $goals)
        );
        $start = ['valueSource' => 'start'] + $this->goal('number', 12, 50, 12, 'New site');

        $this->assertSame([[null, '6 delivered', 25, 'ok'], ['Site B', 'no value recorded', null, 'pending']], $lines([
            $this->goal('number', null, 0, 8, 'Site B'), $this->goal('number', 6, 0, 8),
        ]));
        $this->assertSame([[null, '30 delivered', 30, 'ok'], ['New site', 'Start 12', 0, 'ok']], $lines([$this->goal('number', 30, 100), $start]));
        $this->assertSame([[null, 'Start 12', 0, 'ok']], $lines([$start]));
        $this->assertSame([null, null, 6.0], array_map(LogicModelMeasures::achieved(...), [$start, $this->goal('number', null, 9), $this->goal('number', 6, 9)]));
    }

    public function test_all_is_delivered_only_when_every_measured_goal_is_there(): void
    {
        $over = $this->goal('number', 47, 40);
        $down = $this->goal('number', 0, 0, 8);
        $unmeasured = $this->goal('number', null, 300);
        $noTarget = $this->goal('number', 12, 0);

        $this->assertSame(['measured' => 2, 'reached' => 2], LogicModelMeasures::countReached([$over, $down, $unmeasured, $noTarget]));
        $this->assertSame(['measured' => 2, 'reached' => 1], LogicModelMeasures::countReached([$over, $this->goal('number', 240, 300)]));
        $this->assertSame(['measured' => 0, 'reached' => 0], LogicModelMeasures::countReached([$unmeasured, ['endValue' => null] + $over]));
    }

    public function test_only_values_of_one_kind_can_be_divided_into_shares(): void
    {
        $count = $this->goal('number', 100, 200);

        $this->assertTrue(LogicModelMeasures::canAddUp([$count, $this->goal('', 5, 10)]));
        $this->assertFalse(LogicModelMeasures::canAddUp([$count, $this->goal('currency', 5, 10)]));
        $this->assertFalse(LogicModelMeasures::canAddUp([$this->goal('percent', 50, 90), $this->goal('percent', 40, 90)]));
        $this->assertFalse(LogicModelMeasures::canAddUp([$count, $this->goal('number', 20, 10, 50)]));
    }

    public function test_progress_is_a_clean_whole_number_and_needs_every_target(): void
    {
        $this->assertSame(29, $this->measures('Item', [$this->goal('number', 29, 100)])[0]['progress']);

        $measure = $this->measures('Item', [$this->goal('number', 100, 200), ['endValue' => null] + $this->goal('number', 40, 0)])[0];
        $this->assertSame([140.0, null, null], [$measure['current'], $measure['target'], $measure['progress']]);
    }

    public function test_who_works_on_a_goal(): void
    {
        $meta = [
            3 => ['name' => 'Riverside Reads', 'programName' => 'Literacy Grant', 'programType' => 'strategy'],
            5 => ['name' => 'Reading Clubs', 'programName' => 'Riverside Reads', 'programType' => 'program'],
            7 => ['name' => 'Summer', 'programName' => 'Literacy Grant', 'programType' => 'strategy'],
        ];
        $who = fn (?int $project, string $type, ?int $parent, string $parentType): ?array => LogicModelMeasures::contributor(['projectId' => $project, 'projectType' => $type, 'programId' => $parent, 'programType' => $parentType], $meta);

        $this->assertSame(['id' => 3, 'name' => 'Riverside Reads', 'isProject' => false], $who(3, 'program', 2, 'strategy'));
        $this->assertSame(['id' => 3, 'name' => 'Riverside Reads', 'isProject' => false], $who(5, 'project', 3, 'program'));
        $this->assertSame(['id' => 7, 'name' => 'Summer', 'isProject' => true], $who(7, 'project', 2, 'strategy'));
        $this->assertNull($who(2, 'strategy', null, ''));
    }

    private function measures(string $name, array $goals): array
    {
        $links = array_map(fn (int $id): array => ['linked_entity_type' => 'goal', 'linked_entity_id' => $id], array_keys($goals));

        return LogicModelMeasures::forItem(['description' => $name], $links, $goals, [5 => ['name' => 'Oak School'], 6 => ['name' => 'Elm School']]);
    }

    private function goal(string $unit, ?float $value, float $target, float $start = 0, string $title = 'Goal', int $projectId = 5): array
    {
        return ['title' => $title, 'metricType' => $unit, 'currentValue' => $value, 'endValue' => $target, 'startValue' => $start, 'status' => 'status_ontrack', 'projectId' => $projectId];
    }
}
