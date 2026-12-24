<?php

namespace Unit\app\Domain\Install;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Leantime\Domain\Install\Repositories\Install;
use Leantime\Domain\Install\Services\SchemaBuilder;
use Unit\TestCase;

/**
 * update_sql_30543 widens the long-text columns from TEXT (64 KB) to MEDIUMTEXT on MySQL and
 * MariaDB. These tests check which statements it runs. What the statements do to real tables and
 * long content is checked against a server in tests/Acceptance/Install/LongTextColumnsTest.php.
 */
final class UpdateSql30543Test extends TestCase
{
    /**
     * @param  array<string, string>  $createTables  Table name => its SHOW CREATE TABLE text.
     * @return SqliteStandInForInstalledDatabase A stand-in that answers SHOW CREATE TABLE and records ALTER TABLE.
     */
    private function database(string $driver, array $createTables = []): SqliteStandInForInstalledDatabase
    {
        $connection = new class($driver) extends SqliteStandInForInstalledDatabase
        {
            /** @var array<string, string> */
            public array $createTables = [];

            /** @var array<int, string> */
            public array $alters = [];

            public function select($query, $bindings = [], $useReadPdo = true)
            {
                if (preg_match('/^show create table [`"](\w+)[`"]$/', $query, $table) === 1) {
                    return [(object) ['Table' => $table[1], 'Create Table' => $this->createTables[$table[1]]]];
                }

                return parent::select($query, $bindings, $useReadPdo);
            }

            public function unprepared($query)
            {
                $this->alters[] = $query;

                return true;
            }
        };

        $connection->createTables = $createTables;
        foreach (array_keys($createTables) as $table) {
            $connection->statement('CREATE TABLE '.$table.' (id INTEGER)');
        }

        return $connection;
    }

    private function update(SqliteStandInForInstalledDatabase $connection): bool|array
    {
        $install = (new \ReflectionClass(Install::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Install::class, 'connection'))->setValue($install, $connection);

        return $install->update_sql_30543();
    }

    public function test_text_columns_are_widened_in_one_statement_and_keep_everything_else(): void
    {
        $connection = $this->database('mysql', ['zp_user' => <<<'SQL'
            CREATE TABLE "zp_user" (
              "id" int NOT NULL AUTO_INCREMENT,
              "description" text CHARACTER SET latin1 COLLATE latin1_german1_ci NOT NULL COMMENT 'it''s "notes", text',
              "settings" text COLLATE utf8mb4_unicode_ci,
              "jobTitle" text,
              PRIMARY KEY ("id")
            ) ENGINE=InnoDB
            SQL]);

        $this->assertTrue($this->update($connection));

        $this->assertSame([
            'alter table "zp_user" modify "description" mediumtext CHARACTER SET latin1 COLLATE latin1_german1_ci NOT NULL COMMENT \'it\'\'s "notes", text\', '
            .'modify "settings" mediumtext COLLATE utf8mb4_unicode_ci',
        ], $connection->alters);
    }

    /** MariaDB spells out the default; without ANSI_QUOTES names are in backticks. */
    public function test_mariadb_definitions_in_backticks_are_understood(): void
    {
        $connection = $this->database('mariadb', ['zp_settings' => "CREATE TABLE `zp_settings` (\n  `key` varchar(175) NOT NULL,\n  `value` text DEFAULT NULL,\n  PRIMARY KEY (`key`)\n) ENGINE=InnoDB"]);

        $this->assertTrue($this->update($connection));

        $this->assertSame(['alter table "zp_settings" modify `value` mediumtext DEFAULT NULL'], $connection->alters);
    }

    /** A second run, or an install that already has wide columns. */
    public function test_wide_columns_are_left_alone(): void
    {
        $connection = $this->database('mysql', ['zp_user' => "CREATE TABLE \"zp_user\" (\n  \"description\" mediumtext COLLATE utf8mb4_unicode_ci,\n  \"settings\" longtext COLLATE utf8mb4_unicode_ci\n) ENGINE=InnoDB"]);

        $this->assertTrue($this->update($connection));

        $this->assertSame([], $connection->alters);
    }

    /** MySQL refuses to rebuild a table with this many text columns in the old row formats. */
    public function test_a_table_in_the_old_row_format_moves_to_dynamic_in_the_same_statement(): void
    {
        $connection = $this->database('mysql', ['zp_note' => "CREATE TABLE \"zp_note\" (\n  \"description\" text\n) ENGINE=InnoDB ROW_FORMAT=COMPACT"]);
        $connection->queueTableStatus = ['table_engine' => 'InnoDB', 'table_row_format' => 'Compact'];

        $this->assertTrue($this->update($connection));

        $this->assertSame(['alter table "zp_note" modify "description" mediumtext, row_format = dynamic'], $connection->alters);
    }

    /** PostgreSQL's text type has no limit. */
    public function test_other_databases_are_left_alone(): void
    {
        $connection = $this->database('pgsql', ['zp_user' => "CREATE TABLE \"zp_user\" (\n  \"description\" text\n)"]);

        $this->assertTrue($this->update($connection));

        $this->assertSame([], $connection->alters);
    }

    /** A new install creates every column the update widens as MEDIUMTEXT. No server is contacted. */
    public function test_a_new_install_has_nothing_left_to_widen(): void
    {
        config([
            'database.connections.pretend' => ['database' => 'none', 'host' => '127.0.0.1', 'port' => 1] + config('database.connections.mysql'),
            'database.default' => 'pretend',
        ]);
        Facade::clearResolvedInstance('db.schema');

        $queries = DB::connection('pretend')->pretend(fn () => app()->make(SchemaBuilder::class)->createAllTables());

        $createTables = [];
        foreach (array_column($queries, 'query') as $query) {
            if (preg_match('/^create table `(\w+)` \((.*)\)/s', $query, $table) === 1) {
                // One column per line, as SHOW CREATE TABLE prints it.
                $createTables[$table[1]] = "CREATE TABLE\n".str_replace(', `', ",\n`", $table[2]);
            }
        }
        $this->assertStringContainsString('`description` mediumtext', $createTables['zp_canvas_items'] ?? '');

        $connection = $this->database('mysql', $createTables);
        $this->assertTrue($this->update($connection));

        $this->assertSame([], $connection->alters);
    }
}
