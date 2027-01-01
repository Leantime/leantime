<?php

namespace Unit\app\Core\Db;

use Leantime\Core\Configuration\Environment;
use Leantime\Core\Db\DatabaseBackup;
use Unit\TestCase;

/**
 * A backup only counts when it is whole. A failed one says why and leaves no file behind, and an
 * earlier backup is never replaced. Runs a stand-in for the backup tool, a small shell script.
 */
final class DatabaseBackupTest extends TestCase
{
    private string $folder;

    private string $tool;

    protected function setUp(): void
    {
        parent::setUp();

        $this->folder = 'storage/framework/testing-backup-'.uniqid();
        mkdir(APP_ROOT.'/'.$this->folder, 0755, true);
        $this->tool = APP_ROOT.'/'.$this->folder.'/tool.sh';
    }

    protected function tearDown(): void
    {
        foreach (glob(APP_ROOT.'/'.$this->folder.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir(APP_ROOT.'/'.$this->folder);

        parent::tearDown();
    }

    /**
     * @param  string  $whatItDoes  Shell commands; $FILE is the file the backup goes to.
     * @param  array<string, mixed>  $connection
     */
    private function backup(string $whatItDoes, array $connection = [], bool $oldTables = false): DatabaseBackup
    {
        file_put_contents($this->tool, <<<SH
            #!/bin/sh
            [ "\$1" = "--version" ] && echo "mysqldump from 11.8.10-MariaDB" && exit 0
            for argument in "\$@"; do case "\$argument" in --result-file=*) FILE="\${argument#--result-file=}";; esac; done
            $whatItDoes
            SH);
        chmod($this->tool, 0755);

        $config = app(Environment::class);
        $config->dbBackupPath = $this->folder.'/';

        return new class($config, $this->tool, $connection, $oldTables) extends DatabaseBackup
        {
            public function __construct(Environment $config, private readonly string $tool, private readonly array $connection, private readonly bool $oldTables)
            {
                parent::__construct($config);
            }

            protected function connection(): array
            {
                return $this->connection + ['driver' => 'mysql', 'host' => 'db', 'port' => '3306', 'database' => 'leantime', 'username' => 'lean', 'password' => 'secret'];
            }

            protected function hasTablesToLock(): bool
            {
                return $this->oldTables;
            }

            protected function tool(): string
            {
                return $this->tool;
            }
        };
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        return array_values(array_diff(scandir(APP_ROOT.'/'.$this->folder) ?: [], ['.', '..', 'tool.sh']));
    }

    private function failureOf(DatabaseBackup $backup): string
    {
        try {
            $backup->create();
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }

        $this->fail('The backup counted as made.');
    }

    public function test_a_whole_backup_is_kept(): void
    {
        $file = $this->backup('printf "CREATE TABLE t;\n-- Dump completed on 2026-12-22\n" > "$FILE"')->create();

        $this->assertSame([basename($file)], $this->files());
        $this->assertStringContainsString('CREATE TABLE t', (string) file_get_contents($file));
    }

    public function test_a_failed_backup_says_why_and_leaves_no_file(): void
    {
        $message = $this->failureOf($this->backup('touch "$FILE"; echo "mysqldump: Deprecated program name." >&2; echo "Got error: 1045: Access denied" >&2; exit 2'));

        $this->assertSame('Got error: 1045: Access denied', $message);
        $this->assertSame([], $this->files());
    }

    public function test_an_empty_backup_does_not_count(): void
    {
        $this->assertStringContainsString('empty or cut off', $this->failureOf($this->backup('touch "$FILE"')));
        $this->assertSame([], $this->files());
    }

    public function test_a_cut_off_backup_does_not_count(): void
    {
        $this->assertStringContainsString('empty or cut off', $this->failureOf($this->backup('echo "CREATE TABLE t;" > "$FILE"')));
        $this->assertSame([], $this->files());
    }

    public function test_the_closing_line_only_counts_at_the_end(): void
    {
        $message = $this->failureOf($this->backup('printf "INSERT INTO t VALUES (\'x\n-- Dump completed\n more" > "$FILE"'));

        $this->assertStringContainsString('empty or cut off', $message);
    }

    public function test_two_backups_at_the_same_time_use_their_own_file(): void
    {
        $names = APP_ROOT.'/'.$this->folder.'/names';
        $this->backup('echo "$FILE" >> '.$names.'; printf "a\n-- Dump completed\n" > "$FILE"')->create();
        $this->backup('echo "$FILE" >> '.$names.'; printf "b\n-- Dump completed\n" > "$FILE"')->create();

        $this->assertCount(2, array_unique(file($names, FILE_IGNORE_NEW_LINES)));
    }

    public function test_a_second_backup_keeps_the_first(): void
    {
        $first = $this->backup('printf "one\n-- Dump completed\n" > "$FILE"')->create();
        $second = $this->backup('printf "two\n-- Dump completed\n" > "$FILE"')->create();
        $this->failureOf($this->backup('exit 2'));

        $this->assertNotSame($first, $second);
        $this->assertStringStartsWith('one', (string) file_get_contents($first));
        $this->assertStringStartsWith('two', (string) file_get_contents($second));
    }

    public function test_connection_settings_go_through_the_option_file(): void
    {
        $file = $this->backup('{ echo "$@"; echo "-- Dump completed"; } > "$FILE"')->create();

        $this->assertStringNotContainsString('secret', (string) file_get_contents($file));
    }

    public function test_postgresql_is_turned_down_with_a_reason(): void
    {
        $this->assertStringContainsString('pg_dump', $this->failureOf($this->backup('exit 0', ['driver' => 'pgsql'])));
    }

    public function test_special_characters_reach_the_tool_unchanged(): void
    {
        $options = DatabaseBackup::optionFile(['host' => 'db', 'username' => 'lean', 'password' => 'p\'a"s $x\\#1;&%é'], true);

        $this->assertStringContainsString('password="p\'a\\"s $x\\\\#1;&%é"', $options);
    }

    public function test_each_tool_gets_only_the_options_it_knows(): void
    {
        $mysql = DatabaseBackup::optionFile(['host' => 'db'], false);
        $mariaDb = DatabaseBackup::optionFile(['host' => 'db'], true);

        $this->assertStringContainsString('column-statistics=0', $mysql);
        $this->assertStringNotContainsString('column-statistics', $mariaDb);
        $this->assertStringContainsString('skip-ssl-verify-server-cert', $mariaDb);
        $this->assertStringNotContainsString('skip-ssl-verify-server-cert', $mysql);
    }

    public function test_a_connection_that_checks_the_certificate_is_kept_that_way(): void
    {
        $options = DatabaseBackup::optionFile(['host' => 'db', 'options' => [\PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true, \PDO::MYSQL_ATTR_SSL_CA => '/etc/ca.pem']], true);

        $this->assertStringNotContainsString('skip-ssl-verify-server-cert', $options);
        $this->assertStringContainsString("\nssl-verify-server-cert\n", $options);
        $this->assertStringContainsString('ssl-ca="/etc/ca.pem"', $options);
    }

    public function test_older_tables_are_locked_and_newer_ones_are_not(): void
    {
        $keep = '{ echo "$@"; echo "-- Dump completed"; } > "$FILE"';
        $new = (string) file_get_contents($this->backup($keep)->create());
        $old = (string) file_get_contents($this->backup($keep, oldTables: true)->create());

        $this->assertStringContainsString('--single-transaction', $new);
        $this->assertStringContainsString('--lock-tables', $old);
        $this->assertStringNotContainsString('--single-transaction', $old);
    }

    public function test_it_connects_the_way_leantime_does(): void
    {
        $this->assertStringContainsString('socket="/run/mysql.sock"', DatabaseBackup::optionFile(['host' => 'localhost', 'unix_socket' => '/run/mysql.sock'], false));
        $this->assertStringContainsString("host=\"db\"\nport=\"3307\"", DatabaseBackup::optionFile(['host' => 'db', 'port' => '3307'], false));
    }
}
