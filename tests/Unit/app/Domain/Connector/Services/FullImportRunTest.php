<?php

declare(strict_types=1);

namespace Tests\Unit\app\Domain\Connector\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Audit\Repositories\Audit as AuditRepository;
use Leantime\Domain\Connector\Repositories\FullImport as FullImportRepository;
use Leantime\Domain\Connector\Services\FullImport;
use Leantime\Domain\Connector\Services\FullImportRun;
use Leantime\Domain\Connector\Services\FullImportUploads;
use Leantime\Domain\Install\Services\SchemaBuilder;
use Leantime\Domain\Setting\Services\SettingCache;
use Unit\TestCase;

final class FullImportRunTest extends TestCase
{
    private Connection $db;

    private string $folder;

    private bool $turnedOn = true;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'import', 'database.connections.import' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'cache.default' => 'array']);
        $manager = new DatabaseManager(app(), new ConnectionFactory(app()));
        $this->db = $manager->connection();
        DB::swap($manager);
        Schema::swap($this->db->getSchemaBuilder());
        (new \ReflectionClass(SchemaBuilder::class))->newInstanceWithoutConstructor()->createAllTables();
        $this->folder = sys_get_temp_dir().'/leantime-run-'.bin2hex(random_bytes(6));
        mkdir($this->folder.'/stored', recursive: true);

        // What a new Leantime has after its setup and the first steps.
        $this->db->table('zp_clients')->insert(['id' => 1, 'name' => 'Home']);
        $this->db->table('zp_user')->insert(['id' => 1, 'username' => 'Maya@example.org', 'password' => 'hash', 'firstname' => 'Maya', 'role' => '50', 'status' => 'A', 'clientId' => 0, 'twoFAEnabled' => 1, 'twoFASecret' => 'code']);
        $this->db->table('zp_projects')->insert(['id' => 1, 'name' => 'First project']);
        $this->db->table('zp_tickets')->insert(['id' => 1, 'headline' => 'First to-do', 'projectId' => 1]);
        // The setup makes its owner a member twice.
        $this->db->table('zp_relationuserproject')->insert([['userId' => 1, 'projectId' => 1], ['userId' => 1, 'projectId' => 1]]);
        $this->db->table('zp_settings')->insert([
            ['key' => 'db-version', 'value' => '3.5.44'], ['key' => 'companysettings.defaultClientId', 'value' => '1'],
            ['key' => 'usersettings.1.theme', 'value' => 'minimal'], ['key' => 'usersetting.1.ui.help', 'value' => '1'], ['key' => 'projectsettings.1.ticketlabels', 'value' => 'old'],
        ]);
    }

    protected function tearDown(): void
    {
        array_map('unlink', array_merge(glob($this->folder.'/stored/*') ?: [], glob($this->folder.'/*.zip') ?: []));
        rmdir($this->folder.'/stored');
        rmdir($this->folder);
        parent::tearDown();
    }

    public function test_the_file_replaces_what_the_setup_made(): void
    {
        $result = $this->service()->run($this->file(), 'https://new.test');

        $this->assertSame(['clients' => 1, 'people' => 3, 'projects' => 1, 'files' => 1], $result['imported']);
        $this->assertSame([], $result['uploadsLeftOut']);
        $this->assertSame(4, $result['owner'], 'the person with the same email address');
        $this->assertSame([7 => 'Garden'], $this->db->table('zp_projects')->pluck('name', 'id')->all());
        $this->assertSame(0, $this->db->table('zp_tickets')->count() + $this->db->table('zp_relationuserproject')->count());
        $this->assertSame('picture', file_get_contents($this->folder.'/stored/abc.png'));
        $this->assertSame(['db-version', 'user.1.firstLoginCompleted', 'user.4.firstLoginCompleted'], $this->db->table('zp_settings')->orderBy('key')->pluck('key')->all(), 'settings of the old ids are gone');
    }

    public function test_it_counts_again_what_is_here(): void
    {
        $counted = $this->service()->run($this->file(), 'https://new.test')['counted'];

        $this->assertSame(['people' => [3, 3], 'projects' => [1, 1], 'todos' => [0, 0], 'boardItems' => [0, 0], 'comments' => [0, 0], 'files' => [1, 1]], $counted['rows']);
        $this->assertSame([1, 1], [$counted['passwords'], $counted['invitations']], 'Ben needs a password, Ada an invitation, and the owner nothing');
    }

    public function test_a_file_left_out_on_purpose_isnt_missing(): void
    {
        $result = $this->service()->run($this->file(upload: 'abc.svg'), 'https://new.test');

        $this->assertSame(['abc.svg'], $result['uploadsLeftOut']);
        $this->assertSame([0, 0], $result['counted']['rows']['files']);
    }

    public function test_the_owner_keeps_the_password_as_the_person_with_the_same_email(): void
    {
        $this->service()->run($this->file(), 'https://new.test');

        $people = $this->db->table('zp_user')->orderBy('id')->get()->keyBy('id');
        $this->assertSame(['Maya@example.org', 'Maya Old', 'hash', '50', 'code'], [$people[4]->username, $people[4]->firstname, $people[4]->password, $people[4]->role, $people[4]->twoFASecret]);
        $this->assertSame(['ben@example.org', '', '20'], [$people[1]->username, $people[1]->password, $people[1]->role], 'id 1 is someone else now');
        $this->assertCount(3, $people);
    }

    public function test_an_owner_who_is_not_in_the_file_is_added(): void
    {
        $this->db->table('zp_user')->update(['username' => 'new@example.org']);

        $result = $this->service()->run($this->file(), 'https://new.test');

        $this->assertSame([10, [3, 4]], [$result['owner'], $result['counted']['rows']['people']]);
        $owner = $this->db->table('zp_user')->where('username', 'new@example.org')->first();
        $this->assertSame([10, 'hash', '50'], [(int) $owner->id, $owner->password, $owner->role]);
        $this->assertSame(4, $this->db->table('zp_user')->count());
    }

    /** @dataProvider work */
    public function test_nothing_is_replaced_once_there_is_work(string $table, array $rows, string $why = 'not_new'): void
    {
        $this->db->table($table)->insert($rows);
        $before = $this->everything();

        $this->assertRefused($why, $this->file());

        $this->assertSame($before, $this->everything());
        $this->assertSame([], glob($this->folder.'/stored/*'));
    }

    /** @return array<string, array<int, mixed>> */
    public static function work(): array
    {
        return [
            'a second person' => ['zp_user', [['username' => 'x@example.org', 'role' => '20']]],
            'a second project' => ['zp_projects', [['name' => 'Work']]],
            'many to-dos' => ['zp_tickets', array_fill(0, 10, ['headline' => 'x', 'projectId' => 1])],
            'a comment' => ['zp_comment', [['module' => 'ticket', 'moduleId' => 1, 'text' => 'x']]],
            'a doc or goal' => ['zp_canvas_items', [['canvasId' => 1, 'box' => 'article']]],
            'a calendar event' => ['zp_calendar', [['userId' => 1, 'description' => 'x']]],
            'an access token' => ['zp_access_tokens', [['tokenable_type' => 'x', 'tokenable_id' => 1, 'name' => 'x', 'token' => 'x']]],
        ];
    }

    public function test_an_owner_without_a_password_finishes_the_setup_first(): void
    {
        $this->db->table('zp_user')->update(['password' => '']);

        $this->assertRefused('no_owner', $this->file());

        $this->db->getSchemaBuilder()->drop('zp_user');
        $this->assertRefused('no_owner', $this->file());
    }

    public function test_it_can_be_turned_off(): void
    {
        $this->assertTrue((new Environment)->get('fullImport'));
        $_ENV['LEAN_FULL_IMPORT'] = 'false';
        try {
            $this->assertFalse((new Environment)->get('fullImport'));
        } finally {
            unset($_ENV['LEAN_FULL_IMPORT']);
        }

        $this->turnedOn = false;
        $this->assertRefused('off', $this->file());
    }

    public function test_when_a_row_is_wrong_everything_stays_as_it_was(): void
    {
        $before = $this->everything();

        // The dates of a row are only looked at when it is written, after the files were copied.
        $this->assertRefused('damaged', $this->file(created: 'yesterday'));

        $this->assertSame($before, $this->everything());
        $this->assertSame([], glob($this->folder.'/stored/*'));
    }

    public function test_waiting_emails_and_jobs_dont_reach_someone_else(): void
    {
        $this->db->table('zp_queue')->insert(['msghash' => 'abc', 'channel' => 'email', 'userId' => 1, 'subject' => 'For Maya', 'message' => 'Hi', 'thedate' => '2027-01-04 09:00:00', 'projectId' => 1]);
        $this->db->table('zp_jobs')->insert(['queue' => 'default', 'payload' => '{"userId":1}', 'attempts' => 0, 'available_at' => 1, 'created_at' => 1]);

        $this->service()->run($this->file(), 'https://new.test');

        $this->assertSame([0, 0], [$this->db->table('zp_queue')->count(), $this->db->table('zp_jobs')->count()]);
    }

    public function test_history_from_before_the_import_isnt_shown_for_what_came_with_it(): void
    {
        $this->db->table('zp_audit')->insert(['userId' => 1, 'projectId' => 1, 'action' => 'article.create', 'entity' => 'article', 'entityId' => 5, 'values' => '{"title":"Secret"}', 'date' => '2027-01-04 09:00:00']);

        $this->service()->run($this->file(), 'https://new.test');

        $owner = $this->db->table('zp_user')->where('username', 'Maya@example.org')->value('id');
        $this->assertSame([['connector.fullImport', $owner]], $this->db->table('zp_audit')->get()->map(fn (object $row): array => [$row->action, $row->userId])->all());
    }

    public function test_work_added_during_the_import_stops_it(): void
    {
        // Someone saves a comment right after the last look, and before the old rows are deleted.
        $done = false;
        $this->db->listen(function (object $query) use (&$done): void {
            if (! $done && str_starts_with($query->sql, 'delete from "zp_user"')) {
                $done = true;
                $this->db->table('zp_comment')->insert(['id' => 1, 'text' => 'Just now', 'module' => 'ticket', 'moduleId' => 1, 'userId' => 1]);
            }
        });

        $this->assertRefused('not_new', $this->file());
        $this->assertSame('First project', $this->db->table('zp_projects')->value('name'));
    }

    public function test_a_failed_clean_up_doesnt_look_like_a_failed_import(): void
    {
        $settings = $this->createMock(SettingCache::class);
        $calls = 0;
        // The first round is inside the import itself.
        $settings->method('forget')->willReturnCallback(function () use (&$calls): void {
            if ($this->db->transactionLevel() === 0) {
                $calls++;
                throw new \RuntimeException('The cache is gone.');
            }
        });

        $this->assertArrayHasKey('imported', $this->service($settings)->run($this->file(), 'https://new.test'));
        $this->assertSame(1, $calls);
    }

    public function test_the_report_names_what_was_left_out(): void
    {
        $report = FullImportRun::report(['skipped' => ['budgets' => 12], 'uploadsLeftOut' => ['a.php'], 'missingRoles' => ['Guest' => [2, 3], 'Helper' => [3]], 'foundRoles' => ['Editor of grants']]);

        $this->assertStringContainsString('a.php', $report);
        $this->assertStringContainsString('budgets (12)', $report);
        $this->assertStringContainsString(sprintf(__('text.import_everything_missing_roles'), 'Guest, Helper', 2), $report);
        $this->assertStringContainsString(sprintf(__('text.import_everything_found_roles'), 'Editor of grants'), $report);
        $this->assertSame(__('notification.full_import_done'), FullImportRun::report(['skipped' => [], 'uploadsLeftOut' => [], 'missingRoles' => [], 'foundRoles' => []]));
    }

    public function test_the_owner_isnt_named_for_a_role_they_dont_need(): void
    {
        $this->assertSame(['Guest' => [1 => 1]], $this->service()->run($this->file(role: '107'), 'https://new.test')['missingRoles']);
        $this->assertSame([1 => '5', 4 => '50', 9 => '20'], $this->db->table('zp_user')->pluck('role', 'id')->all());
    }

    public function test_missing_roles_are_known_before_the_import(): void
    {
        $file = $this->file(role: '107');
        $before = $this->everything();

        $this->assertSame(['Guest' => [1 => 1]], $this->service()->check($file)['missingRoles'], 'not the owner, who has it in the file too');
        $this->assertSame($before, $this->everything(), 'looking changes nothing');

        $this->db->table('zp_roles')->insert(['name' => 'guest', 'displayName' => 'Guest', 'baseRole' => 'editor', 'roleKey' => 131, 'level' => 20]);
        $this->assertSame([], $this->service()->check($file)['missingRoles']);
        $this->assertSame([], $this->service()->run($file, 'https://new.test')['missingRoles']);
        $this->assertSame('131', $this->db->table('zp_user')->where('id', 1)->value('role'));
    }

    /** @dataProvider apiKeys */
    public function test_nobody_can_sign_in_with_an_account_the_list_of_people_doesnt_show(string $kind): void
    {
        $file = $this->file(morePeople: [['id' => 12, 'email' => 'eve@example.org', 'role' => '50', 'status' => 'a', 'accountType' => $kind]]);

        $this->assertSame([], $this->service()->check($file)['admins']);
        $this->service()->run($file, 'https://new.test');

        $account = $this->db->table('zp_user')->where('id', 12)->first();
        $this->assertSame(['api-key-12', '0', ''], [$account->username, $account->status, $account->password]);
    }

    /** @return array<string, array<int, string>> */
    public static function apiKeys(): array
    {
        return ['as stored' => ['api'], 'upper case' => ['API'], 'a space at the end' => ['api ']];
    }

    public function test_a_kind_of_account_that_only_looks_like_an_api_key_is_refused(): void
    {
        $this->assertRefused('damaged', $this->file(morePeople: [['id' => 12, 'email' => 'eve@example.org', 'role' => '50', 'status' => 'a', 'accountType' => 'ápi']]));
    }

    public function test_the_owner_sees_who_else_would_be_an_admin(): void
    {
        $file = $this->file(morePeople: [['id' => 12, 'email' => 'eve@example.org', 'firstName' => 'Eve', 'lastName' => 'Lund', 'role' => '50', 'status' => 'a'], ['id' => 13, 'email' => 'kim@example.org', 'role' => 40, 'status' => 'i']]);

        $this->assertSame(['Eve Lund (eve@example.org)', 'kim@example.org'], $this->service()->check($file)['admins'], 'not the owner');
    }

    public function test_an_admin_by_a_custom_role_is_named_too(): void
    {
        $this->db->table('zp_roles')->insert(['name' => 'guest', 'displayName' => 'Guest', 'baseRole' => 'editor', 'roleKey' => 131, 'level' => 20]);
        $this->assertSame([], $this->service()->check($this->file(role: '107'))['admins']);

        $import = new FullImport($repository = $this->createMock(FullImportRepository::class), new SettingCache);
        $repository->method('customRoles')->willReturn([['key' => 131, 'name' => 'Lead', 'baseRole' => 'admin', 'level' => 20], ['key' => 132, 'name' => 'Head', 'baseRole' => '', 'level' => 40]]);
        $before = $import->rolesBefore(function (\Closure $look): void {
            $look('roles', ['id' => 1, 'key' => 107, 'name' => 'Lead', 'baseRole' => 'admin']);
            $look('roles', ['id' => 2, 'key' => 108, 'name' => 'Head', 'baseRole' => '']);
            $look('people', ['id' => 5, 'email' => 'ann@example.org', 'role' => '107']);
            $look('people', ['id' => 6, 'firstName' => str_repeat('x', 400), 'email' => 'eve@example.org', 'role' => '108']);
        });
        $this->assertSame([5 => 'ann@example.org', 6 => str_repeat('x', 100).' (eve@example.org)'], $before['admins']);
    }

    public function test_nobody_becomes_an_owner_of_only_a_project(): void
    {
        $import = new FullImport($this->createMock(FullImportRepository::class), new SettingCache);
        $role = fn (mixed $stored): mixed => (new \ReflectionMethod(FullImport::class, 'withProjectRole'))->invoke($import, ['userId' => 5, 'projectRole' => $stored])['projectRole'];

        $this->assertSame(['', '', 'inherited', 'editor', '20', null], array_map($role, ['owner', ' Admin', 'inherited', 'editor', '20', null]));
    }

    public function test_uploads_stay_when_something_fails_after_the_import_is_saved(): void
    {
        $repository = $this->createPartialMock(FullImportRepository::class, ['allOrNothing']);
        $repository->method('allOrNothing')->willReturnCallback(function (\Closure $import, ?\Closure $saved = null): mixed {
            $result = $this->db->transaction($import);
            if ($saved === null) {
                return $result;
            }
            $saved();
            throw new \RuntimeException('The connection is gone.');
        });

        try {
            $this->service(repository: $repository)->run($this->file(), 'https://new.test');
            $this->fail('The connection was lost.');
        } catch (\RuntimeException $e) {
            $this->assertSame('The connection is gone.', $e->getMessage());
        }

        $this->assertFileExists($this->folder.'/stored/abc.png');
    }

    public function test_the_owners_access_never_goes_to_an_address_that_only_looks_the_same(): void
    {
        // MySQL finds this one for maya@example.org.
        $repository = $this->createPartialMock(FullImportRepository::class, ['peopleByEmail']);
        $repository->method('peopleByEmail')->willReturn([12 => 'maya@exämple.org']);
        $before = $this->everything();

        $this->assertRefused('same_email', $this->file(), $repository);
        $this->assertSame($before, $this->everything());
    }

    public function test_two_people_with_the_owners_address_are_refused(): void
    {
        $this->assertRefused('same_email', $this->file(morePeople: [['id' => 12, 'email' => 'MAYA@example.org', 'role' => '20', 'status' => 'a']]));
    }

    public function test_company_colors_cant_bring_css_along(): void
    {
        $result = $this->service()->run($this->file(settings: [
            ['key' => 'companysettings.primarycolor', 'value' => '#fff;} body{display:none'],
            ['key' => 'companysettings.secondarycolor', 'value' => '#12727d'],
        ]), 'https://new.test');

        $this->assertSame(['companysettings.secondarycolor' => '#12727d'], $this->db->table('zp_settings')->where('key', 'like', 'companysettings.%')->pluck('value', 'key')->all());
        $this->assertSame(['settings' => 1], $result['skipped']);
    }

    public function test_only_what_changed_is_forgotten(): void
    {
        foreach (['setting:usersettings.1.theme', 'projectsettings.1.ticketlabels', 'reportengine.progress.1', 'setting:companysettings.sitename', 'of something else'] as $key) {
            Cache::put($key, 'old');
        }

        $this->service()->run($this->file(), 'https://new.test');

        $this->assertNull(Cache::get('setting:usersettings.1.theme'));
        $this->assertNull(Cache::get('projectsettings.1.ticketlabels'));
        $this->assertNull(Cache::get('reportengine.progress.1'));
        $this->assertSame('old', Cache::get('of something else'), 'another Leantime can share the cache');
    }

    public function test_a_leantime_in_use_is_recognised_without_counting_its_large_tables(): void
    {
        $this->db->table('zp_projects')->insert(['id' => 2, 'name' => 'Second project']);
        $this->db->enableQueryLog();

        $this->assertSame('notification.full_import_not_new', $this->service()->whyNot());

        $queries = implode("\n", array_column($this->db->getQueryLog(), 'query'));
        $this->assertStringContainsString('zp_projects', $queries);
        foreach (['zp_tickets', 'zp_comment', 'zp_timesheets'] as $large) {
            $this->assertStringNotContainsString($large, $queries);
        }
    }

    public function test_a_board_that_someone_described_is_work(): void
    {
        $this->db->table('zp_canvas')->insert(['id' => 1, 'type' => 'wiki', 'title' => 'Default', 'projectId' => 1]);
        $this->assertNull($this->service()->whyNot(), 'the setup makes empty ones');

        $this->db->table('zp_canvas')->where('id', 1)->update(['description' => 'How we work']);
        $this->assertRefused('not_new', $this->file());
    }

    public function test_links_stay_when_the_old_address_is_too_long_to_know(): void
    {
        $address = 'https://old.example.org/'.str_repeat('a/', 150);
        $this->service()->run($this->file(source: $address, details: $address.'page'), 'https://new.example.org');

        $this->assertSame($address.'page', $this->db->table('zp_projects')->where('id', 7)->value('details'));
    }

    public function test_two_imports_dont_run_at_once(): void
    {
        $lock = Cache::store('installation')->lock('full-import.'.md5('//:memory:'), 60);
        $lock->get();

        $this->assertRefused('running', $this->file());

        $lock->release();
        $this->service()->run($this->file(), 'https://new.test');
        $this->assertSame(1, $this->db->table('zp_projects')->count());
    }

    private function assertRefused(string $why, string $path, ?FullImportRepository $repository = null): void
    {
        try {
            $this->service(repository: $repository)->run($path, 'https://new.test');
            $this->fail('It was imported.');
        } catch (ValidationException $e) {
            $this->assertSame(['file' => ['notification.full_import_'.$why]], $e->getErrorData());
        }
    }

    private function service(?SettingCache $settings = null, ?FullImportRepository $repository = null): FullImportRun
    {
        config(['filesystems.default' => 'here', 'filesystems.disks.here' => ['driver' => 'local', 'root' => $this->folder.'/stored']]);
        $repository ??= (new \ReflectionClass(FullImportRepository::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(FullImportRepository::class, 'connection'))->setValue($repository, $this->db);
        $config = new Environment;
        $config->set('fullImport', $this->turnedOn);

        $audit = (new \ReflectionClass(AuditRepository::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(AuditRepository::class, 'db'))->setValue($audit, $this->db);

        return new FullImportRun($repository, new FullImport($repository, $settings ?? new SettingCache), new FullImportUploads(new FilesystemManager(app())), new AppSettings, $config, $audit);
    }

    private function file(string $created = '2027-01-04T09:00:00Z', string $source = 'https://old.example.org', string $details = '', string $upload = 'abc.png', ?string $role = null, array $morePeople = [], array $settings = []): string
    {
        $data = [
            'clients' => [['id' => 3, 'name' => 'Riverside']],
            ...($role === null ? [] : ['roles' => [['id' => 7, 'key' => 107, 'name' => 'Guest', 'internalName' => 'guest', 'baseRole' => 'editor']]]),
            'people' => [
                ['id' => 1, 'email' => 'ben@example.org', 'firstName' => 'Ben', 'role' => $role ?? '20', 'status' => 'a'],
                ['id' => 4, 'email' => 'maya@example.org', 'firstName' => 'Maya Old', 'role' => $role ?? '40', 'status' => 'a'],
                ['id' => 9, 'email' => 'invited@example.org', 'firstName' => 'Ada', 'role' => '20', 'status' => 'i'],
                ...$morePeople,
            ],
            ...($settings === [] ? [] : ['settings' => $settings]),
            'projects' => [['id' => 7, 'name' => 'Garden', 'description' => $details, 'ownStatuses' => false, 'statuses' => []]],
            'files' => [['id' => 2, 'name' => 'picture.png', 'storedName' => 'abc', 'extension' => pathinfo($upload, PATHINFO_EXTENSION), 'date' => $created, 'file' => 'files/'.$upload]],
        ];
        $json = '{"format":"leantime-export","formatVersion":1,"leantimeVersion":"3.19.0","databaseVersion":'.json_encode((new AppSettings)->dbVersion).',"source":"'.$source.'","created":"2027-01-11T09:00:00Z",'."\n".'"data":{'."\n";
        foreach ($data as $section => $rows) {
            $json .= '"'.$section.'":['."\n".implode(",\n", array_map(json_encode(...), $rows)).']'.($section === 'files' ? '' : ',')."\n";
        }
        $json .= "},\n".'"counts":'.json_encode(array_map('count', $data)).',"notIncluded":{}}'."\n";

        $path = $this->folder.'/export.zip';
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('leantime.json', $json);
        $zip->addFromString('files/'.$upload, 'picture');
        $zip->close();

        return $path;
    }

    /** @return array<string, string> */
    private function everything(): array
    {
        $tables = array_filter($this->db->getSchemaBuilder()->getTableListing(schemaQualified: false), fn (string $table): bool => str_starts_with($table, 'zp_'));

        return array_combine($tables, array_map(fn (string $table): string => $this->db->table($table)->get()->toJson(), $tables));
    }
}
