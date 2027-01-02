<?php

declare(strict_types=1);

namespace Unit\app\Domain\Connector\Services;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Audit\Repositories\Audit;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Repositories\FullExport as FullExportRepository;
use Leantime\Domain\Connector\Services\FullExport;
use Leantime\Domain\Connector\Support\FullExportTables;
use Leantime\Domain\Install\Services\SchemaBuilder;
use Leantime\Domain\Tickets\Repositories\Tickets;
use Leantime\Domain\Users\Permissions\UsersPermissions;
use Leantime\Domain\Users\Repositories\Users;
use Unit\TestCase;

/**
 * The full export against the real tables: what is in the file, what must never be, and that nothing
 * is left out without being named.
 */
final class FullExportTest extends TestCase
{
    private const SECRET = 'must-never-be-exported';

    private Connection $db;

    private string $uploads;

    private string $password = 'right';

    private string $disk = 'local';

    /** @var array<int, string> */
    private array $refused = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'export', 'database.connections.export' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $manager = new DatabaseManager(app(), new ConnectionFactory(app()));
        $this->db = $manager->connection();
        DB::swap($manager);
        Schema::swap($this->db->getSchemaBuilder());
        (new \ReflectionClass(SchemaBuilder::class))->newInstanceWithoutConstructor()->createAllTables();

