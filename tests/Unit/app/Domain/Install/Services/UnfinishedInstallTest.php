<?php

namespace Unit\app\Domain\Install\Services;

use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Leantime\Domain\Install\Services\SchemaBuilder;
use Leantime\Domain\Install\Services\UnfinishedInstall;
use Unit\TestCase;

/**
 * An install that stopped partway looked like a new install (whose form then always failed) or
 * like an outdated one (whose update then always failed). Runs on a real in-memory database.
 */
final class UnfinishedInstallTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'install_test',
            'database.connections.install_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('install_test');
    }

    private function state(): ?string
    {
        return (new UnfinishedInstall(app(DatabaseManager::class), app(SchemaBuilder::class)))->state();
    }

    private function createAllTables(): void
    {
        app(SchemaBuilder::class)->createAllTables();
    }

    public function test_an_empty_database_is_a_new_install(): void
    {
        $this->assertNull($this->state());
    }

    public function test_another_apps_tables_are_not_leantimes(): void
    {
        Schema::create('wp_posts', fn ($table) => $table->id());

        $this->assertNull($this->state());
    }

    public function test_tables_without_a_users_table_stop_a_new_install(): void
    {
        Schema::create('zp_clients', fn ($table) => $table->id());

        $this->assertSame(UnfinishedInstall::STOPPED, $this->state());
    }

    public function test_data_without_a_users_table_is_never_offered_a_fresh_start(): void
    {
        Schema::create('zp_clients', fn ($table) => $table->id());
        DB::table('zp_clients')->insert(['id' => 1]);

        $this->assertSame(UnfinishedInstall::HAS_DATA, $this->state());
    }

    public function test_an_install_can_go_on_when_every_table_is_there_and_empty(): void
    {
        $this->createAllTables();
        // Leantime adds its built-in work structure on its own when it starts.
        DB::table('zp_work_structures')->insert(['title' => 'Project', 'type' => 'system']);

        $this->assertSame(UnfinishedInstall::CAN_CONTINUE, $this->state());
    }

    public function test_an_install_can_not_go_on_when_a_table_is_missing(): void
    {
        $this->createAllTables();
        Schema::drop('zp_role_permissions');

        $this->assertSame(UnfinishedInstall::STOPPED, $this->state());
    }

    public function test_an_install_can_not_go_on_with_an_older_versions_tables(): void
    {
        $this->createAllTables();
        Schema::table('zp_notifications', fn ($table) => $table->dropColumn('message'));

        $this->assertSame(UnfinishedInstall::STOPPED, $this->state());
    }

    public function test_an_install_with_a_user_is_left_alone(): void
    {
        $this->createAllTables();
        app(SchemaBuilder::class)->insertInitialData(['email' => 'sam@example.com', 'firstname' => 'Sam', 'lastname' => 'Rivera', 'company' => 'Bakery'], 'token');
        DB::table('zp_settings')->delete();

        $this->assertNull($this->state());
    }

    public function test_an_install_whose_users_are_gone_is_left_alone(): void
    {
        $this->createAllTables();
        DB::table('zp_settings')->insert(['key' => 'db-version', 'value' => '3.5.40']);

        $this->assertNull($this->state());
    }

    public function test_other_data_without_a_user_is_left_alone(): void
    {
        $this->createAllTables();
        DB::table('zp_clients')->insert(['id' => 1, 'name' => 'Bakery']);

        $this->assertNull($this->state());
    }

    public function test_a_work_structure_someone_made_is_data(): void
    {
        $this->createAllTables();
        Schema::drop('zp_user');
        DB::table('zp_work_structures')->insert(['title' => 'Project', 'type' => 'system']);
        $this->assertSame(UnfinishedInstall::STOPPED, $this->state());

        DB::table('zp_work_structures')->insert(['title' => 'Our way of working', 'type' => 'custom']);
        $this->assertSame(UnfinishedInstall::HAS_DATA, $this->state());
    }

    public function test_looking_changes_nothing(): void
    {
        Schema::create('zp_clients', fn ($table) => $table->id());
        $before = Schema::getTableListing();

        $this->state();

        $this->assertSame($before, Schema::getTableListing());
    }
}
