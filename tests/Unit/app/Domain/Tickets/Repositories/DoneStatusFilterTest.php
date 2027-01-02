<?php

namespace Unit\app\Domain\Tickets\Repositories;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Processors\Processor;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Domain\Tickets\Repositories\Tickets;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Unit\TestCase;

/**
 * The "not_done" / "done" status filter of the ticket search. Status ids mean different things in
 * different projects, so the filter reads each project's own labels. Without a project in the
 * search (a person's to-dos across all their projects) it used to find no labels and quietly
 * return finished to-dos too.
 *
 * Runs the real search query against a faked connection (MySQL grammar), no DB.
 */
final class DoneStatusFilterTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    /** @var array<int, array{sql: string, bindings: array}> */
    private array $selects = [];

    /**
     * Run getAllBySearchCriteria() and return the SQL of the final ticket query.
     *
     * @param  int[]  $projectsWithTickets  What the "which projects have matching tickets" lookup returns.
     */
    private function search(array $criteria, array $projectsWithTickets = [1, 2]): array
    {
        session(['userdata' => ['id' => 4, 'clientId' => 2]]);

        $grammar = new MySqlGrammar(new MySqlConnection(fn (): null => null));
        $connection = Mockery::mock(ConnectionInterface::class);
        $connection->shouldReceive('table')->andReturnUsing(fn ($table) => (new Builder($connection, $grammar, new Processor))->from($table));
        $connection->shouldReceive('raw')->andReturnUsing(fn ($value): Expression => new Expression($value));
        $connection->shouldReceive('getDatabaseName')->andReturn('leantime');
        $connection->shouldReceive('getTablePrefix')->andReturn('');
        $connection->shouldReceive('select')->andReturnUsing(function ($sql, $bindings) use ($projectsWithTickets): array {
            $this->selects[] = ['sql' => $sql, 'bindings' => $bindings];

            return str_starts_with($sql, 'select distinct `zp_tickets`.`projectId`')
                ? array_map(fn ($id): object => (object) ['projectId' => $id], $projectsWithTickets)
                : [];
        });

        $dbHelper = Mockery::mock(DatabaseHelper::class);
        $dbHelper->shouldReceive('wrapColumn')->andReturnUsing(fn ($column) => $grammar->wrap($column));
        $dbHelper->shouldReceive('castAs')->andReturnUsing(fn ($column, $type) => $column);
        $dbHelper->shouldReceive('formatDate')->andReturnUsing(fn ($column) => $column);
        $dbHelper->shouldReceive('findInSet')->andReturnUsing(fn ($needle, $column): string => 'FIND_IN_SET('.$needle.', '.$column.')');
        $dbHelper->shouldReceive('getDriverName')->andReturn('mysql');

        $repo = Mockery::mock(Tickets::class)->makePartial();
        $repo->shouldReceive('getStateLabels')->andReturnUsing(fn ($projectId): array => [
            // Project 1: default labels.
            1 => [3 => ['statusType' => 'NEW'], 4 => ['statusType' => 'INPROGRESS'], 0 => ['statusType' => 'DONE'], -1 => ['statusType' => 'DONE']],
            // Project 2: status 4 is repurposed as Done.
            2 => [3 => ['statusType' => 'NEW'], 4 => ['statusType' => 'DONE'], 5 => ['statusType' => 'INPROGRESS']],
            // Project 3: a "Not counted" status, and archived set to "Not counted".
            3 => [3 => ['statusType' => 'NEW'], 0 => ['statusType' => 'DONE'], 7 => ['statusType' => 'NONE'], -1 => ['statusType' => 'NONE']],
            // Project 4: archived set to In progress.
            4 => [4 => ['statusType' => 'INPROGRESS'], 0 => ['statusType' => 'DONE'], -1 => ['statusType' => 'INPROGRESS']],
        ][$projectId] ?? []);
        (new \ReflectionProperty(Tickets::class, 'connection'))->setValue($repo, $connection);
        (new \ReflectionProperty(Tickets::class, 'dbHelper'))->setValue($repo, $dbHelper);

        $repo->getAllBySearchCriteria(array_merge(['currentProject' => '', 'users' => '4', 'sprint' => ''], $criteria), 'duedate', null, false);

        return end($this->selects);
    }

    public function test_not_done_without_a_project_uses_the_labels_of_each_project_with_tickets(): void
    {
        $final = $this->search(['status' => 'not_done']);

        $this->assertStringContainsString(
            '((`zp_tickets`.`projectId` = ? and `zp_tickets`.`status` in (?, ?)) or (`zp_tickets`.`projectId` = ? and `zp_tickets`.`status` in (?, ?)))',
            $final['sql']
        );
        $statusBindings = array_slice($final['bindings'], array_search(1, $final['bindings'], true), 6);
        $this->assertSame([1, 3, 4, 2, 3, 5], $statusBindings, 'project 1: New + In progress; project 2: New + In progress (its 4 is Done)');
    }

    public function test_done_without_a_project_uses_the_labels_of_each_project_with_tickets(): void
    {
        $final = $this->search(['status' => 'done']);

        $this->assertStringContainsString(
            '((`zp_tickets`.`projectId` = ? and `zp_tickets`.`status` in (?, ?)) or (`zp_tickets`.`projectId` = ? and `zp_tickets`.`status` in (?)))',
            $final['sql']
        );
    }

    public function test_archived_is_never_open_and_other_not_counted_statuses_stay_in_the_list(): void
    {
        $final = $this->search(['status' => 'not_done', 'currentProject' => 3]);

        $this->assertStringContainsString('(`zp_tickets`.`projectId` = ? and `zp_tickets`.`status` in (?, ?))', $final['sql']);
        $this->assertContains(7, $final['bindings']);
        $this->assertNotContains(-1, $final['bindings']);
    }

    public function test_archived_is_done_for_a_status_type_filter_whatever_its_own_type(): void
    {
        $inStatuses = fn (string $list): string => '(`zp_tickets`.`projectId` = ? and `zp_tickets`.`status` in ('.$list.'))';

        // In progress: status 4 only. Done: status 0 and archived.
        $this->assertStringContainsString($inStatuses('?'), $this->search(['statusType' => 'INPROGRESS', 'currentProject' => 4])['sql']);
        $this->assertStringContainsString($inStatuses('?, ?'), $this->search(['statusType' => 'DONE', 'currentProject' => 4])['sql']);
    }

    public function test_not_done_with_no_matching_projects_finds_nothing(): void
    {
        $final = $this->search(['status' => 'not_done'], []);

        $this->assertStringContainsString('1 = 0', $final['sql'], 'no tickets to look at, so nothing, never "everything"');
    }

    public function test_not_done_across_listed_projects_applies_each_projects_own_labels(): void
    {
        // Before, the "not done" ids of all listed projects were pooled, so project 2's Done
        // status 4 slipped through because 4 is In progress in project 1.
        $final = $this->search(['status' => 'not_done', 'projects' => '1,2']);

        $this->assertStringContainsString('(`zp_tickets`.`projectId` = ? and `zp_tickets`.`status` in (?, ?))', $final['sql']);
        $this->assertCount(1, $this->selects, 'listed projects need no lookup query');
    }

    /**
     * The due-date filter used for overdue to-dos: before the given UTC time,
     * and never a to-do without a due date (NULL, '0000-00-00 …' or '1969-12-31 …').
     */
    public function test_due_before_leaves_out_to_dos_without_a_due_date(): void
    {
        $final = $this->search(['dueBefore' => '2026-12-23 08:00:00']);

        $this->assertStringContainsString(
            '`zp_tickets`.`dateToFinish` is not null and `zp_tickets`.`dateToFinish` >= ? and `zp_tickets`.`dateToFinish` < ?',
            $final['sql']
        );
        $at = array_search('1970-01-01 00:00:00', $final['bindings'], true);
        $this->assertNotFalse($at);
        $this->assertSame('2026-12-23 08:00:00', $final['bindings'][$at + 1]);
    }
}
