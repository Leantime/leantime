<?php

declare(strict_types=1);

namespace Unit\app\Domain\Connector\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Connector\Repositories\FullImport as FullImportRepository;
use Leantime\Domain\Connector\Services\FullImport;
use Leantime\Domain\Install\Services\SchemaBuilder;
use Leantime\Domain\Setting\Services\SettingCache;
use Unit\TestCase;

/**
 * Bringing the rows of a full export into the real, empty tables.
 */
final class FullImportTest extends TestCase
{
    private const SECTIONS = [
        'roles' => ['table' => 'zp_roles', 'fields' => ['id' => 'id', 'key' => 'roleKey', 'name' => 'displayName', 'internalName' => 'name', 'baseRole' => 'baseRole', 'level' => 'level']],
        'projectMembers' => ['table' => 'zp_relationuserproject', 'fields' => ['id' => 'id', 'project' => 'project:projectId', 'person' => 'person:userId', 'role' => 'projectRole']],
        'todoHistory' => ['table' => 'zp_tickethistory', 'fields' => ['id' => 'id', 'todoId' => 'ticketId', 'field' => 'changeType', 'value' => 'changeValue']],
        'links' => ['table' => 'zp_entity_relationship', 'fields' => ['id' => 'id', 'from' => 'entityA', 'fromType' => 'entityAType', 'to' => 'entityB', 'toType' => 'entityBType', 'relationship' => 'relationship']],
        'people' => ['table' => 'zp_user', 'fields' => ['id' => 'id', 'email' => 'username', 'firstName' => 'firstname', 'status' => 'status', 'role' => 'role', 'accountType' => 'source']],
        'projects' => ['table' => 'zp_projects', 'fields' => ['id' => 'id', 'name' => 'name', 'partOf' => 'project:parent', 'options' => 'data:metadata']],
        'todos' => ['table' => 'zp_tickets', 'fields' => ['id' => 'id', 'title' => 'headline', 'description' => 'description', 'project' => 'project:projectId', 'assignedTo' => 'person:editorId', 'dueDate' => 'date:dateToFinish', 'plannedHours' => 'planHours']],
        'boards' => ['table' => 'zp_canvas', 'fields' => ['id' => 'id', 'type' => 'type', 'project' => 'project:projectId', 'createdBy' => 'person:author']],
        'files' => ['table' => 'zp_file', 'fields' => ['id' => 'id', 'name' => 'realName', 'extension' => 'extension', 'storedName' => 'encName']],
        'settings' => ['table' => 'zp_settings', 'fields' => ['key' => 'key', 'value' => 'data:value']],
    ];

    private Connection $db;

