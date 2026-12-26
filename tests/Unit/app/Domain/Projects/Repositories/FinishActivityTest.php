<?php

namespace Unit\app\Domain\Projects\Repositories;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Leantime\Domain\Projects\Repositories\Projects as ProjectRepository;
use Unit\TestCase;

/**
 * Whether something was finished lately, read from the status history.
 */
final class FinishActivityTest extends TestCase
{
    /**
     * @dataProvider histories
     *
     * @param  array<string, mixed>  $ticket
     * @param  array<string, mixed>  $history
     */
    public function test_only_a_to_do_finished_since_the_date_counts(bool $expected, array $ticket = [], array $history = []): void
    {
        $connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $schema = $connection->getSchemaBuilder();
        $schema->create('zp_projects', function (Blueprint $table): void {
            $table->increments('id');
            $table->dateTime('created')->nullable();
            $table->integer('state')->nullable();
        });
        $schema->create('zp_tickets', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('projectId');
            $table->string('type');
            $table->integer('status');
        });
        $schema->create('zp_tickethistory', function (Blueprint $table): void {
            $table->integer('ticketId');
            $table->string('changeType');
            $table->string('changeValue');
            $table->dateTime('dateModified');
        });
        $connection->table('zp_projects')->insert(['id' => 5, 'created' => '2026-01-01 00:00:00']);
        $connection->table('zp_tickets')->insert([...['id' => 1, 'projectId' => 5, 'type' => 'task', 'status' => 0], ...$ticket]);
        $connection->table('zp_tickethistory')->insert([...['ticketId' => 1, 'changeType' => 'status', 'changeValue' => '0', 'dateModified' => '2026-12-20 10:00:00'], ...$history]);

        $repository = (new \ReflectionClass(ProjectRepository::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ProjectRepository::class, 'connection'))->setValue($repository, $connection);

        $this->assertSame(
            ['closed' => false, 'created' => '2026-01-01 00:00:00', 'finishedSince' => $expected],
            $repository->getFinishActivity(5, [0, -1], '2026-12-11 00:00:00')
        );
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function histories(): array
    {
        return [
            'finished lately' => [true],
            'finished before' => [false, [], ['dateModified' => '2026-12-10 10:00:00']],
            'reopened since' => [false, ['status' => 3]],
            'another change' => [false, [], ['changeType' => 'priority']],
            'a milestone' => [false, ['type' => 'milestone']],
            'another project' => [false, ['projectId' => 6]],
        ];
    }
}
