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
        session(['userdata.id' => 1, 'userdata.isExternalAuth' => false]);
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
    }

    public function test_private_notes_are_in_the_file_and_drafts_are_not(): void
    {
        [$data] = $this->export();

        $this->assertSame(['Goals', 'Notebook'], array_column($data['data']['boards'], 'title'));
        $this->assertSame(['A goal', 'A private note'], array_column($data['data']['boardItems'], 'title'));
        $this->assertSame(['On the to-do', 'On the goal'], array_column($data['data']['comments'], 'text'), 'not the one on the draft');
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
        $this->assertSame(1, $left['rowsByTable']['zp_canvas_items'], 'the draft');
        $this->assertSame(2, $left['rowsByTable']['zp_comment'], 'on the draft, and of an unknown kind');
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
        $this->assertSame($before, glob(sys_get_temp_dir().'/lt-full-export-*'));
        $this->assertSame('connector.fullExport', $this->db->table('zp_audit')->value('action'));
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

    public function test_images_in_docs_come_with_the_text_that_shows_them_and_not_from_drafts(): void
    {
        $image = fn (int $id, string $module, string $name, int $on = 0): array => ['id' => $id, 'module' => $module, 'moduleId' => $on, 'encName' => $name, 'realName' => $name, 'extension' => 'png'];
        $this->db->table('zp_file')->insert([
            $image(10, '', 'old-shown'), $image(11, '', 'old-draft'), $image(12, '', 'old-nowhere'),
            $image(13, 'project', 'new-shown', 5), $image(14, 'project', 'new-draft', 5), $image(15, 'project', 'in-both', 5),
            $image(16, 'wiki', 'wiki-shown', 4), $image(17, 'wiki', 'wiki-draft', 3),
            $image(18, 'project', 'draft-comment', 5), $image(19, 'project', 'goal-comment', 5),
        ]);
        $show = fn (string ...$names): string => implode('', array_map(fn (string $name): string => '<img src="/files/get?module=project&amp;encName='.$name.'&amp;ext=png">', $names));
        $this->db->table('zp_canvas_items')->insert(['id' => 4, 'canvasId' => 1, 'box' => 'article', 'title' => 'Doc', 'status' => 'published', 'description' => $show('old-shown', 'new-shown', 'in-both')]);
        $this->db->table('zp_canvas_items')->where('id', 3)->update(['description' => $show('old-draft', 'new-draft', 'in-both')]);
        $this->db->table('zp_comment')->where('id', 3)->update(['text' => $show('draft-comment', 'goal-comment')]);
        $this->db->table('zp_comment')->where('id', 2)->update(['text' => $show('goal-comment')]);

        [$data] = $this->export();

        $this->assertSame([1, 2, 10, 13, 15, 16, 19], array_column($data['data']['files'], 'id'));
    }

    public function test_a_project_with_its_own_statuses_says_so(): void
    {
        $this->db->table('zp_settings')->insert(['key' => 'projectsettings.5.ticketlabels', 'value' => 'Ideas']);

        [$data] = $this->export();

        $this->assertTrue($data['data']['projects'][0]['ownStatuses']);
        $this->assertSame([['id' => 3, 'name' => 'Ideas']], $data['data']['projects'][0]['statuses']);
    }

    public function test_images_of_a_draft_stay_out_without_an_extension_and_with_an_old_module_name(): void
    {
        $file = ['moduleId' => 5, 'realName' => self::SECRET];
        $this->db->table('zp_file')->insert([
            ['id' => 10, 'module' => 'project', 'encName' => 'plain', 'extension' => ''] + $file,
            ['id' => 11, 'module' => 'projects', 'encName' => 'old', 'extension' => 'png'] + $file,
            ['id' => 12, 'module' => 'project', 'encName' => 'nameonly', 'extension' => 'png'] + $file,
            ['id' => 13, 'module' => 'project', 'encName' => 'both', 'extension' => 'png', 'realName' => 'both.png'] + $file,
        ]);
        $this->db->table('zp_canvas_items')->where('id', 3)->update(['description' => '<img src="/files/get?encName=plain&ext="><img src="/files/get?encName=old&ext=png"><img src="/files/get?encName=nameonly"><img src="/files/get?encName=both&ext=png">']);
        $this->db->table('zp_tickets')->where('id', 11)->update(['description' => 'See /files/get?encName=both']);

        [$data, $json] = $this->export();

        $this->assertSame([1, 2, 13], array_column($data['data']['files'], 'id'));
        $this->assertStringNotContainsString(self::SECRET, $json);
    }

    /** @dataProvider addresses */
    public function test_an_image_of_a_draft_is_recognized_however_its_address_is_written(string $address): void
    {
        $this->db->table('zp_file')->insert(['id' => 10, 'module' => 'project', 'moduleId' => 5, 'encName' => 'my report', 'realName' => self::SECRET, 'extension' => 'png']);
        $this->db->table('zp_canvas_items')->where('id', 3)->update(['description' => 'Look: '.$address.' and more']);

        [$data, $json] = $this->export();

        $this->assertSame([1, 2], array_column($data['data']['files'], 'id'));
        $this->assertStringNotContainsString(self::SECRET, $json);
    }

    public function test_a_name_with_spaces_does_not_stand_for_a_shorter_one(): void
    {
        $file = ['module' => 'project', 'moduleId' => 5, 'realName' => 'x', 'extension' => 'png'];
        $this->db->table('zp_file')->insert([['id' => 10, 'encName' => 'my report'] + $file, ['id' => 11, 'encName' => 'my'] + $file, ['id' => 12, 'encName' => "it's"] + $file]);
        $this->db->table('zp_tickets')->where('id', 11)->update(['description' => '<img src="/files/get?encName=my report&ext=png">']);
        $this->db->table('zp_canvas_items')->where('id', 3)->update(['description' => '<img src="/files/get?encName=my&ext=png"><img src="/files/get?ext=png&encName=it\'s">']);

        [$data] = $this->export();

        $this->assertSame([1, 2, 10], array_column($data['data']['files'], 'id'));
    }

    /** @return array<string, array{string}> */
    public static function addresses(): array
    {
        return [
            'as the editor writes it' => ['<img src="https://a.test/files/get?module=project&amp;encName=my%20report&amp;ext=png&amp;realName=x">'],
            'extension first' => ['<img src="/files/get?ext=png&module=project&encName=my%20report">'],
            'something in between' => ["<img src='/files/get?encName=my report&amp;realName=x&amp;ext=png'>"],
            'numeric entities' => ['<img src="/files/get?encName=my%20report&#38;ext=png">'],
            'an address without a tag' => ['/files/get?encName=my%20report&ext=png'],
            'the name last, with text after it' => ['/files/get?ext=png&encName=my%20report'],
            'two addresses in a row' => ['/files/get?ext=png&encName=my%20report /files/get?ext=png&encName=other'],
        ];
    }

    public function test_images_are_found_in_every_long_text(): void
    {
        $places = ['zp_note' => 'description', 'zp_tickets' => 'acceptanceCriteria', 'zp_canvas_items' => 'conclusion', 'zp_projects' => 'details', 'zp_timesheets' => 'description', 'zp_comment' => 'text'];
        $draft = '';
        foreach (array_keys($places) as $index => $table) {
            $link = '<img src="/files/get?module=project&encName=in-'.$table.'&ext=png">';
            $draft .= $link;
            $this->db->table('zp_file')->insert([
                ['id' => 100 + $index, 'module' => 'project', 'moduleId' => 5, 'encName' => 'in-'.$table, 'realName' => 'new', 'extension' => 'png'],
                ['id' => 200 + $index, 'module' => '', 'moduleId' => 0, 'encName' => 'in-'.$table, 'realName' => 'old', 'extension' => 'png'],
            ]);
            $this->db->table($table)->insert([
                'zp_note' => ['userId' => 1, 'title' => 'Note'],
                'zp_tickets' => ['headline' => 'To-do', 'projectId' => 5, 'type' => 'task'],
                'zp_canvas_items' => ['canvasId' => 1, 'box' => 'goal', 'title' => 'Goal'],
                'zp_projects' => ['name' => 'Project', 'clientId' => 1],
                'zp_timesheets' => ['userId' => 1, 'ticketId' => 11, 'workDate' => '2027-01-04 09:00:00', 'hours' => 1, 'kind' => 'GENERAL_BILLABLE'],
                'zp_comment' => ['module' => 'ticket', 'moduleId' => 11, 'userId' => 1],
            ][$table] + [$places[$table] => $link]);
        }
        $this->db->table('zp_canvas_items')->where('id', 3)->update(['description' => $draft]);

        [$data] = $this->export();

        $this->assertSame([1, 2, ...range(100, 105), ...range(200, 205)], array_column($data['data']['files'], 'id'));
    }

    public function test_a_shown_file_does_not_bring_a_draft_file_whose_name_contains_its_name(): void
    {
        $file = ['module' => 'project', 'moduleId' => 5];
        $this->db->table('zp_file')->insert([
            ['id' => 10, 'encName' => 'report', 'extension' => 'png', 'realName' => 'report.png'] + $file,
            ['id' => 11, 'encName' => 'report.png', 'extension' => 'jpg', 'realName' => self::SECRET] + $file,
        ]);
        $this->db->table('zp_canvas_items')->where('id', 3)->update(['description' => '<img src="/files/get?encName=report.png&ext=jpg">']);
        $this->db->table('zp_tickets')->where('id', 11)->update(['description' => '<img src="/files/get?encName=report&ext=png">']);

        [$data, $json] = $this->export();

        $this->assertSame([1, 2, 10], array_column($data['data']['files'], 'id'));
        $this->assertStringNotContainsString(self::SECRET, $json);
    }

    /** @dataProvider unusualExtensions */
    public function test_an_unusual_extension_belongs_to_one_file_only(string $extension, string $inAddress): void
    {
        $file = ['module' => 'project', 'moduleId' => 5, 'encName' => 'plan'];
        $this->db->table('zp_file')->insert([
            ['id' => 10, 'extension' => $extension, 'realName' => 'plan'] + $file,
            ['id' => 11, 'extension' => 'png', 'realName' => self::SECRET] + $file,
        ]);
        $this->db->table('zp_canvas_items')->where('id', 3)->update(['description' => '<img src="/files/get?encName=plan&ext=png">']);
        $this->db->table('zp_tickets')->where('id', 11)->update(['description' => '<img src="/files/get?encName=plan&ext='.$inAddress.'">']);

        [$data, $json] = $this->export();

        $this->assertSame([1, 2, 10], array_column($data['data']['files'], 'id'));
        $this->assertStringNotContainsString(self::SECRET, $json);
    }

    /** @return array<string, array<int, string>> */
    public static function unusualExtensions(): array
    {
        return ['a hyphen' => ['x-png', 'x-png'], 'a plus' => ['c++', 'c++'], 'encoded' => ['x~1', 'x%7E1']];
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

    public function test_uploads_are_told_apart_by_their_whole_name(): void
    {
        $file = fn (int $id, string $module, int $on, string $extension): array => ['id' => $id, 'module' => $module, 'moduleId' => $on, 'encName' => 'my report', 'realName' => 'report', 'extension' => $extension];
        $this->db->table('zp_file')->insert([$file(10, 'project', 5, 'jpg'), $file(11, 'project', 5, 'png'), $file(12, 'ticket', 11, 'png')]);
        $show = fn (string $name, string $extension): string => '<img src="/files/get?module=project&encName='.$name.'&ext='.$extension.'&realName=report">';
        $this->db->table('zp_tickets')->where('id', 11)->update(['description' => $show('my report', 'jpg')]);
        $this->db->table('zp_canvas_items')->where('id', 3)->update(['description' => $show('my%20report', 'png')]);

        [$data] = $this->export();

        $this->assertSame([1, 2, 10, 12], array_column($data['data']['files'], 'id'));
    }

    public function test_many_old_images_dont_mean_many_queries(): void
    {
        $queries = function (): int {
            $this->db->flushQueryLog();
            $this->export();

            return count($this->db->getQueryLog());
        };
        $this->db->enableQueryLog();
        $before = $queries();

        foreach (array_chunk(range(1000, 2999), 200) as $ids) {
            $this->db->table('zp_file')->insert(array_map(fn (int $id): array => ['id' => $id, 'module' => '', 'moduleId' => 0, 'encName' => 'old'.$id, 'realName' => 'old', 'extension' => 'png'], $ids));
        }

        $this->assertLessThan($before + 10, $queries(), '2,000 files are read in batches of 500');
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
            ['id' => 3, 'canvasId' => 1, 'box' => 'article', 'title' => self::SECRET, 'status' => 'draft'],
        );
        $insert('zp_comment',
            ['id' => 1, 'module' => 'ticket', 'moduleId' => 11, 'text' => 'On the to-do'],
            ['id' => 2, 'module' => 'goalcanvasitem', 'moduleId' => 1, 'text' => 'On the goal'],
            ['id' => 3, 'module' => 'article', 'moduleId' => 3, 'text' => self::SECRET],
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
