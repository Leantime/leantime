<?php

namespace Unit\app\Domain\Install;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Leantime\Domain\Install\Repositories\Install;
use Leantime\Domain\Install\Services\SchemaBuilder;
use Unit\TestCase;

/**
 * update_sql_30543 widens the long-text columns to MEDIUMTEXT, so docs, boards and notes over
 * 64 KB are stored whole, and SchemaBuilder creates them that way.
 *
 * TEXT and MEDIUMTEXT only differ on MySQL and MariaDB, so these tests build a throwaway database
 * on the test server. Without a server they are skipped; the unit test workflow has one.
 */
class UpdateSql30543Test extends TestCase
{
    /** Columns every install upgraded from before 3.7.0 already has as MEDIUMTEXT. */
    private const WIDE_SINCE_2_4_6 = [
        'zp_canvas_items' => ['description', 'data', 'data1', 'data2', 'data3', 'data4', 'data5'],
        'zp_projects' => ['menuType', 'psettings', 'avatar', 'cover'],
        'zp_settings' => ['value'],
    ];

    /** Columns that also became MEDIUMTEXT on installs older than 2.0.4, in the utf8mb4 conversion. */
    private const WIDE_SINCE_2_0_4 = [
        'zp_canvas_items' => ['assumptions', 'conclusion'],
        'zp_projects' => ['details'],
        'zp_tickets' => ['description', 'acceptanceCriteria'],
        'zp_comment' => ['text'],
        'zp_note' => ['description'],
        'zp_calendar' => ['description'],
        'zp_gcallinks' => ['url'],
        'zp_user' => ['description', 'settings'],
        'zp_timesheets' => ['description'],
    ];

    private ?Connection $connection = null;

