<?php

namespace Unit\app\Domain\Install;

use Illuminate\Support\Facades\Schema;
use Leantime\Domain\Install\Repositories\Install;
use Leantime\Domain\Install\Services\SchemaBuilder;
use Unit\TestCase;

/**
 * update_sql_30544 adds the push columns to zp_access_tokens on installs created with 3.9.0 to
 * 3.12.0, which started past update_sql_30504 with a table that didn't have them.
 */
final class UpdateSql30544Test extends TestCase
{
    private const PUSH_COLUMNS = ['push_token', 'push_platform', 'push_provider', 'push_token_updated_at', 'push_invalidated_at'];

    private function installer(SqliteStandInForInstalledDatabase $connection): Install
    {
        $install = (new \ReflectionClass(Install::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Install::class, 'connection'))->setValue($install, $connection);

        return $install;
    }

    public function test_the_missing_columns_and_index_are_added_and_sign_ins_are_kept(): void
    {
        $connection = new SqliteStandInForInstalledDatabase;
        $connection->statement('CREATE TABLE zp_access_tokens (id INTEGER PRIMARY KEY, tokenable_id INTEGER, token TEXT)');
        $connection->table('zp_access_tokens')->insert(['id' => 1, 'tokenable_id' => 7, 'token' => 'abc']);
        $installer = $this->installer($connection);

        $this->assertTrue($installer->update_sql_30544());
        $this->assertTrue($installer->update_sql_30544(), 'A second run changes nothing');

        // The read that every phone notification starts with (Push::send()).
        $row = $connection->table('zp_access_tokens')
            ->whereNull('push_token')
            ->whereNull('push_invalidated_at')
            ->first(['tokenable_id', 'token', ...self::PUSH_COLUMNS]);
        $this->assertSame('abc', $row->token);
        $this->assertNull($row->push_provider);
        $this->assertTrue($connection->getSchemaBuilder()->hasIndex('zp_access_tokens', 'idx_access_tokens_tokenable_push'));
    }

    public function test_a_table_that_has_the_columns_is_left_alone(): void
    {
        $connection = new SqliteStandInForInstalledDatabase;
        Schema::swap($connection->getSchemaBuilder());
        (new \ReflectionClass(SchemaBuilder::class))->newInstanceWithoutConstructor()->createAccessTokensTable();
        $connection->statementsRun = [];

        $this->assertTrue($this->installer($connection)->update_sql_30544());
        $this->assertSame([], $connection->statementsRun);
    }

    public function test_a_partial_install_is_skipped(): void
    {
        $this->assertTrue($this->installer(new SqliteStandInForInstalledDatabase)->update_sql_30544());
    }
}
