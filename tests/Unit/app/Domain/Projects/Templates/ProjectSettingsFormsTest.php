<?php

namespace Unit\app\Domain\Projects\Templates;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Contracts\Auth\Access\Gate;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Leantime\Domain\Auth\Models\Roles;
use Unit\TestCase;

/**
 * Project settings: the forms have to send the names ShowProject::post(), updateProjectUsers() and
 * saveStatusLabels() read. A name that is missing there would save an empty value.
 */
final class ProjectSettingsFormsTest extends TestCase
{
    private DOMXPath $page;

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        // The view factory and @can would ask the database, which unit tests don't have.
        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('isManagedPermission')->willReturn(true);
        $permissions->method('currentUserCan')->willReturn(true);
        app()->instance(PermissionService::class, $permissions);
        app()->instance(Gate::class, app(Gate::class)->forUser((object) ['id' => 1]));

        $document = new DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$this->renderPage());
        libxml_clear_errors();
        $this->page = new DOMXPath($document);
    }

    public function test_details_sends_every_field_the_project_is_saved_with(): void
    {
        $fields = $this->fieldsOf('projectdetails');

        foreach (['name', 'details', 'clientId', 'projectState', 'hourBudget', 'dollarBudget', 'globalProjectUserAccess', 'type', 'start', 'end', 'save'] as $name) {
            $this->assertContains($name, $fields);
        }
        foreach (['start' => 'from', 'end' => 'to'] as $name => $role) {
            $date = $this->page->query('//*[@name="'.$name.'"]')->item(0);
            $this->assertSame($role, $date->getAttribute('data-lt-date-role'), 'the end cannot be before the start');
            $this->assertNotSame('', $date->getAttribute('data-lt-date-range'));
        }
    }

    public function test_the_browser_asks_for_a_title(): void
    {
        $this->assertSame(1, $this->page->query('//*[@id="projectdetails"]//form//input[@name="name"][@required]')->length);
    }

    /** Its three choices are saved by these values. */
    public function test_who_has_access_offers_the_saved_values(): void
    {
        $values = [];
        foreach ($this->page->query('//select[@name="globalProjectUserAccess"]/option') as $option) {
            $values[] = $option instanceof DOMElement ? $option->getAttribute('value') : '';
        }

        $this->assertSame(['restricted', 'clients', 'all'], $values);
    }

    public function test_team_sends_the_people_and_their_roles(): void
    {
        $fields = $this->fieldsOf('team');

        $this->assertContains('saveUsers', $fields);
        $this->assertContains('editorId[]', $fields);
        $this->assertContains('userProjectRole-7', $fields);
        $this->assertSame(['7'], $this->valuesOf('//*[@id="team"]//*[@data-lt-team-list]//input[@name="editorId[]"]'), 'only people on the project are sent');
    }

    public function test_statuses_send_every_field_of_each_status(): void
    {
        $fields = $this->fieldsOf('todosettings');

        $this->assertContains('submitSettings', $fields);
        $this->assertContains('labelsRevision', $fields);
        $this->assertSame(['3', '-1'], $this->valuesOf('//*[@id="todosettings"]//input[@name="labelKeys[]"]'));
        foreach (['3', '-1'] as $key) {
            foreach (['label-', 'labelClass-', 'labelType-', 'labelKanbanCol-', 'labelSort-'] as $name) {
                $this->assertContains($name.$key, $fields);
            }
        }
    }

    public function test_the_picture_is_saved_with_a_real_button_that_does_not_send_the_form(): void
    {
        $save = $this->page->query('//*[@id="save-picture"]')->item(0);

        $this->assertInstanceOf(DOMElement::class, $save);
        $this->assertSame('button', $save->tagName);
        $this->assertSame('button', $save->getAttribute('type'));
        $this->assertStringContainsString('fileupload-exists', $save->getAttribute('class'), 'shows once a picture is picked');
    }

    public function test_the_new_templates_have_no_inline_handlers(): void
    {
        $files = glob(APP_ROOT.'/app/Domain/Projects/Templates/partials/settings/*.blade.php');
        $this->assertContains('details.blade.php', array_map(basename(...), $files), 'the folder is where this test looks');

        foreach ($files as $file) {
            $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=\s*["\']/i', (string) file_get_contents($file), basename($file));
        }
    }

    public function test_statuses_are_added_and_removed_with_real_buttons(): void
    {
        $remove = $this->page->query('//*[@id="todoStatusList"]//button[@data-lt-status-remove]');
        $this->assertSame(1, $remove->length, 'the archive status has a lock instead');
        $this->assertSame('3', $remove->item(0)->getAttribute('data-lt-status-remove'));
        $this->assertSame('button', $remove->item(0)->getAttribute('type'), 'a submit button would save the page');
        $this->assertNotSame('', $remove->item(0)->getAttribute('aria-label'));

        $new = $this->page->query('//button[@data-lt-status-remove="XXNEWKEYXX"]');
        $this->assertSame(1, $new->length, 'the row a new status is copied from');
        $this->assertSame('button', $new->item(0)->getAttribute('type'));

        $add = $this->page->query('//*[@id="todosettings"]//button[@data-lt-status-add]');
        $this->assertSame(1, $add->length);
        $this->assertSame('button', $add->item(0)->getAttribute('type'));
    }

    /**
     * projectsController.js finds the controls by these attributes. Renamed on one side only, a
     * control would do nothing.
     */
    public function test_the_page_has_every_attribute_the_script_looks_for(): void
    {
        $script = (string) file_get_contents(APP_ROOT.'/app/Domain/Projects/Js/projectsController.js');
        preg_match_all('/\[(data-lt-(?:team|picture|status)[a-z-]*)\]/', $script, $found);
        $attributes = array_unique($found[1]);
        $this->assertGreaterThanOrEqual(10, count($attributes));

        foreach ($attributes as $attribute) {
            $this->assertGreaterThan(0, $this->page->query('//*[@'.$attribute.']')->length, $attribute);
        }
    }

    /** @return array<int, string> The names of all fields in one section of the page. */
    private function fieldsOf(string $section): array
    {
        $names = [];
        foreach ($this->page->query('//*[@id="'.$section.'"]//form//*[@name]') as $field) {
            $names[] = $field->getAttribute('name');
        }

        return array_values(array_unique($names));
    }

    /** @return array<int, string> */
    private function valuesOf(string $query): array
    {
        return array_map(fn (DOMElement $field): string => $field->getAttribute('value'), iterator_to_array($this->page->query($query), false));
    }

    private function renderPage(): string
    {
        $layoutDir = sys_get_temp_dir().'/lt-project-settings-layout-'.getmypid();
        if (! is_dir($layoutDir)) {
            mkdir($layoutDir);
        }
        file_put_contents($layoutDir.'/stub.blade.php', '@yield("content")');
        app('view')->addNamespace('projectsettingstest', $layoutDir);

        $tpl = new class
        {
            public function __call(string $name, array $arguments): string
            {
                return '';
            }
        };
        app('view')->share(['tpl' => $tpl, 'roles' => Roles::class]);

        $person = ['jobTitle' => '', 'source' => '', 'status' => 'a', 'role' => Roles::$editor, 'modified' => '2026-01-01 00:00:00'];
        $ada = ['id' => 7, 'firstname' => 'Ada', 'lastname' => 'Lee', 'projectRole' => ''] + $person;
        $ben = ['id' => 8, 'firstname' => 'Ben', 'lastname' => 'Ode'] + $person;
        $status = ['class' => 'label-info', 'kanbanCol' => true];

        return view('projects::showProject', [
            'layout' => 'projectsettingstest::stub',
            'project' => [
                'id' => 5, 'name' => 'Launch', 'details' => '', 'clientId' => 1, 'state' => 0, 'type' => 'project',
                'hourBudget' => '0', 'dollarBudget' => '0', 'psettings' => 'restricted', 'start' => '', 'end' => '',
                'modified' => '2026-01-01 00:00:00', 'assignedUsers' => [$ada],
            ],
            'clients' => [['id' => 1, 'name' => 'Client A']],
            'projectTypes' => ['project' => 'label.project', 'other' => 'label.other'],
            'availableUsers' => [$ada, $ben],
            'todoStatus' => [
                3 => ['name' => 'New', 'statusType' => 'NEW', 'sortKey' => 1] + $status,
                -1 => ['name' => 'Archived', 'statusType' => 'DONE', 'sortKey' => 2] + $status,
            ],
            'todoStatusRevision' => 'abc',
            'projectMuteCount' => 0,
            'mattermostWebhookURL' => '', 'slackWebhookURL' => '',
            'zulipHook' => ['zulipURL' => '', 'zulipEmail' => '', 'zulipBotKey' => '', 'zulipStream' => '', 'zulipTopic' => ''],
            'telegramHook' => ['telegramBotToken' => '', 'telegramChatId' => '', 'telegramTopicId' => ''],
        ])->render();
    }
}