    private string $database = '';

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            $this->connection->unprepared('drop database if exists `'.$this->database.'`');
            $this->connection->disconnect();
            $this->connection = null;
        }

        parent::tearDown();
    }

    /** Builds a new install's tables in a database of their own. */
    private function newInstall(): Connection
    {
        $config = config('database.connections.mysql');
        $config['options'][\PDO::ATTR_PERSISTENT] = false;
        $config['options'][\PDO::ATTR_TIMEOUT] = 5;
        $this->database = 'leantime_schema_test_'.bin2hex(random_bytes(4));

        try {
            config(['database.connections.schema_server' => ['database' => null] + $config]);
            DB::connection('schema_server')->unprepared('create database `'.$this->database.'` character set utf8mb4 collate utf8mb4_unicode_ci');
            DB::connection('schema_server')->disconnect();
        } catch (\PDOException $e) {
            $this->markTestSkipped('Needs a MySQL or MariaDB server: '.$e->getMessage());
        }

        config([
            'database.connections.schema_test' => ['database' => $this->database] + $config,
            'database.default' => 'schema_test',
        ]);
        Facade::clearResolvedInstance('db.schema');

        $this->connection = DB::connection('schema_test');
        app()->make(SchemaBuilder::class)->createAllTables();

        return $this->connection;
    }

    private function installer(Connection $connection): Install
    {
        $install = (new \ReflectionClass(Install::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Install::class, 'connection'))->setValue($install, $connection);

        return $install;
    }

    /** @param  array<string, array<int, string>>  $columnsByTable */
    private function narrowToText(Connection $connection, array $columnsByTable): void
    {
        foreach ($columnsByTable as $table => $columns) {
            $connection->unprepared('alter table `'.$table.'` '.implode(', ', array_map(
                fn (string $column): string => 'modify `'.$column.'` text null',
                $columns
            )));
        }
    }

    /** @return array<string, string> "table.column" => everything that defines the column */
    private function columnDefinitions(Connection $connection): array
    {
        $columns = $connection->select(
            'select concat(table_name, \'.\', column_name) as name, concat_ws(\'|\', column_type, is_nullable, coalesce(column_default, \'NULL\'), collation_name, column_comment) as definition
                from information_schema.columns where table_schema = ? order by 1',
            [$this->database]
        );

        return array_column(array_map(fn ($column): array => (array) $column, $columns), 'definition', 'name');
    }

    /** A new install has every long-text column wide, with nothing left for the update step. */
    public function test_new_installs_create_the_long_text_columns_wide(): void
    {
        $connection = $this->newInstall();
        $definitions = $this->columnDefinitions($connection);

        foreach (array_merge_recursive(self::WIDE_SINCE_2_4_6, self::WIDE_SINCE_2_0_4) as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertStringStartsWith('mediumtext|YES|', $definitions[$table.'.'.$column] ?? 'missing', $table.'.'.$column);
            }
        }

        $connection->enableQueryLog();
        $this->assertTrue($this->installer($connection)->update_sql_30543());
        $this->assertSame([], preg_grep('/^alter/i', array_column($connection->getQueryLog(), 'query')));
    }

    /** @return array<string, array{array<int, array<string, array<int, string>>>}> */
    public static function olderInstalls(): array
    {
        return [
            'installed new since 3.7.0' => [[self::WIDE_SINCE_2_4_6, self::WIDE_SINCE_2_0_4]],
            'upgraded from 2.0.4 or later' => [[self::WIDE_SINCE_2_0_4]],
            'upgraded from before 2.0.4' => [[]],
        ];
    }

    /**
     * @dataProvider olderInstalls
     *
     * @param  array<int, array<string, array<int, string>>>  $textColumns
     */
    public function test_older_installs_end_up_with_the_columns_of_a_new_one(array $textColumns): void
    {
        $connection = $this->newInstall();
        $newInstall = $this->columnDefinitions($connection);
        foreach ($textColumns as $columnsByTable) {
            $this->narrowToText($connection, $columnsByTable);
        }

        $this->assertTrue($this->installer($connection)->update_sql_30543());
        $this->assertSame($newInstall, $this->columnDefinitions($connection));

        // Running it again changes nothing.
        $connection->enableQueryLog();
        $this->assertTrue($this->installer($connection)->update_sql_30543());
        $this->assertSame([], preg_grep('/^alter/i', array_column($connection->getQueryLog(), 'query')));
        $this->assertSame($newInstall, $this->columnDefinitions($connection));
    }

    /** 200 KB of text is cut off in a TEXT column and stored whole after the update. */
    public function test_long_content_is_stored_whole_after_the_update(): void
    {
        $connection = $this->newInstall();
        $this->narrowToText($connection, self::WIDE_SINCE_2_4_6);
        $content = str_repeat('Größe 😀 ', 16000).'the end';
        $this->assertGreaterThan(200 * 1024, strlen($content));

        $id = $connection->table('zp_canvas_items')->insertGetId(['description' => $content, 'data' => 'kept as it was']);
        $this->assertLessThan(65536, strlen($connection->table('zp_canvas_items')->find($id)->description), 'TEXT cuts it off without an error');

        $this->assertTrue($this->installer($connection)->update_sql_30543());

        $connection->table('zp_canvas_items')->where('id', $id)->update(['description' => $content]);
        $row = $connection->table('zp_canvas_items')->find($id);
        $this->assertSame($content, $row->description);
        $this->assertSame('kept as it was', $row->data);
    }

    /** Null setting, character set, collation, comment and wider types stay as they were. */
    public function test_a_column_keeps_everything_but_its_type(): void
    {
        $connection = $this->newInstall();
        $connection->unprepared("alter table `zp_user`
            modify `description` text character set latin1 collate latin1_german1_ci not null comment 'it''s \"notes\", text',
            modify `settings` longtext null");

        $this->assertTrue($this->installer($connection)->update_sql_30543());

        $definitions = $this->columnDefinitions($connection);
        $this->assertSame('mediumtext|NO|NULL|latin1_german1_ci|it\'s "notes", text', $definitions['zp_user.description']);
        $this->assertStringStartsWith('longtext|', $definitions['zp_user.settings']);
    }

    /** MySQL refuses to rebuild zp_canvas_items in the old COMPACT row format. */
    public function test_a_table_in_the_old_row_format_is_widened_too(): void
    {
        $connection = $this->newInstall();
        $connection->unprepared('set session innodb_strict_mode = 0');
        // The old format holds 767 bytes per index column, too few for these indexes.
        foreach ($connection->getSchemaBuilder()->getIndexes('zp_canvas_items') as $index) {
            if (! $index['primary']) {
                $connection->unprepared('alter table `zp_canvas_items` drop index `'.$index['name'].'`');
            }
        }
        $connection->unprepared('alter table `zp_canvas_items` modify `description` text null, row_format = compact');
        $connection->unprepared('set session innodb_strict_mode = 1');

        $this->assertTrue($this->installer($connection)->update_sql_30543());
        $this->assertStringStartsWith('mediumtext|', $this->columnDefinitions($connection)['zp_canvas_items.description']);
    }

    public function test_missing_tables_are_skipped(): void
    {
        $connection = $this->newInstall();
        $this->narrowToText($connection, self::WIDE_SINCE_2_4_6);
        $connection->unprepared('drop table `zp_canvas_items`');

        $this->assertTrue($this->installer($connection)->update_sql_30543());
        $this->assertStringStartsWith('mediumtext|', $this->columnDefinitions($connection)['zp_settings.value']);
    }

    /** PostgreSQL's text type has no limit, so nothing is read or changed there. */
    public function test_other_databases_are_left_alone(): void
    {
        $connection = new SqliteStandInForInstalledDatabase('pgsql');
        $connection->enableQueryLog();

        $this->assertTrue($this->installer($connection)->update_sql_30543());
        $this->assertSame([], $connection->getQueryLog());
    }
}
