<?php

namespace Unit\app\Domain\Reports\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Core\Db\Db;
use Leantime\Core\Modules\ProjectModules;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Reports\Models\ReportPeriod;
use Leantime\Domain\Reports\Repositories\ReportActivity;
use Leantime\Domain\Reports\Services\DefaultReportPeriod;
use Leantime\Domain\Tickets\Repositories\Tickets;
use Unit\TestCase;

/**
 * A strategy or program report opens on the last quarter, or on this one when nothing was
 * recorded in the last one, in the strategy or program and everything under it.
 */
final class DefaultReportPeriodTest extends TestCase
{
    private const STRATEGY = 3;

    /** A project in a program of the strategy. */
    private const PROJECT = 7;

    private const TICKET = 70;

    /** A project of the strategy without the Reports module. */
    private const REPORTS_OFF = 8;

    private SQLiteConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $schema = $this->connection->getSchemaBuilder();
        $schema->create('zp_projects', fn (Blueprint $table): array => [$table->integer('id'), $table->integer('parent')->nullable()]);
        $schema->create('zp_tickets', fn (Blueprint $table): array => [$table->integer('id'), $table->integer('projectId'), $table->string('type')->default('task'), $table->integer('status')->nullable()->default(3), $table->dateTime('editTo')->nullable(), $table->dateTime('modified')->nullable()]);
        $schema->create('zp_tickethistory', fn (Blueprint $table): array => [$table->increments('id'), $table->integer('ticketId'), $table->string('changeType'), $table->string('changeValue')->nullable(), $table->dateTime('dateModified')]);
        $schema->create('zp_timesheets', fn (Blueprint $table): array => [$table->integer('ticketId'), $table->float('hours'), $table->dateTime('workDate')]);
        $schema->create('zp_comment', fn (Blueprint $table): array => [$table->string('module'), $table->integer('moduleId'), $table->dateTime('date'), $table->string('status')->nullable()]);

        $this->connection->table('zp_projects')->insert([
            ['id' => self::STRATEGY, 'parent' => null], ['id' => 5, 'parent' => self::STRATEGY], ['id' => self::PROJECT, 'parent' => 5], ['id' => self::REPORTS_OFF, 'parent' => self::STRATEGY], ['id' => 99, 'parent' => null],
        ]);
        $this->connection->table('zp_tickets')->insert([['id' => self::TICKET, 'projectId' => self::PROJECT], ['id' => 990, 'projectId' => 99], ['id' => 80, 'projectId' => self::REPORTS_OFF]]);
    }

    /**
     * @dataProvider records
     *
     * @param  array<string, mixed>|null  $row
     * @param  int[]  $canOpen
     */
    public function test_opens_on_the_last_quarter_unless_it_is_empty(bool $isLastQuarter, ?string $table = null, ?array $row = null, array $canOpen = [self::STRATEGY, 5, self::PROJECT, self::REPORTS_OFF, 99]): void
    {
        $inLastQuarter = ReportPeriod::lastQuarter()->from->addDays(10)->format('Y-m-d H:i:s');
        if ($table !== null) {
            $this->connection->table($table)->insert(array_map(fn (mixed $value): mixed => $value === 'last quarter' ? $inLastQuarter : ($value === 'today' ? gmdate('Y-m-d H:i:s') : $value), $row));
        }

        $db = (new \ReflectionClass(Db::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Db::class, 'connection'))->setValue($db, $this->connection);
        $projects = $this->createMock(Projects::class);
        $projects->method('getAccessibleProjectIds')->willReturn($canOpen);
        $tickets = $this->createMock(Tickets::class);
        $tickets->method('getStateLabels')->willReturn([-1 => ['statusType' => 'DONE'], 0 => ['statusType' => 'DONE'], 3 => ['statusType' => 'NEW']]);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturnCallback(fn (string $permission, int $id): bool => $id !== self::REPORTS_OFF);

        $service = new DefaultReportPeriod(new ReportActivity($db, new DatabaseHelper($this->connection)), $projects, $tickets, $this->createMock(ProjectModules::class));
        $service->setPermissionService($permissions);
        $period = $service->forProjectTree(self::STRATEGY);

        $this->assertSame($isLastQuarter ? ReportPeriod::PRESET_LAST_QUARTER : ReportPeriod::PRESET_THIS_QUARTER, $period->preset);
        $this->assertSame(! $isLastQuarter, $period->isSoFar);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function records(): array
    {
        $update = ['module' => 'project', 'moduleId' => self::STRATEGY, 'date' => 'last quarter', 'status' => 'green'];
        $hours = ['ticketId' => self::TICKET, 'hours' => 2, 'workDate' => 'last quarter'];
        $change = ['ticketId' => self::TICKET, 'changeType' => 'status', 'changeValue' => '0', 'dateModified' => 'last quarter'];
        $milestone = ['id' => 71, 'projectId' => self::PROJECT, 'type' => 'milestone', 'status' => 0, 'editTo' => 'last quarter'];

        return [
            'nothing recorded' => [false],
            'a status update' => [true, 'zp_comment', $update],
            'a status update today' => [false, 'zp_comment', ['date' => 'today'] + $update],
            'a comment on a to-do' => [false, 'zp_comment', ['module' => 'ticket'] + $update],
            'hours in a project of a program' => [true, 'zp_timesheets', $hours],
            'hours in another project' => [false, 'zp_timesheets', ['ticketId' => 990] + $hours],
            'hours in a project the person cannot open' => [false, 'zp_timesheets', $hours, [self::STRATEGY, 5]],
            'a finished to-do' => [true, 'zp_tickethistory', $change],
            'a to-do that was started' => [false, 'zp_tickethistory', ['changeValue' => '3'] + $change],
            'an archived to-do' => [false, 'zp_tickethistory', ['changeValue' => '-1'] + $change],
            'a finished milestone without a history' => [true, 'zp_tickets', $milestone],
            'a finished milestone without an end date' => [true, 'zp_tickets', ['editTo' => null, 'modified' => 'last quarter'] + $milestone],
            'a milestone without a status' => [false, 'zp_tickets', ['status' => null] + $milestone],
            'a status change without a value' => [false, 'zp_tickethistory', ['changeValue' => ''] + $change],
            'hours in a project without reports' => [false, 'zp_timesheets', ['ticketId' => 80] + $hours],
            'an open milestone' => [false, 'zp_tickets', ['status' => 3] + $milestone],
        ];
    }
}
