<?php

namespace Unit\app\Domain\Tickets\Repositories;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Processors\Processor;
use Leantime\Core\Db\DatabaseHelper;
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
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Unit\TestCase;

/**
 * To-do filters such as users, status or type can arrive as a comma separated string
 * (users=2,3) or as an array (users[]=2&users[]=3). Both must filter the same way.
 */
final class ListFilterParamsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;
    use MockeryPHPUnitIntegration;

    /** @dataProvider listFilters */
    public function test_a_comma_string_is_left_as_it_is(string $filter): void
    {
        $result = TicketRepository::normalizeListFilters([$filter => '2,3']);

        $this->assertSame('2,3', $result[$filter]);
    }

    /** @dataProvider listFilters */
    public function test_an_array_becomes_the_comma_string(string $filter): void
    {
        $result = TicketRepository::normalizeListFilters([$filter => ['2', 3, ' 4 ']]);

        $this->assertSame('2,3,4', $result[$filter]);
    }

    /** @dataProvider listFilters */
    public function test_an_empty_array_means_no_filter(string $filter): void
    {
        $this->assertSame('', TicketRepository::normalizeListFilters([$filter => []])[$filter]);
        $this->assertSame('', TicketRepository::normalizeListFilters([$filter => ['']])[$filter]);
        $this->assertSame('', TicketRepository::normalizeListFilters([$filter => ''])[$filter]);
    }

    public static function listFilters(): array
    {
        return array_map(fn ($filter): array => [$filter], array_combine(TicketRepository::LIST_FILTERS, TicketRepository::LIST_FILTERS));
    }

    public function test_items_that_are_not_plain_values_are_dropped(): void
    {
        $result = TicketRepository::normalizeListFilters(['users' => ['2', ['3'], null, '5']]);

        $this->assertSame('2,5', $result['users']);
    }

    public function test_other_filters_and_missing_filters_are_untouched(): void
    {
        $criteria = ['term' => 'menu', 'groupBy' => 'milestoneid', 'currentProject' => 5];

        $this->assertSame($criteria, TicketRepository::normalizeListFilters($criteria));
    }

    public function test_the_to_do_views_get_the_same_filters_from_both_forms(): void
    {
        session(['currentProject' => 5, 'userdata.id' => 2]);
        $service = $this->service();

        $fromArrays = $service->prepareTicketSearchArray([
            'users' => ['2', '3'],
            'status' => ['1'],
            'milestone' => ['0', '100'],
            'type' => ['task', 'milestone'],
            'priority' => ['2'],
        ]);
        $fromStrings = $service->prepareTicketSearchArray([
            'users' => '2,3',
            'status' => '1',
            'milestone' => '0,100',
            'type' => 'task,milestone',
            'priority' => '2',
        ]);

        $this->assertSame($fromStrings, $fromArrays);
        $this->assertSame('2,3', $fromArrays['users']);
        // Picking the milestone type still lifts the default "hide milestones" rule.
        $this->assertSame('', $fromArrays['excludeType']);
    }

    public function test_the_search_runs_the_same_query_for_both_forms(): void
    {
        $fromStrings = $this->searchQuery([
            'users' => '2,3', 'status' => '1,3', 'milestone' => '0,100', 'type' => 'task',
            'priority' => '2', 'tags' => 'menu', 'ids' => '110,111', 'sprint' => '4',
        ]);
        $fromArrays = $this->searchQuery([
            'users' => ['2', '3'], 'status' => ['1', '3'], 'milestone' => ['0', '100'], 'type' => ['task'],
            'priority' => ['2'], 'tags' => ['menu'], 'ids' => ['110', '111'], 'sprint' => ['4'],
        ]);

        $this->assertSame($fromStrings, $fromArrays);
        $this->assertStringContainsString('`zp_tickets`.`editorId` in (?, ?)', $fromArrays['sql']);
    }

    /**
     * type is nullable and a NULL or empty type is a task. Leaving milestones out keeps those
     * rows (a bare type <> 'milestone' is not true for NULL), and leaving tasks out drops them.
     */
    public function test_leaving_a_type_out_reads_a_missing_type_as_a_task(): void
    {
        $sql = "COALESCE(NULLIF(`zp_tickets`.`type`, ''), 'task') <> ?";

        $query = $this->searchQuery(['excludeType' => 'milestone']);
        $this->assertStringContainsString($sql, $query['sql']);
        $this->assertContains('milestone', $query['bindings']);

        $query = $this->searchQuery(['excludeType' => 'task']);
        $this->assertStringContainsString($sql, $query['sql']);
        $this->assertContains('task', $query['bindings']);
    }

    /** The condition itself, on a real database: which rows each exclusion keeps. */
    public function test_a_missing_type_counts_as_a_task_on_a_real_database(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE t (id INTEGER, type TEXT)');
        $pdo->exec("INSERT INTO t VALUES (1, NULL), (2, ''), (3, 'task'), (4, 'milestone'), (5, 'bug')");
        $kept = function (string $exclude) use ($pdo): array {
            $statement = $pdo->prepare("SELECT id FROM t WHERE COALESCE(NULLIF(type, ''), 'task') <> ? ORDER BY id");
            $statement->execute([$exclude]);

            return array_map(intval(...), $statement->fetchAll(\PDO::FETCH_COLUMN));
        };

        $this->assertSame([1, 2, 3, 5], $kept('milestone'));
        $this->assertSame([4, 5], $kept('task'));
    }

    public function test_an_empty_array_adds_no_filter_to_the_search(): void
    {
        $this->assertSame($this->searchQuery([]), $this->searchQuery(['users' => [], 'milestone' => [''], 'type' => []]));
    }

    /**
     * Run getAllBySearchCriteria() against a faked connection (MySQL grammar, no DB) and return
     * the SQL and bindings of the ticket query.
     */
    private function searchQuery(array $criteria): array
    {
        session(['userdata' => ['id' => 2, 'clientId' => 0]]);
        $selects = [];

        $grammar = new MySqlGrammar(new MySqlConnection(fn (): null => null));
        $connection = Mockery::mock(ConnectionInterface::class);
        $connection->shouldReceive('table')->andReturnUsing(fn ($table) => (new Builder($connection, $grammar, new Processor))->from($table));
        $connection->shouldReceive('raw')->andReturnUsing(fn ($value): Expression => new Expression($value));
        $connection->shouldReceive('getDatabaseName')->andReturn('leantime');
        $connection->shouldReceive('getTablePrefix')->andReturn('');
        $connection->shouldReceive('select')->andReturnUsing(function ($sql, $bindings) use (&$selects): array {
            $selects[] = ['sql' => $sql, 'bindings' => $bindings];

            return [];
        });

        $dbHelper = Mockery::mock(DatabaseHelper::class);
        $dbHelper->shouldReceive('wrapColumn')->andReturnUsing(fn ($column) => $grammar->wrap($column));
        $dbHelper->shouldReceive('castAs')->andReturnUsing(fn ($column, $type) => $column);
        $dbHelper->shouldReceive('formatDate')->andReturnUsing(fn ($column) => $column);
        $dbHelper->shouldReceive('findInSet')->andReturnUsing(fn ($needle, $column): string => 'FIND_IN_SET('.$needle.', '.$column.')');
        $dbHelper->shouldReceive('getDriverName')->andReturn('mysql');

        $repo = Mockery::mock(TicketRepository::class)->makePartial();
        (new \ReflectionProperty(TicketRepository::class, 'connection'))->setValue($repo, $connection);
        (new \ReflectionProperty(TicketRepository::class, 'dbHelper'))->setValue($repo, $dbHelper);

        $repo->getAllBySearchCriteria($criteria + ['currentProject' => 5], 'standard', null, false);

        return end($selects);
    }

    private function service(): Tickets
    {
        return new Tickets(
            language: $this->make(Language::class),
            ticketRepository: $this->make(TicketRepository::class),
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
