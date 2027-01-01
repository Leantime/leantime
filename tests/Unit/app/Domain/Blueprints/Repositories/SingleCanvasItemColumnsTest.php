<?php

namespace Unit\app\Domain\Blueprints\Repositories;

use Codeception\Test\Feature\Stub;
use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Core\Db\Db;
use Leantime\Domain\Blueprints\Repositories\Blueprints as BlueprintsRepository;
use Leantime\Domain\Tickets\Repositories\Tickets;
use Unit\TestCase;

/**
 * The item window saves every field it shows. A field that can be written but isn't read here
 * opens blank, and the next save stores the blank.
 */
final class SingleCanvasItemColumnsTest extends TestCase
{
    use Stub;

    public function test_every_field_a_window_can_write_is_read_back(): void
    {
        $columns = (new \ReflectionClassConstant(BlueprintsRepository::class, 'PATCHABLE_COLUMNS'))->getValue();
        $this->assertContains('why_this_matters', $columns);
        $this->assertContains('starting_picture', $columns);

        $connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $others = ['author', 'created', 'modified', 'canvasId', 'data2', 'data3', 'data4', 'data5'];
        $connection->statement('CREATE TABLE zp_canvas_items (id INTEGER PRIMARY KEY, "'.implode('", "', [...$columns, ...$others]).'")');
        $connection->statement('CREATE TABLE zp_canvas (id INTEGER PRIMARY KEY, title)');
        $connection->statement('CREATE TABLE zp_user (id INTEGER PRIMARY KEY, firstname, lastname)');
        $connection->statement('CREATE TABLE zp_tickets (id INTEGER PRIMARY KEY, headline, editTo, status, storypoints, milestoneid, type)');

        $stored = array_combine($columns, array_map(fn (string $column): string => 'stored '.$column, $columns));
        $connection->table('zp_canvas_items')->insert($stored + ['id' => 5, 'canvasId' => 2]);

        $repository = new BlueprintsRepository(
            $this->make(Db::class, ['getConnection' => fn (): SQLiteConnection => $connection]),
            $this->make(Tickets::class, ['getStatusListGroupedByType' => fn (): array => ['DONE' => 'IN (0)']]),
            $this->make(DatabaseHelper::class, [
                'wrapColumn' => fn (string $column): string => $connection->getQueryGrammar()->wrap($column),
                'castAs' => fn (string $column, string $type): string => 'CAST('.$column.' AS TEXT)',
            ]),
        );

        $item = $repository->getSingleCanvasItem(5);

        $this->assertIsArray($item);
        $this->assertEquals($stored, array_intersect_key($item, $stored));
    }
}