        $this->uploads = sys_get_temp_dir().'/lt-uploads-'.bin2hex(random_bytes(4));
        mkdir($this->uploads);
        session(['userdata.id' => 1, 'userdata.role' => 'owner', 'userdata.isExternalAuth' => false]);
        $this->fill();
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->uploads.'/*') ?: []);
        rmdir($this->uploads);
        parent::tearDown();
    }

    public function test_every_column_of_every_exported_table_is_either_exported_or_left_out_on_purpose(): void
    {
        foreach (FullExportTables::TABLES as $section) {
            $listed = [...array_map(fn (string $field): string => (string) preg_replace('/^[a-z]+:/', '', $field), array_values($section['fields'])), ...$section['leftOut'] ?? []];
            $this->assertEqualsCanonicalizing(
                $this->db->getSchemaBuilder()->getColumnListing($section['table']),
                $listed,
                $section['table'].': add a new column to `fields`, or to `leftOut` when it must not be exported',
            );
        }
    }

    public function test_the_file_has_the_data_with_clear_names(): void
    {
        [$data] = $this->export();

        $this->assertSame(['leantime-export', 1], [$data['format'], $data['formatVersion']]);
        $todo = $data['data']['todos'][0];
        $this->assertSame('R&D "plan" 🎉', $todo['title']);
        $this->assertSame([2, 'Ben Ortiz'], [$todo['assignedToId'], $todo['assignedTo']]);
        $this->assertSame([5, 'Reading program'], [$todo['projectId'], $todo['project']]);
        $this->assertSame('2027-01-08T22:00:00Z', $todo['dueDate']);
        $this->assertNull($todo['plannedStart'], '0000-00-00 is no date');
        $this->assertSame(['id' => 3, 'name' => 'New'], $data['data']['projects'][0]['statuses'][0]);
        $this->assertFalse($data['data']['projects'][0]['ownStatuses']);
        $this->assertSame(['modules' => ['wiki' => false]], $data['data']['projects'][0]['options']);
        $this->assertSame(1, $data['counts']['todos']);
        $this->assertSame([107, 'Reviewer', 'helper', 'commenter'], array_map(fn (string $field): mixed => $data['data']['roles'][0][$field], ['key', 'name', 'internalName', 'baseRole']));
        $this->assertSame('roles', array_key_first(array_intersect_key($data['data'], ['roles' => 1, 'people' => 1, 'projectMembers' => 1])), 'the import knows the roles before who has them');
    }

    public function test_private_notes_and_drafts_are_in_the_file(): void
    {
        [$data] = $this->export();

        $this->assertSame(['Goals', 'Notebook'], array_column($data['data']['boards'], 'title'));
        $this->assertSame(['A goal', 'A private note', 'A draft'], array_column($data['data']['boardItems'], 'title'));
        $this->assertSame('draft', $data['data']['boardItems'][2]['status'], 'so only its author sees it after a move');
        $this->assertSame(['On the to-do', 'On the goal', 'On the draft'], array_column($data['data']['comments'], 'text'));
    }

    public function test_secrets_are_nowhere_in_the_file(): void
    {
        [$data, $json] = $this->export();

        $this->assertStringNotContainsString(self::SECRET, $json);
        $this->assertSame([['key' => 'companysettings.sitename', 'value' => 'Riverside']], $data['data']['settings']);
        $this->assertNull($data['data']['people'][2]['email'], 'the login of an API key is part of the key');
        $this->assertSame('maya@example.org', $data['data']['people'][0]['email']);
    }

    public function test_what_is_left_out_is_named(): void
    {
        $this->db->statement('CREATE TABLE zp_some_plugin (id INTEGER PRIMARY KEY, token TEXT)');
        $this->db->table('zp_some_plugin')->insert(['token' => self::SECRET]);
        $this->db->statement('ALTER TABLE zp_tickets ADD COLUMN pluginToken TEXT');

        [$data, $json] = $this->export();

        $this->assertStringNotContainsString(self::SECRET, $json);
        $left = $data['notIncluded'];
        $this->assertSame(1, $left['rowsByTable']['zp_some_plugin']);
        $this->assertSame(1, $left['rowsByTable']['zp_comment'], 'of an unknown kind');
        $this->assertSame(1, $left['rowsByTable']['zp_canvas'], 'of a deleted project');
        $this->assertSame(['zp_tickets' => ['pluginToken']], $left['unknownFieldsByTable']);
        $this->assertSame(['gone.pdf'], $left['missingFiles']);
        $this->assertSame(2, $left['settings']);
        $this->assertNotEmpty($left['always']);
    }

    public function test_uploaded_files_are_in_the_zip_and_nothing_stays_on_the_server(): void
    {
        $before = glob(sys_get_temp_dir().'/lt-full-export-*');
        [$data, , $zip] = $this->export();

        $files = $data['data']['files'];
        $this->assertSame(['files/abc.txt', null], array_column($files, 'file'), 'the third file belongs to one person');
        $this->assertSame("Budget ✓\n", $zip->getFromName('files/abc.txt'));
        $this->assertSame(2, $zip->numFiles);
        $this->assertSame(\ZipArchive::CM_STORE, $zip->statName('files/abc.txt')['comp_method'], 'the import refuses a ZIP that unpacks to far more than its size');
        $this->assertSame($before, glob(sys_get_temp_dir().'/lt-full-export-*'));
        $this->assertSame('connector.fullExport', $this->db->table('zp_audit')->value('action'));
    }

    public function test_what_a_stopped_server_left_behind_is_removed(): void
    {
        $old = sys_get_temp_dir().'/lt-full-export-old'.bin2hex(random_bytes(4));
        $running = sys_get_temp_dir().'/lt-full-export-running'.bin2hex(random_bytes(4));
        foreach ([$old, $running] as $folder) {
            mkdir($folder);
            file_put_contents($folder.'/leantime.json', '{}');
        }
        touch($old, time() - 7200);

        $this->export();

        $this->assertDirectoryDoesNotExist($old);
        $this->assertFileExists($running.'/leantime.json');
        unlink($running.'/leantime.json');
        rmdir($running);
    }

    public function test_more_rows_than_one_batch_all_arrive_once(): void
    {
        foreach (array_chunk(range(100, 1300), 100) as $ids) {
            $this->db->table('zp_tickets')->insert(array_map(fn (int $id): array => ['id' => $id, 'projectId' => 5, 'headline' => 'To-do '.$id], $ids));
        }

        [$data] = $this->export();

        $this->assertSame([11, ...range(100, 1300)], array_column($data['data']['todos'], 'id'));
    }

    public function test_a_wrong_password_gives_no_file_and_five_of_them_a_pause(): void
    {
        $service = $this->service();
        foreach ([...array_fill(0, 5, 'notification.export_wrong_password'), 'notification.export_too_many_tries'] as $message) {
            try {
                $service->create('wrong');
                $this->fail('Exported with a wrong password.');
            } catch (ValidationException $e) {
                $this->assertSame([$message], $e->getErrorData()['password']);
            }
        }
        $this->assertSame(0, $this->db->table('zp_audit')->count());
    }

    public function test_people_who_sign_in_with_another_service_have_no_password_to_give(): void
    {
        $this->password = '';
        $this->assertFalse($this->service()->asksForPassword());
        $this->assertIsResource($this->service()->create('')['file']);

        // Someone with a password is asked for it, also when they signed in with LDAP this time.
        session(['userdata.isExternalAuth' => true]);
        $this->password = 'right';
        $this->assertTrue($this->service()->asksForPassword());
        $this->expectException(ValidationException::class);
        $this->service()->create('');
    }

    /** @dataProvider settings */
    public function test_a_setting_is_only_unpacked_when_it_is_a_list(string $stored, mixed $inFile): void
    {
        $this->db->table('zp_settings')->where('key', 'companysettings.sitename')->update(['value' => $stored]);

        $this->assertSame($inFile, $this->export()[0]['data']['settings'][0]['value']);
    }

    /** @return array<string, array{string, mixed}> */
    public static function settings(): array
    {
        return [
            'a number' => ['1.50', '1.50'],
            'a number no file can hold' => ['1e999', '1e999'],
            'a list no file can hold' => ['[1e999]', '[1e999]'],
            'a word with a meaning' => ['null', 'null'],
            'quotes' => ['"Riverside"', '"Riverside"'],
            'something packed' => ['i:5;', 'i:5;'],
            'a packed list' => [serialize(['workStart' => '9']), ['workStart' => '9']],
            'a list' => ['["todo","goal"]', ['todo', 'goal']],
        ];
    }

    public function test_many_projects_dont_mean_many_queries(): void
    {
        $queries = function (): int {
            $this->db->flushQueryLog();
            $this->export();

            return count($this->db->getQueryLog());
        };
        $this->db->enableQueryLog();
        $before = $queries();

        $this->db->table('zp_projects')->insert(array_map(fn (int $id): array => ['id' => $id, 'name' => 'Project '.$id], range(100, 299)));

        $this->assertSame($before, $queries());
    }

    public function test_images_in_docs_come_along_however_they_were_stored(): void
    {
        $image = fn (int $id, ?string $module, int $on = 0): array => ['id' => $id, 'module' => $module, 'moduleId' => $on, 'encName' => 'image'.$id, 'realName' => 'image', 'extension' => 'png'];
        $this->db->table('zp_file')->insert([$image(10, 'project', 5), $image(11, 'wiki', 3), $image(12, ''), $image(13, null)]);

        [$data] = $this->export();

        $this->assertSame([1, 2, 10, 11, 12, 13], array_column($data['data']['files'], 'id'));
    }

    public function test_a_project_with_its_own_statuses_says_so(): void
    {
        $this->db->table('zp_settings')->insert(['key' => 'projectsettings.5.ticketlabels', 'value' => 'Ideas']);

        [$data] = $this->export();

        $this->assertTrue($data['data']['projects'][0]['ownStatuses']);
        $this->assertSame([['id' => 3, 'name' => 'Ideas']], $data['data']['projects'][0]['statuses']);
    }

    public function test_files_without_an_extension_come_along_with_a_new_name_and_with_their_own(): void
    {
        $file = ['module' => 'ticket', 'moduleId' => 11, 'extension' => ''];
        $this->db->table('zp_file')->insert([
            ['id' => 10, 'encName' => 'README', 'realName' => 'README'] + $file,
            ['id' => 11, 'encName' => 'f00d', 'realName' => 'LICENSE'] + $file,
        ]);
        file_put_contents($this->uploads.'/README', 'own name');
        file_put_contents($this->uploads.'/f00d.', 'new name');

        [$data, , $zip] = $this->export();

        $this->assertSame([10 => 'files/README.', 11 => 'files/f00d.'], array_slice(array_column($data['data']['files'], 'file', 'id'), -2, null, true));
        $this->assertSame('own name', $zip->getFromName('files/README.'));
        $this->assertSame('new name', $zip->getFromName('files/f00d.'));
        $this->assertSame(['gone.pdf'], $data['notIncluded']['missingFiles']);
    }

    public function test_files_from_another_storage_keep_their_own_content(): void
    {
        $file = ['module' => 'ticket', 'moduleId' => 11, 'extension' => 'txt'];
        $this->db->table('zp_file')->insert([
            ['id' => 20, 'encName' => 'abc', 'realName' => 'again.txt'] + $file,
            ['id' => 21, 'encName' => 'def', 'realName' => 'other.txt'] + $file,
        ]);
        file_put_contents($this->uploads.'/def.txt', 'def');
        $this->disk = 'elsewhere';

        [, , $zip] = $this->export();

        $this->assertSame("Budget ✓\n", $zip->getFromName('files/abc.txt'));
        $this->assertSame('def', $zip->getFromName('files/def.txt'));
        $this->assertSame(3, $zip->numFiles);
    }

    /** @dataProvider databases */
    public function test_the_whole_export_reads_one_state_of_the_database(string $driver, array $expected): void
    {
        $steps = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriverName')->willReturn($driver);
        $connection->method('statement')->willReturnCallback(function (string $sql) use (&$steps): bool {
            $steps[] = $sql;

            return true;
        });
        $connection->method('transaction')->willReturnCallback(function (\Closure $work) use (&$steps): mixed {
            $steps[] = 'begin';

            return $work();
        });
        $repository = (new \ReflectionClass(FullExportRepository::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(FullExportRepository::class, 'connection'))->setValue($repository, $connection);

        $repository->atOneMoment(function () use (&$steps): void {
            $steps[] = 'export';
        });

        $this->assertSame($expected, $steps);
    }

    /** @return array<string, array{string, array<int, string>}> */
    public static function databases(): array
    {
        $isolation = 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ';

        return ['MySQL' => ['mysql', [$isolation, 'begin', 'export']], 'PostgreSQL' => ['pgsql', ['begin', $isolation, 'export']]];
    }

    /** @dataProvider permissions */
    public function test_both_permissions_are_needed(string $refused): void
    {
        $this->refused = [$refused];

        $this->expectException(AuthorizationException::class);
        $this->service()->create('right');
    }

    /** @return array<string, array{string}> */
    public static function permissions(): array
    {
        return ['integrations' => [ConnectorPermissions::MANAGE], 'people' => [UsersPermissions::VIEW]];
    }

    public function test_the_permissions_alone_arent_enough(): void
    {
        session(['userdata.role' => 'manager']);

        $this->expectException(AuthorizationException::class);
        $this->service()->create('right');
    }

    public function test_what_hung_on_something_deleted_stays_out(): void
    {
        $this->db->table('zp_comment')->insert([['id' => 21, 'module' => 'ticket', 'moduleId' => 98, 'text' => self::SECRET], ['id' => 22, 'module' => 'project', 'moduleId' => 98, 'text' => self::SECRET], ['id' => 23, 'module' => 'client', 'moduleId' => 98, 'text' => self::SECRET]]);
        $this->db->table('zp_tickethistory')->insert([['ticketId' => 98, 'userId' => 1, 'changeType' => 'headline', 'changeValue' => self::SECRET], ['ticketId' => 11, 'userId' => 1, 'changeType' => 'status', 'changeValue' => '3']]);
        file_put_contents($this->uploads.'/old.txt', self::SECRET);
        $this->db->table('zp_file')->insert(['id' => 21, 'module' => 'ticket', 'moduleId' => 98, 'realName' => self::SECRET, 'encName' => 'old', 'extension' => 'txt']);
        $this->db->table('zp_canvas')->insert([['id' => 21, 'title' => self::SECRET, 'type' => 'notes', 'projectId' => -1, 'author' => 98], ['id' => 22, 'title' => 'Mine', 'type' => 'notes', 'projectId' => -1, 'author' => 1]]);
        $this->db->table('zp_canvas_items')->insert(['id' => 21, 'canvasId' => 21, 'box' => 'notes', 'title' => self::SECRET]);
        $this->db->table('zp_note')->insert([['userId' => 98, 'title' => self::SECRET, 'description' => self::SECRET], ['userId' => 1, 'title' => 'Own note', 'description' => '']]);
        $this->db->table('zp_sprints')->insert([['name' => self::SECRET, 'projectId' => 98], ['name' => 'Spring', 'projectId' => 5]]);
        $this->db->table('zp_timesheets')->insert(['userId' => 1, 'ticketId' => 98, 'hours' => 2]);

        [$data, $json, $zip] = $this->export();

        $this->assertStringNotContainsString(self::SECRET, $json);
        $this->assertFalse($zip->locateName('files/old.txt'));
        $this->assertSame([1, 1], [$data['counts']['todoHistory'], $data['counts']['timeEntries']], 'Timesheets still shows the hours');
        $this->assertContains('Mine', array_column($data['data']['boards'], 'title'));
        $this->assertStringContainsString('Own note', $json);
        $this->assertSame(['Spring'], array_column($data['data']['sprints'], 'name'));
        $this->assertSame([4, 1], [$data['notIncluded']['rowsByTable']['zp_comment'], $data['notIncluded']['rowsByTable']['zp_tickethistory']], 'and the file says so');
    }

    public function test_a_file_without_a_stored_name_doesnt_stop_the_export(): void
    {
        $this->db->table('zp_file')->insert(['id' => 21, 'module' => 'ticket', 'moduleId' => 11, 'realName' => 'broken.pdf', 'encName' => '', 'extension' => '']);

        $this->assertContains('broken.pdf', $this->export()[0]['notIncluded']['missingFiles']);
    }

    public function test_cleaning_up_doesnt_follow_a_link(): void
    {
        $other = $this->uploads.'-other';
        mkdir($other);
        file_put_contents($other.'/keep.txt', 'keep');
        touch($other, time() - 7200);
        $link = sys_get_temp_dir().'/lt-full-export-link'.bin2hex(random_bytes(4));
        symlink($other, $link);

        $this->export();
        $kept = is_file($other.'/keep.txt');
        unlink($link);
        @unlink($other.'/keep.txt');
        rmdir($other);

        $this->assertTrue($kept);
    }

    /** @return array{array<string, mixed>, string, \ZipArchive} The content of leantime.json, its text, and the ZIP. */
    private function export(): array
    {
        $export = $this->service()->create('right');
        $this->assertMatchesRegularExpression('/^leantime-everything-\d{4}-\d\d-\d\d\.zip$/', $export['name']);

        $path = $this->uploads.'/copy.zip';
        file_put_contents($path, $export['file']);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path, \ZipArchive::CHECKCONS));
        $json = (string) $zip->getFromName('leantime.json');

        return [json_decode($json, true, flags: JSON_THROW_ON_ERROR), $json, $zip];
    }

    private function service(): FullExport
    {
        $repository = (new \ReflectionClass(FullExportRepository::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(FullExportRepository::class, 'connection'))->setValue($repository, $this->db);
        $audit = (new \ReflectionClass(Audit::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Audit::class, 'db'))->setValue($audit, $this->db);

        $tickets = $this->createMock(Tickets::class);
        $tickets->method('readStateLabels')->willReturnCallback(fn (?string $stored): array => [3 => ['name' => $stored ?? 'New']]);
        $users = $this->createMock(Users::class);
        $users->method('getUser')->willReturn(['id' => 1, 'password' => password_hash($this->password, PASSWORD_BCRYPT, ['cost' => 4])]);

        config(['filesystems.default' => $this->disk, 'filesystems.disks.'.$this->disk => ['driver' => 'local', 'root' => $this->uploads]]);

        $service = new FullExport($repository, $tickets, $users, new RateLimiter(new CacheRepository(new ArrayStore)), new FilesystemManager(app()), $audit, new AppSettings);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('authorize')->willReturnCallback(fn (string $permission) => in_array($permission, $this->refused, true) ? throw new AuthorizationException : null);
        $service->setPermissionService($permissions);

        return $service;
    }

    /** A small workspace with something of every kind that needs a decision. */
    private function fill(): void
    {
        $insert = fn (string $table, array ...$rows) => array_map(fn (array $row) => $this->db->table($table)->insert($row), $rows);

        $insert('zp_user',
            ['id' => 1, 'username' => 'maya@example.org', 'firstname' => 'Maya', 'lastname' => 'Chen', 'role' => '50', 'password' => self::SECRET, 'twoFASecret' => self::SECRET, 'session' => self::SECRET, 'pwReset' => self::SECRET, 'settings' => self::SECRET],
            ['id' => 2, 'username' => 'ben@example.org', 'firstname' => 'Ben', 'lastname' => 'Ortiz', 'role' => '20'],
            ['id' => 3, 'username' => self::SECRET, 'firstname' => 'Sync', 'role' => '20', 'source' => 'api'],
        );
        $insert('zp_roles', ['id' => 7, 'roleKey' => 107, 'name' => 'helper', 'displayName' => 'Reviewer', 'baseRole' => 'commenter', 'level' => 10]);
        $insert('zp_projects', ['id' => 5, 'name' => 'Reading program', 'type' => 'project', 'metadata' => '{"modules":{"wiki":false}}']);
        $insert('zp_tickets', ['id' => 11, 'projectId' => 5, 'headline' => 'R&D "plan" 🎉', 'editorId' => '2', 'dateToFinish' => '2027-01-08 22:00:00', 'editFrom' => '0000-00-00 00:00:00']);
        $insert('zp_canvas',
            ['id' => 1, 'title' => 'Goals', 'type' => 'goalcanvas', 'projectId' => 5],
            ['id' => 2, 'title' => 'Notebook', 'type' => 'notes', 'projectId' => -1],
            ['id' => 3, 'title' => 'Of a deleted project', 'type' => 'wiki', 'projectId' => 99],
        );
        $insert('zp_canvas_items',
            ['id' => 1, 'canvasId' => 1, 'box' => 'goal', 'title' => 'A goal', 'status' => 'draft'],
            ['id' => 2, 'canvasId' => 2, 'box' => 'notes', 'title' => 'A private note'],
            ['id' => 3, 'canvasId' => 1, 'box' => 'article', 'title' => 'A draft', 'status' => 'draft'],
        );
        $insert('zp_comment',
            ['id' => 1, 'module' => 'ticket', 'moduleId' => 11, 'text' => 'On the to-do'],
            ['id' => 2, 'module' => 'goalcanvasitem', 'moduleId' => 1, 'text' => 'On the goal'],
            ['id' => 3, 'module' => 'article', 'moduleId' => 3, 'text' => 'On the draft'],
            ['id' => 4, 'module' => 'someplugin', 'moduleId' => 1, 'text' => self::SECRET],
        );
        file_put_contents($this->uploads.'/abc.txt', "Budget ✓\n");
        $insert('zp_file',
            ['id' => 1, 'module' => 'ticket', 'moduleId' => 11, 'realName' => 'budget.txt', 'encName' => 'abc', 'extension' => 'txt'],
            ['id' => 2, 'module' => 'project', 'moduleId' => 5, 'realName' => 'gone.pdf', 'encName' => 'gone', 'extension' => 'pdf'],
            ['id' => 3, 'module' => 'private', 'moduleId' => 1, 'realName' => self::SECRET, 'encName' => 'own', 'extension' => 'txt'],
        );
        $insert('zp_settings',
            ['key' => 'companysettings.sitename', 'value' => 'Riverside'],
            ['key' => 'projectsettings.5.slackWebhookURL', 'value' => self::SECRET],
            ['key' => 'usersettings.1.icalSecret', 'value' => self::SECRET],
        );
        $insert('zp_calendar', ['userId' => 1, 'description' => self::SECRET]);
    }
}
