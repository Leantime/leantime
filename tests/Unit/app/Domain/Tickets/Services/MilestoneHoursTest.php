<?php

declare(strict_types=1);

namespace Unit\app\Domain\Tickets\Services;

use Illuminate\Database\SQLiteConnection;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Unit\TestCase;

/**
 * "Logged hours" of a milestone are the hours on its to-dos, plus any logged on the milestone itself.
 * To-dos of another project don't count: the person may not have access to it.
 */
final class MilestoneHoursTest extends TestCase
{
    public function test_a_milestone_has_its_own_hours_and_those_of_its_to_dos(): void
    {
        $db = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $db->statement('create table zp_tickets (id integer, type text, milestoneid integer, projectId integer)');
        $db->statement('create table zp_timesheets (ticketId integer, hours real, workDate text)');
        $db->table('zp_tickets')->insert([
            ['id' => 1, 'type' => 'milestone', 'milestoneid' => 0, 'projectId' => 5],
            ['id' => 2, 'type' => 'Milestone', 'milestoneid' => 1, 'projectId' => 5],
            ['id' => 3, 'type' => 'milestone', 'milestoneid' => 0, 'projectId' => 5],
            ['id' => 11, 'type' => 'task', 'milestoneid' => 1, 'projectId' => 5],
            ['id' => 12, 'type' => null, 'milestoneid' => 1, 'projectId' => 5],
            ['id' => 13, 'type' => 'task', 'milestoneid' => 9, 'projectId' => 5],
            ['id' => 14, 'type' => 'task', 'milestoneid' => 1, 'projectId' => 8], // another project, maybe a private one
        ]);
        $db->table('zp_timesheets')->insert([
            ['ticketId' => 1, 'hours' => 1, 'workDate' => '2026-10-01'],
            ['ticketId' => 11, 'hours' => 5.5, 'workDate' => '2026-10-01'],
            ['ticketId' => 12, 'hours' => 2, 'workDate' => '2026-10-02'],
            ['ticketId' => 11, 'hours' => 50, 'workDate' => null],
            ['ticketId' => 2, 'hours' => 40, 'workDate' => '2026-10-02'],
            ['ticketId' => 13, 'hours' => 30, 'workDate' => '2026-10-02'],
            ['ticketId' => 14, 'hours' => 70, 'workDate' => '2026-10-02'],
        ]);
        $repository = (new \ReflectionClass(TicketRepository::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(TicketRepository::class, 'connection'))->setValue($repository, $db);
        $service = (new \ReflectionClass(TicketService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(TicketService::class, 'ticketRepository'))->setValue($service, $repository);

        $rows = [['id' => 1, 'type' => 'milestone'], ['id' => 3, 'type' => 'milestone'], ['id' => 11, 'type' => 'task']];
        $expected = [1 => '8.50', 3 => '0.00'];

        $this->assertSame($expected, $service->getLoggedHoursOfMilestones($rows), 'rows of the project table');
        $this->assertSame($expected, $service->getLoggedHoursOfMilestones(array_map(fn (array $row) => (object) $row, $rows)), 'rows of the table of all projects');
        $this->assertSame([2 => '40.00'], $service->getLoggedHoursOfMilestones([['id' => 2, 'type' => 'Milestone']]), 'depends on milestone 1, but its hours are its own');
        $this->assertSame([], $service->getLoggedHoursOfMilestones([]));
    }
}
