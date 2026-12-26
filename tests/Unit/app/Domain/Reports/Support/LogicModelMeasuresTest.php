<?php

declare(strict_types=1);

namespace Unit\app\Domain\Reports\Support;

use Leantime\Domain\Reports\Support\LogicModelMeasures;
use Unit\TestCase;

/**
 * Which numbers a Logic Model item shows in the report. No linked goal may be left out.
 */
final class LogicModelMeasuresTest extends TestCase
{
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

    public function test_goals_going_down_are_not_added_to_goals_going_up(): void
    {
        $measures = $this->measures('Less waiting', [$this->goal('number', 20, 10, 50, 'Days to wait'), $this->goal('number', 4, 8, 0, 'Open days')]);

        $this->assertSame(['Days to wait' => 75, 'Open days' => 50], array_column($measures, 'progress', 'label'));
    }

    public function test_a_goal_without_a_value_is_shown_as_such(): void
    {
        $measure = $this->measures('Children tutored', [$this->goal('number', null, 300)])[0];

        $this->assertSame([null, null, 'pending', false], [$measure['current'], $measure['progress'], $measure['verdict'], $measure['reached']]);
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
        $this->assertTrue(LogicModelMeasures::canAddUp([$this->goal('currency', 5, 10), $this->goal('currency', 7, 10)]));
        $this->assertFalse(LogicModelMeasures::canAddUp([$count, $this->goal('percent', 50, 90)]));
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

    public function test_a_missed_goal_is_behind_too(): void
    {
        $this->assertSame('risk', LogicModelMeasures::verdict([['status' => 'status_ontrack'], ['status' => 'status_miss']]));
        $this->assertSame('ok', LogicModelMeasures::verdict([['status' => 'status_ontrack']]));
        $this->assertSame('wip', LogicModelMeasures::verdict([['status' => 'status_ontrack'], ['status' => '']]));
    }

    public function test_who_works_on_a_goal(): void
    {
        $meta = [
            3 => ['name' => 'Riverside Reads', 'programName' => 'Literacy Grant', 'programType' => 'strategy'],
            5 => ['name' => 'Reading Clubs', 'programName' => 'Riverside Reads', 'programType' => 'program'],
            7 => ['name' => 'Summer', 'programName' => 'Literacy Grant', 'programType' => 'strategy'],
        ];
        $goal = fn (?int $project, string $type, ?int $parent, string $parentType): array => ['projectId' => $project, 'projectType' => $type, 'programId' => $parent, 'programType' => $parentType];

        $this->assertSame(['id' => 3, 'name' => 'Riverside Reads', 'isProject' => false], LogicModelMeasures::contributor($goal(3, 'program', 2, 'strategy'), $meta));
        $this->assertSame(['id' => 3, 'name' => 'Riverside Reads', 'isProject' => false], LogicModelMeasures::contributor($goal(5, 'project', 3, 'program'), $meta));
        $this->assertSame(['id' => 7, 'name' => 'Summer', 'isProject' => true], LogicModelMeasures::contributor($goal(7, 'project', 2, 'strategy'), $meta));
        $this->assertNull(LogicModelMeasures::contributor($goal(2, 'strategy', null, ''), $meta));
        $this->assertNull(LogicModelMeasures::contributor($goal(8, 'project', null, ''), $meta));
        $this->assertNull(LogicModelMeasures::contributor($goal(null, '', null, ''), $meta));
    }

    /**
     * @param  list<array<string, mixed>>  $goals
     * @return list<array<string, mixed>>
     */
    private function measures(string $name, array $goals): array
    {
        $links = array_map(fn (int $id): array => ['linked_entity_type' => 'goal', 'linked_entity_id' => $id], array_keys($goals));

        return LogicModelMeasures::forItem(['description' => $name], $links, $goals, [5 => ['name' => 'Oak School'], 6 => ['name' => 'Elm School']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function goal(string $unit, ?float $value, float $target, float $start = 0, string $title = 'Goal', int $projectId = 5): array
    {
        return ['title' => $title, 'metricType' => $unit, 'currentValue' => $value, 'endValue' => $target, 'startValue' => $start, 'status' => 'status_ontrack', 'projectId' => $projectId];
    }
}
