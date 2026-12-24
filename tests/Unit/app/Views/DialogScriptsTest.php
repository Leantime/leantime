<?php

namespace Unit\app\Views;

use Illuminate\Contracts\Auth\Access\Gate;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\Support\DateTimeInfoEnum;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Wiki\Models\Article;
use Leantime\Domain\Wiki\Models\Wiki;
use Unit\TestCase;

/**
 * Dialogs are rendered with the bare layout (layouts/blank). A dialog that hands its script over
 * with @push('scripts') needs that layout to print it: once, after the form it works on.
 */
class DialogScriptsTest extends TestCase
{
    private const LAYOUT = 'global::layouts.blank';

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }
        if (! defined('CURRENT_URL')) {
            define('CURRENT_URL', 'http://localhost/');
        }

        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturn(true);
        app()->instance(PermissionService::class, $permissions);

        $gate = $this->createStub(Gate::class);
        $gate->method('check')->willReturn(true);
        $gate->method('allows')->willReturn(true);
        app()->instance(Gate::class, $gate);

        app()->instance(CommentRepository::class, $this->createMock(CommentRepository::class));

        session([
            'currentProject' => 5,
            'userdata.id' => 2,
            'usersettings.timezone' => 'UTC',
            'usersettings.language' => 'en-US',
            'usersettings.date_format' => 'm/d/Y',
            'usersettings.time_format' => 'h:i A',
        ]);
    }

    protected function tearDown(): void
    {
        unset($_GET['id'], $_GET['closeModal']);

        parent::tearDown();
    }

    /** @return array<string, array{0: string, 1: string, 2: \Closure}> view, a line of its script, its data */
    public static function dialogs(): array
    {
        return [
            'sprint' => ['sprints::sprintdialog', 'initSprintDates()', fn () => [
                'sprint' => (object) ['id' => 7, 'name' => 'Week 1', 'projectId' => 5, 'startDate' => '2026-12-01 00:00:00', 'endDate' => '2026-12-14 00:00:00'],
                'allAssignedprojects' => [['id' => 5, 'name' => 'Spring menu', 'type' => 'project']],
            ]],
            'new event' => ['calendar::addEvent', 'initEventDatepickers()', fn () => [
                'values' => ['description' => '', 'dateFrom' => '', 'dateTo' => '', 'allDay' => ''],
            ]],
            'event' => ['calendar::editEvent', 'initEventDatepickers()', fn () => [
                'values' => ['id' => 3, 'description' => 'Tasting', 'dateFrom' => '2026-12-01 09:00:00', 'dateTo' => '2026-12-01 10:00:00', 'allDay' => 'false'],
            ]],
            'idea' => ['ideas::ideaDialog', 'initComplexEditor()', fn () => [
                'canvasItem' => ['id' => '', 'box' => 'idea', 'status' => '', 'milestoneId' => '', 'description' => '', 'tags' => '', 'data' => ''],
                'currentCanvas' => 22,
                'milestones' => [],
            ]],
            'notebook' => ['wiki::wikiDialog', 'updateSaveButton();', fn () => ['wiki' => new Wiki]],
            'new user' => ['users::newUser', "'#dualselect select#selectOrigin'", fn () => [
                'values' => ['firstname' => '', 'lastname' => '', 'user' => '', 'phone' => '', 'role' => '', 'clientId' => '', 'jobTitle' => '', 'jobLevel' => '', 'department' => ''],
                'relations' => [], 'roles' => [], 'clients' => [], 'allProjects' => [], 'preSelectedClient' => '', 'staysInOwnClient' => false,
            ]],
            'files' => ['files::showAll', 'jQuery(".deleteFile").nyroModal()', fn () => ['files' => [], 'imgExtensions' => []]],
        ];
    }

    private static function article(): Article
    {
        $article = new Article;
        $article->id = '';
        $article->title = '';
        $article->data = 'far fa-file-alt';
        $article->tags = '';
        $article->status = 'draft';
        $article->parent = 0;
        $article->description = '';

        return $article;
    }

    /** @param  array<string, mixed>  $data */
    private function render(string $view, array $data): string
    {
        // The legacy template helper; nothing it prints matters here.
        $tpl = new class
        {
            public function __call(string $name, array $arguments): string
            {
                return '';
            }
        };

        return view($view, ['tpl' => $tpl, 'layout' => self::LAYOUT, 'dateTimeInfoEnum' => DateTimeInfoEnum::class] + $data)->render();
    }

    /**
     * @dataProvider dialogs
     */
    public function test_a_dialogs_script_arrives_once_after_its_form(string $view, string $script, \Closure $data): void
    {
        $_GET['id'] = '3';

        $html = $this->render($view, $data());

        $this->assertSame(1, substr_count($html, $script));
        $this->assertGreaterThan(strrpos($html, '</form>'), strpos($html, $script));
    }

    /**
     * The next dialog rendered in the same process gets its own script only.
     */
    public function test_a_dialog_gets_no_script_of_another_one(): void
    {
        $this->render('calendar::addEvent', self::dialogs()['new event'][2]());
        $html = $this->render('wiki::wikiDialog', ['wiki' => new Wiki]);

        $this->assertStringNotContainsString('initEventDatepickers', $html);
        $this->assertSame(1, substr_count($html, '<script'));
    }

    /**
     * One test for both, because the doc dialog's template declares a function: PHP can render it
     * only once per process.
     */
    public function test_the_doc_dialogs_script_arrives_once_and_only_closes_it_after_save_and_close(): void
    {
        $_GET['closeModal'] = '1';

        $html = $this->render('wiki::articleDialog', ['article' => self::article(), 'wikiHeadlines' => [], 'milestones' => []]);

        $this->assertSame(1, substr_count($html, 'initComplexEditor()'));
        $this->assertGreaterThan(strrpos($html, '</form>'), strpos($html, 'initComplexEditor()'));
        $this->assertMatchesRegularExpression('/ready\(function\(\)\{\s*(\/\/[^\n]*\s*)?jQuery\.nmTop\(\)\.close\(\);\s*return;/', $html);
    }

    public function test_after_saving_a_new_notebook_the_dialog_only_closes(): void
    {
        $_GET['closeModal'] = '1';

        $html = $this->render('wiki::wikiDialog', ['wiki' => new Wiki]);

        $this->assertStringContainsString('jQuery.nmTop().close()', $html);
        $this->assertStringNotContainsString('updateSaveButton', $html);
    }

    /**
     * `input` also fires for pasted, dictated and deleted text; `keypress` does not.
     */
    public function test_the_notebook_save_button_follows_every_change_of_the_title(): void
    {
        $html = $this->render('wiki::wikiDialog', ['wiki' => new Wiki]);

        $this->assertStringContainsString('title.on("input"', $html);
        $this->assertStringNotContainsString('keypress', $html);
    }
}
