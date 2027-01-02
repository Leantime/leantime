<?php

namespace Unit\app\Domain\Tickets\Services;

use Leantime\Core\Language;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Domain\Clients\Services\Clients;
use Leantime\Domain\Comments\Services\Comments;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Setting\Repositories\Setting;
use Leantime\Domain\Sprints\Services\Sprints;
use Leantime\Domain\Tickets\Repositories\TicketHistory;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Timesheets\Repositories\Timesheets as TimesheetRepository;
use Leantime\Domain\Timesheets\Services\Timesheets;
use Unit\TestCase;

/**
 * A card dropped into a board lane saves the lane's laneValue: the real value, in the form the
 * field takes. The lane id is only its key and, for effort and priority, its sort order ("000097"
 * for M), so it must never be what gets saved.
 */
final class LaneDropValuesTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_effort_lanes_save_the_effort_not_the_sort_key(): void
    {
        $lanes = $this->lanes('storypoints', [['id' => 1, 'storypoints' => '3'], ['id' => 2, 'storypoints' => '0.5'], ['id' => 3, 'storypoints' => '13']]);

        $this->assertSame('3', $lanes['M']['laneValue']);
        $this->assertSame('000097', $lanes['M']['id'], 'The id stays the sort key, so saved fold states still apply');
        $this->assertSame('0.5', $lanes['< 2min']['laneValue']);
        $this->assertSame('13', $lanes['XXL']['laneValue']);
    }

    public function test_the_no_effort_lane_saves_nothing(): void
    {
        $lanes = $this->lanes('storypoints', [['id' => 1, 'storypoints' => ''], ['id' => 2, 'storypoints' => '0'], ['id' => 3, 'storypoints' => null]]);

        $this->assertSame('', $lanes['No Effort Set']['laneValue']);
    }

    public function test_an_unknown_effort_saved_by_an_older_board_saves_nothing(): void
    {
        $groups = $this->service([['id' => 1, 'storypoints' => '97'], ['id' => 2, 'storypoints' => '999']])
            ->getAllGrouped(['groupBy' => 'storypoints']);

        $this->assertSame(['', ''], array_column($groups, 'laneValue'));
    }

    public function test_priority_lanes_save_the_priority_and_no_priority_saves_nothing(): void
    {
        $lanes = $this->lanes('priority', [['id' => 1, 'priority' => '2'], ['id' => 2, 'priority' => ''], ['id' => 3, 'priority' => null]]);

        $this->assertSame('2', $lanes['High']['laneValue']);
        $this->assertSame('', $lanes['No Priority Set']['laneValue']);
        $this->assertSame('999', $lanes['No Priority Set']['id'], 'The id stays the sort key');
    }

    public function test_an_unknown_priority_saves_nothing(): void
    {
        $groups = $this->service([['id' => 1, 'priority' => '999']])->getAllGrouped(['groupBy' => 'priority']);

        $this->assertSame([''], array_column($groups, 'laneValue'));
    }

    /** @dataProvider pickerFields */
    public function test_user_and_sprint_lanes_save_the_id_and_their_empty_lane_saves_zero(string $field): void
    {
        $names = ['editorFirstname' => 'Sam', 'editorLastname' => 'Ortiz', 'sprintName' => 'Sprint 1'];
        $groups = $this->service([['id' => 1, $field => '4'] + $names, ['id' => 2, $field => '0'] + $names])->getAllGrouped(['groupBy' => $field]);

        $values = array_column($groups, 'laneValue', 'value');
        $this->assertSame('4', $values['4']);
        $this->assertSame('0', $values['0']);
    }

    public static function pickerFields(): array
    {
        return ['user' => ['editorId'], 'sprint' => ['sprint']];
    }

    public function test_an_unassigned_user_stored_as_empty_saves_zero(): void
    {
        $groups = $this->service([['id' => 1, 'editorId' => '', 'editorFirstname' => '', 'editorLastname' => '']])
            ->getAllGrouped(['groupBy' => 'editorId']);

        $this->assertSame(['0'], array_column($groups, 'laneValue'));
    }

    public function test_the_no_milestone_lane_saves_zero(): void
    {
        $groups = $this->service([['id' => 1, 'milestoneid' => 0, 'milestoneHeadline' => null]])
            ->getAllGrouped(['groupBy' => 'milestoneid']);

        $this->assertSame(['0'], array_column($groups, 'laneValue'));
    }

    /**
     * @return array<string, array> Lanes by label.
     */
    private function lanes(string $groupBy, array $tickets): array
    {
        return array_column($this->service($tickets)->getAllGrouped(['groupBy' => $groupBy]), null, 'label');
    }

    private function service(array $tickets): Tickets
    {
        return new Tickets(
            language: $this->make(Language::class, ['__' => fn ($key) => $key]),
            ticketRepository: $this->make(TicketRepository::class, ['getAllBySearchCriteria' => fn (): array => $tickets]),
            timesheetsRepo: $this->make(TimesheetRepository::class),
            settingsRepo: $this->make(Setting::class),
            projectService: $this->make(Projects::class),
            timesheetService: $this->make(Timesheets::class),
            sprintService: $this->make(Sprints::class),
            ticketHistoryRepo: $this->make(TicketHistory::class),
            goalcanvasService: $this->make(Goalcanvas::class),
            dateTimeHelper: $this->make(DateTimeHelper::class),
            commentService: $this->make(Comments::class),
            clientService: $this->make(Clients::class),
            projectModules: $this->allModulesOn(),
        );
    }
}