    private SettingCache $settingCache;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'import', 'database.connections.import' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $manager = new DatabaseManager(app(), new ConnectionFactory(app()));
        $this->db = $manager->connection();
        config(['cache.default' => 'array']);
        $this->settingCache = new SettingCache;
        DB::swap($manager);
        Schema::swap($this->db->getSchemaBuilder());
        (new \ReflectionClass(SchemaBuilder::class))->newInstanceWithoutConstructor()->createAllTables();
    }

    public function test_rows_keep_their_ids_links_texts_and_dates(): void
    {
        $result = $this->import([
            ['todos', ['id' => 40, 'title' => 'Plan ✓', 'description' => null, 'projectId' => 7, 'project' => 'Garden', 'assignedToId' => 3, 'assignedTo' => 'Ada', 'dueDate' => '2027-01-04T09:00:00Z', 'plannedHours' => 1.5]],
            ['projects', ['id' => 7, 'name' => 'Garden', 'partOfId' => null, 'partOf' => null, 'options' => ['modules' => ['wiki' => false]], 'statuses' => []]],
        ]);

        $this->assertSame(['imported' => ['todos' => 1, 'projects' => 1], 'skipped' => [], 'missingRoles' => [], 'foundRoles' => []], $result);
        $todo = (array) $this->db->table('zp_tickets')->first();
        $this->assertSame([40, 'Plan ✓', null, 7, '3', '2027-01-04 09:00:00', 1.5], array_map(fn (string $column) => $todo[$column], ['id', 'headline', 'description', 'projectId', 'editorId', 'dateToFinish', 'planHours']));
        $this->assertSame('{"modules":{"wiki":false}}', $this->db->table('zp_projects')->value('metadata'));
    }

    public function test_addresses_in_texts_lead_to_the_new_leantime(): void
    {
        $text = fn (string $leantime): string => '<img src="'.$leantime.'/files/get?a=1"> <a href="'.$leantime.'">'.$leantime.'#top '.$leantime.'?x=1 See '.$leantime.'. ';
        $others = 'https://old.test.example/x https://old.test:8080/x https://old.test-shop/ https://older.test/';
        $this->import([['todos', ['id' => 1, 'description' => $text('https://old.test').$others]]]);

        $this->assertSame($text('https://new.test').$others, $this->db->table('zp_tickets')->value('description'));
    }

    public function test_nobody_has_a_password_and_api_keys_are_inactive(): void
    {
        $this->import([
            ['people', ['id' => 3, 'email' => 'ada@example.test', 'firstName' => 'Ada', 'status' => 'a', 'role' => '50', 'accountType' => null]],
            ['people', ['id' => 4, 'email' => null, 'firstName' => 'Sync', 'status' => 'a', 'role' => '20', 'accountType' => 'api']],
            ['people', ['id' => 5, 'email' => 'left@example.test', 'firstName' => 'Lee', 'status' => '', 'role' => '', 'accountType' => null]],
        ]);

        $this->assertSame(
            [['ada@example.test', '', 'a', '50'], ['api-key-4', '', '0', '20'], ['left@example.test', '', '0', '0']],
            $this->db->table('zp_user')->orderBy('id')->get(['username', 'password', 'status', 'role'])->map(fn (object $row): array => array_values((array) $row))->all(),
        );
    }

    /** @dataProvider oldAddresses */
    public function test_only_texts_get_the_new_address(string $old): void
    {
        $this->import([
            ['people', ['id' => 4, 'email' => 'sync-api-20', 'firstName' => 'Sync', 'status' => 'a', 'role' => '20', 'accountType' => 'api']],
            ['people', ['id' => 5, 'email' => 'https://old.test', 'status' => 'a', 'role' => '20', 'accountType' => 'https://old.test']],
        ], from: $old);

        $this->assertSame(
            [['api-key-4', 'api', '0', '20'], ['https://old.test', 'https://old.test', 'a', '20']],
            $this->db->table('zp_user')->orderBy('id')->get(['username', 'source', 'status', 'role'])->map(fn (object $row): array => array_values((array) $row))->all(),
        );
    }

    /** @return array<string, array{string}> */
    public static function oldAddresses(): array
    {
        return ['an address' => ['https://old.test'], 'a word' => ['api'], 'a number' => ['20'], 'a letter' => ['a']];
    }

    public function test_names_are_shown_without_signs_nobody_can_see(): void
    {
        $import = new FullImport($this->createMock(FullImportRepository::class), new SettingCache);
        $before = $import->rolesBefore(function (callable $look): void {
            $look('people', ['id' => 5, 'firstName' => "Eve\x1b[2K\n\u{202e}", 'email' => "eve\x07@example.test", 'role' => '50']);
        });

        $this->assertSame([5 => 'Eve[2K (eve@example.test)'], $before['admins']);
    }

    public function test_a_custom_role_is_found_by_its_name_and_not_by_its_number(): void
    {
        $this->rolesHere([['Approver', 'manager', 101], ['Volunteer', 'commenter', 102], ['Auditor', 'admin', 103]]);

        $result = $this->import([
            ['roles', ['id' => 3, 'key' => 20, 'name' => 'Editor', 'internalName' => 'editor', 'baseRole' => null]],
            ['roles', ['id' => 101, 'key' => 101, 'name' => 'volunteer', 'internalName' => 'helper', 'baseRole' => 'commenter']],
            ['roles', ['id' => 102, 'key' => 102, 'name' => 'Guest', 'internalName' => 'guest', 'baseRole' => 'editor']],
            ['roles', ['id' => 103, 'key' => 103, 'name' => 'Auditor', 'internalName' => 'auditor', 'baseRole' => 'readonly']],
            ...array_map(fn (int $id, string $role): array => ['people', ['id' => $id, 'email' => $id.'@example.test', 'status' => 'a', 'role' => $role]], [1, 2, 3, 4, 5], ['101', '102', '103', '20', '104']),
            ['people', ['id' => 6, 'email' => null, 'status' => 'a', 'role' => '102', 'accountType' => 'api']],
            ['projectMembers', ['id' => 6, 'personId' => 6, 'projectId' => 1, 'role' => '102']],
            ...array_map(fn (int $id, ?string $role): array => ['projectMembers', ['id' => $id, 'personId' => 4, 'projectId' => $id, 'role' => $role]], [1, 2, 3, 4, 5], ['101', '102', '10', '', null]),
        ]);

        $this->assertSame([1 => '102', 2 => '5', 3 => '5', 4 => '20', 5 => '5', 6 => '5'], $this->db->table('zp_user')->pluck('role', 'id')->all());
        $this->assertSame([1 => '102', 2 => '5', 3 => '10', 4 => '', 5 => null, 6 => '5'], $this->db->table('zp_relationuserproject')->pluck('projectRole', 'id')->all());
        $this->assertEquals(['Guest' => [2 => 2, 4 => 4], 'Auditor' => [3 => 3], '104' => [5 => 5]], $result['missingRoles']);
        $this->assertSame(['volunteer'], $result['foundRoles']);
        $this->assertSame(['Approver', 'Volunteer', 'Auditor'], $this->db->table('zp_roles')->orderBy('roleKey')->pluck('displayName')->all(), 'the roles here stay as they are');
    }

    public function test_a_project_role_that_never_counted_doesnt_start_to(): void
    {
        $role = fn (int $key, string $name, string $base, int $level): array => ['roles', ['id' => $key, 'key' => $key, 'name' => $name, 'baseRole' => $base, 'level' => $level]];

        $result = $this->import([
            $role(101, 'Auditor', 'manager', 30),
            $role(102, 'Guest', 'editor', 20),
            ...array_map(fn (int $id, string $own): array => ['people', ['id' => $id, 'email' => $id.'@example.test', 'status' => 'a', 'role' => $own]], [1, 2, 3], ['101', '102', '103']),
            ...array_map(fn (int $id): array => ['projectMembers', ['id' => $id, 'personId' => $id, 'projectId' => 4, 'role' => '30']], [1, 2, 3]),
        ]);

        $this->assertSame(['5', '5', '5'], $this->db->table('zp_user')->orderBy('id')->pluck('role')->all());
        $this->assertSame(['5', '30', '5'], $this->db->table('zp_relationuserproject')->orderBy('id')->pluck('projectRole')->all(), 'below manager it counted before');
        $this->assertSame(['Auditor', 'Guest', 103], array_keys($result['missingRoles']));
    }

    public function test_without_roles_in_the_file_nobody_gets_one_that_happens_to_have_the_number(): void
    {
        $this->rolesHere([['Approver', 'manager', 101]]);

        $result = $this->import([['people', ['id' => 1, 'email' => 'ada@example.test', 'status' => 'a', 'role' => '101']]]);

        $this->assertSame('5', $this->db->table('zp_user')->value('role'));
        $this->assertSame([101 => [1 => 1]], $result['missingRoles']);
    }

    public function test_long_texts_are_written_in_several_statements(): void
    {
        $longest = 0;
        $this->db->listen(function (object $query) use (&$longest): void {
            $longest = max($longest, strlen(implode('', array_filter($query->bindings, 'is_string'))));
        });
        $text = str_repeat('x', 300 * 1024);

        $this->import(array_map(fn (int $id): array => ['todos', ['id' => $id, 'title' => 'T', 'description' => $text]], range(1, 10)));

        $this->assertSame(10, $this->db->table('zp_tickets')->where('description', $text)->count());
        $this->assertLessThanOrEqual(1024 * 1024, $longest);
    }

    public function test_only_known_settings_and_sections_are_imported(): void
    {
        $this->db->table('zp_settings')->insert([['key' => 'companysettings.sitename', 'value' => 'New'], ['key' => 'db-version', 'value' => '3.5.44']]);

        $result = $this->import([
            ['settings', ['key' => 'companysettings.sitename', 'value' => 'Pantry']],
            ['settings', ['key' => 'companysettings.list', 'value' => ['a' => 1.0]]],
            ['settings', ['key' => 'db-version', 'value' => '1']],
            ['plugins', ['id' => 1]],
        ]);

        $this->assertSame(['imported' => ['settings' => 2], 'skipped' => ['settings' => 1, 'plugins' => 1], 'missingRoles' => [], 'foundRoles' => []], $result);
        $this->assertEquals(
            ['companysettings.sitename' => 'Pantry', 'companysettings.list' => '{"a":1.0}', 'db-version' => '3.5.44'],
            $this->db->table('zp_settings')->pluck('value', 'key')->all(),
        );
    }

    public function test_private_notebooks_are_still_marked_as_private(): void
    {
        $this->import([
            ['boards', ['id' => 1, 'type' => 'notes', 'projectId' => null, 'project' => null, 'createdById' => 4]],
            ['boards', ['id' => 2, 'type' => 'wiki', 'projectId' => 7, 'project' => 'Garden', 'createdById' => 4]],
        ]);

        $this->assertSame([1 => -1, 2 => 7], $this->db->table('zp_canvas')->pluck('projectId', 'id')->all());
    }

    public function test_a_title_that_wouldnt_fit_anymore_keeps_the_old_address(): void
    {
        $this->db->statement('drop table zp_tickets');
        $this->db->statement('create table zp_tickets (id integer primary key, headline varchar(30), description text)');

        $this->import([['todos', ['id' => 1, 'title' => 'See https://old.test/tickets/1', 'description' => 'See https://old.test/tickets/1']]], 'https://longer.new.test');

        $row = $this->db->table('zp_tickets')->first();
        $this->assertSame('See https://old.test/tickets/1', $row->headline);
        $this->assertSame('See https://longer.new.test/tickets/1', $row->description);
    }

    /** @param  array<int, array{string, string, int}>  $roles  Name, base role and key. */
    private function rolesHere(array $roles): void
    {
        foreach ($roles as [$name, $baseRole, $key]) {
            $this->db->table('zp_roles')->insert(['name' => strtolower($name), 'displayName' => $name, 'baseRole' => $baseRole, 'roleKey' => $key, 'level' => 20]);
        }
    }

    /**
     * @dataProvider rowsAboutSomethingDeleted
     *
     * @param  array<string, mixed>  $row
     */
    public function test_nothing_new_gets_the_id_of_something_deleted(string $section, array $row): void
    {
        $this->import([
            ['people', ['id' => 3, 'email' => 'ada@example.test', 'status' => 'a', 'role' => '50']],
            [$section, $row],
        ], settings: '/^(company|user)settings\.[\w.]+$/');

        $this->assertSame([3], $this->db->table('zp_user')->pluck('id')->all());
        $this->assertSame(10, $this->db->table('zp_user')->insertGetId(['username' => 'new@example.test', 'role' => '20', 'status' => 'a']));
        $this->assertSame(10, $this->db->table('zp_tickets')->insertGetId(['headline' => 'New']));
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function rowsAboutSomethingDeleted(): array
    {
        return [
            'a to-do of theirs' => ['todos', ['id' => 1, 'title' => 'x', 'assignedToId' => '9', 'assignedTo' => null]],
            'a link to them' => ['links', ['id' => 1, 'from' => 9, 'fromType' => 'User', 'to' => 1, 'toType' => 'Ticket', 'relationship' => 'x']],
            'an assignment in the history' => ['todoHistory', ['id' => 1, 'todoId' => 1, 'field' => 'editors', 'value' => '9']],
            'a move to a project in the history' => ['todoHistory', ['id' => 1, 'todoId' => 1, 'field' => 'project', 'value' => '9']],
            'the history of a to-do' => ['todoHistory', ['id' => 1, 'todoId' => 9, 'field' => 'status', 'value' => '3000']],
            'a muted project' => ['settings', ['key' => 'usersettings.3.projectNotificationLevels', 'value' => ['2' => 'all', '9' => 'muted']]],
            'a muted project, as older versions stored it' => ['settings', ['key' => 'usersettings.3.projectMutedNotifications', 'value' => [9, 2]]],
            'the default client' => ['settings', ['key' => 'companysettings.defaultClientId', 'value' => '9']],
            'their settings' => ['settings', ['key' => 'usersettings.9.theme', 'value' => 'default']],
        ];
    }

    public function test_only_a_projects_own_statuses_are_stored(): void
    {
        $status = ['id' => 3, 'name' => 'Ideen', 'class' => 'label-info', 'statusType' => 'NEW', 'kanbanCol' => true, 'sortKey' => 2];
        $this->import([
            ['projects', ['id' => 1, 'name' => 'P', 'ownStatuses' => false, 'statuses' => [$status]]],
            ['projects', ['id' => 2, 'name' => 'P', 'ownStatuses' => true, 'statuses' => [$status, ['id' => -1, 'name' => 'Old']]]],
        ]);

        $stored = $this->db->table('zp_settings')->pluck('value', 'key')->all();
        $this->assertSame(['projectsettings.2.ticketlabels'], array_keys($stored));
        $this->assertSame([
            3 => ['name' => 'Ideen', 'class' => 'label-info', 'statusType' => 'NEW', 'kanbanCol' => true, 'sortKey' => 2],
            -1 => ['name' => 'Old', 'class' => 'label-default', 'statusType' => 'NEW', 'kanbanCol' => false, 'sortKey' => 2],
        ], safe_unserialize($stored['projectsettings.2.ticketlabels']));
    }

    public function test_no_old_value_stays_in_the_cache(): void
    {
        $rows = [
            ['settings', ['key' => 'companysettings.sitename', 'value' => 'Pantry']],
            ['projects', ['id' => 2, 'name' => 'P', 'ownStatuses' => true, 'statuses' => [['id' => 3, 'name' => 'Ideas', 'sortKey' => 1]]]],
        ];
        foreach ([[], [['todos', ['id' => 1, 'title' => ['broken']]]]] as $broken) {
            $this->settingCache->set('companysettings.sitename', 'Old');
            $this->settingCache->set('projectsettings.2.ticketlabels', 'Old');
            Cache::put('projectsettings.2.ticketlabels', ['Old']);

            $broken === [] ? $this->import($rows) : $this->assertRefused('damaged', [...$rows, ...$broken]);

            $this->assertNull($this->settingCache->get('companysettings.sitename'));
            $this->assertNull($this->settingCache->get('projectsettings.2.ticketlabels'));
            $this->assertFalse(Cache::has('projectsettings.2.ticketlabels'));
            $this->db->table('zp_projects')->delete();
        }
    }

    public function test_many_rows_arrive_and_new_ones_continue_after_them(): void
    {
        $this->import(array_map(fn (int $id): array => ['todos', ['id' => $id, 'title' => 'To-do '.$id]], range(1, 1201)));

        $this->assertSame(1201, $this->db->table('zp_tickets')->count());
        $this->assertSame(1202, $this->db->table('zp_tickets')->insertGetId(['headline' => 'Next']));
    }

    public function test_rows_with_different_fields_keep_their_values_apart(): void
    {
        $this->import([
            ['todos', ['id' => 1, 'title' => 'Only a title']],
            ['todos', ['id' => 2, 'description' => 'Only a description']],
            ['todos', ['id' => 3, 'title' => 'Both', 'description' => 'of them']],
            ['todos', ['id' => 4, 'title' => 'Title again']],
        ]);

        $this->assertSame(
            [['Only a title', null], [null, 'Only a description'], ['Both', 'of them'], ['Title again', null]],
            $this->db->table('zp_tickets')->orderBy('id')->get(['headline', 'description'])->map(fn (object $row): array => array_values((array) $row))->all(),
        );
    }

    public function test_nothing_is_written_over_existing_data(): void
    {
        $this->db->table('zp_projects')->insert(['name' => 'Already here']);

        $this->assertRefused('not_empty', [['todos', ['id' => 1, 'title' => 'New']]]);
        $this->assertSame(0, $this->db->table('zp_tickets')->count());
    }

    /**
     * @dataProvider brokenRows
     *
     * @param  array<string, mixed>  $row
     */
    public function test_one_broken_row_leaves_nothing_behind(string $section, array $row): void
    {
        $right = array_map(fn (int $id): array => ['todos', ['id' => $id, 'title' => 'Right']], range(1, 600));

        $this->assertRefused('damaged', [...$right, [$section, $row]]);
        $this->assertSame(0, $this->db->table('zp_tickets')->count());
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function brokenRows(): array
    {
        return [
            'a list as a title' => ['todos', ['id' => 700, 'title' => ['x']]],
            'a date in words' => ['todos', ['id' => 700, 'dueDate' => 'tomorrow']],
            'a day that does not exist' => ['todos', ['id' => 700, 'dueDate' => '2027-02-30T09:00:00Z']],
            'a time that does not exist' => ['todos', ['id' => 700, 'dueDate' => '2027-02-20T25:00:00Z']],
            'statuses that are no list' => ['projects', ['id' => 1, 'name' => 'P', 'statuses' => 'New']],
            'a stored name that leads elsewhere' => ['files', ['id' => 1, 'storedName' => '../../config/', 'extension' => 'env', 'file' => null]],
            'another file than the one in the ZIP' => ['files', ['id' => 1, 'storedName' => 'abc', 'extension' => 'png', 'file' => 'files/def.png']],
            'a status without an id' => ['projects', ['id' => 1, 'name' => 'P', 'ownStatuses' => true, 'statuses' => [['name' => 'New']]]],
            'a status twice' => ['projects', ['id' => 1, 'name' => 'P', 'ownStatuses' => true, 'statuses' => [['id' => 3, 'name' => 'New'], ['id' => 3, 'name' => 'Newer']]]],
            'a list in a status' => ['projects', ['id' => 1, 'name' => 'P', 'ownStatuses' => true, 'statuses' => [['id' => 3, 'name' => 'New', 'sortKey' => [1]]]]],
            'own statuses that are missing' => ['projects', ['id' => 1, 'name' => 'P', 'ownStatuses' => true]],
        ];
    }

    /**
     * @param  array<int, array{string, array<string, mixed>}>  $rows
     * @return array{imported: array<string, int>, skipped: array<string, int>}
     */
    private function import(array $rows, string $to = 'https://new.test/', array $sections = self::SECTIONS, string $settings = '/^companysettings\.\w+$/', string $from = 'https://old.test'): array
    {
        $repository = (new \ReflectionClass(FullImportRepository::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(FullImportRepository::class, 'connection'))->setValue($repository, $this->db);
        $read = (function () use ($rows): \Generator {
            foreach ($rows as [$section, $row]) {
                yield $section => $row;
            }
        })();

        return (new FullImport($repository, $this->settingCache))->bringIn($read, $sections, $settings, $from, $to);
    }

    /** @param  array<int, array{string, array<string, mixed>}>  $rows */
    private function assertRefused(string $why, array $rows): void
    {
        try {
            $this->import($rows);
        } catch (ValidationException $e) {
            $this->assertSame(['file' => ['notification.full_import_'.$why]], $e->getErrorData());

            return;
        }
        $this->fail('The rows were accepted.');
    }
}
