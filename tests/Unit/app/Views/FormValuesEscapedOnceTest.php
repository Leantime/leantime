<?php

namespace Unit\app\Views;

use Codeception\Test\Feature\Stub;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Support\Facades\Blade;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\Template;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Logicmodelcanvas\Controllers\Export;
use Leantime\Domain\Wiki\Models\Article;
use Leantime\Domain\Wiki\Models\Wiki;
use Unit\TestCase;

/**
 * Form fields hold the stored text as typed. A value escaped twice comes back from the browser
 * with one layer still on, so every save added another ("&" became "&amp;", then "&amp;amp;").
 */
final class FormValuesEscapedOnceTest extends TestCase
{
    use Stub;

    private const TYPED = 'Tools & staff <script>alert(1)</script> "quoted" \'text\' &amp;';

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        // The view factory discovers plugin composer paths and can() checks the permission
        // engine; both hit the database, which unit tests do not have.
        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturn(true);
        app()->instance(PermissionService::class, $permissions);

        $gate = $this->createStub(Gate::class);
        $gate->method('check')->willReturn(true);
        $gate->method('any')->willReturn(true);
        $gate->method('allows')->willReturn(true);
        $gate->method('denies')->willReturn(false);
        app()->instance(Gate::class, $gate);

        app()->instance(CommentRepository::class, $this->createMock(CommentRepository::class));

        session(['currentProject' => 1, 'userdata.id' => 1]);
    }

    /**
     * Renders a template the way its controller does. The escape helpers of the template class
     * are the real ones.
     *
     * @param  array<string, mixed>  $data
     */
    private function page(string $view, array $data): \DOMXPath
    {
        $tpl = $this->make(Template::class, [
            'displayNotification' => '',
            'dispatchTplEvent' => null,
            'dispatchTplFilter' => fn ($name, $payload) => $payload,
            '__' => fn ($key) => $key,
            'get' => fn ($key) => $data[$key] ?? null,
        ]);

        view()->share('tpl', $tpl);

        $html = view($view, ['layout' => 'global::layouts.blank'] + $data)->render();

        $this->assertStringNotContainsString('<script>alert(1)', $html);

        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new \DOMXPath($dom);
    }

    private function assertField(string $expected, \DOMXPath $page, string $query, string $attribute = 'value'): void
    {
        $field = $page->query($query)->item(0);

        $this->assertInstanceOf(\DOMElement::class, $field, 'No '.$query.' on the page.');
        $this->assertSame($expected, $field->getAttribute($attribute));
    }

    /** @return array<string, mixed> */
    private function logicModelItem(string $box): array
    {
        return [
            'canvasItem' => [
                'id' => 7, 'box' => $box, 'description' => self::TYPED, 'conclusion' => self::TYPED,
                'why_this_matters' => self::TYPED, 'starting_picture' => self::TYPED,
            ],
            'canvasTypes' => [$box => ['icon' => 'fa-box', 'title' => 'box']],
            'statusLabels' => [],
            'relatesLabels' => [],
            'dataLabels' => [
                1 => ['active' => true, 'title' => 'one', 'field' => 'conclusion'],
                2 => ['active' => false, 'title' => 'two', 'field' => 'data'],
                3 => ['active' => false, 'title' => 'three', 'field' => 'assumptions'],
            ],
            'currentCanvas' => 1,
            'comments' => [],
        ];
    }

    public function test_the_logic_model_window_shows_the_text_as_typed(): void
    {
        $page = $this->page('logicmodelcanvas::canvasDialog', $this->logicModelItem('lm_inputs'));

        $this->assertField(self::TYPED, $page, '//input[@name="description"]');
        $this->assertField(self::TYPED, $page, '//input[@name="why_this_matters"]');
        $this->assertField(self::TYPED, $page, '//input[@name="starting_picture"]');
    }

    public function test_the_logic_model_suggestion_copies_the_title_as_typed(): void
    {
        $page = $this->page('logicmodelcanvas::canvasDialog', $this->logicModelItem('lm_outcomes'));

        $this->assertField(self::TYPED, $page, '//button[contains(@class, "lm-suggest-why")]', 'data-source-title');
        $this->assertField(self::TYPED, $page, '//button[contains(@class, "lm-suggest-why")]', 'data-source-body');
    }

    public function test_the_logic_model_export_holds_the_titles_as_typed(): void
    {
        $export = new class extends Export
        {
            public function __construct() {}

            /** @param  array<int, array<string, mixed>>  $records */
            public function xml(string $title, array $records): string
            {
                $this->canvasTypes = ['lm_inputs' => []];

                return $this->xmlExport('logicmodelcanvas', $title, $records);
            }
        };

        $xml = $export->xml(self::TYPED, [['box' => 'lm_inputs', 'description' => self::TYPED, 'author' => 1]]);

        $dom = new \DOMDocument;
        $this->assertTrue($dom->loadXML($xml));
        $this->assertSame(self::TYPED, $dom->getElementsByTagName('title')->item(0)->textContent);
        $this->assertSame(self::TYPED, $dom->getElementsByTagName('description')->item(0)->textContent);
    }

    public function test_the_idea_window_shows_the_title_as_typed(): void
    {
        $page = $this->page('ideas::ideaDialog', [
            'canvasItem' => [
                'id' => 7, 'box' => 'idea', 'description' => self::TYPED, 'status' => '', 'milestoneId' => '',
                'tags' => '', 'data' => '', 'canvasId' => 1,
            ],
            'currentCanvas' => 1,
            'milestones' => [],
            'comments' => [],
        ]);

        $this->assertField(self::TYPED, $page, '//input[@name="description"]');
    }

    public function test_the_event_windows_show_the_title_as_typed(): void
    {
        $values = [
            'id' => 7, 'description' => self::TYPED, 'allDay' => 'false',
            'dateFrom' => '2026-01-02 10:00:00', 'dateTo' => '2026-01-02 11:00:00',
        ];
        $_GET['id'] = 7;

        try {
            foreach (['calendar::addEvent', 'calendar::editEvent'] as $view) {
                $this->assertField(self::TYPED, $this->page($view, ['values' => $values]), '//input[@name="description"]');
            }
        } finally {
            unset($_GET['id']);
        }
    }

    public function test_the_wiki_window_shows_the_name_as_typed(): void
    {
        $wiki = new Wiki;
        $wiki->id = 3;
        $wiki->title = self::TYPED;

        $this->assertField(self::TYPED, $this->page('wiki::wikiDialog', ['wiki' => $wiki]), '//input[@name="title"]');
    }

    /**
     * The article templates declare functions, so one test run can render each of them only once.
     * Only their title field is rendered here.
     */
    public function test_the_article_title_fields_show_the_title_as_typed(): void
    {
        $article = new Article;
        $article->title = self::TYPED;

        $window = $this->titleField('articleDialog', $article);
        $this->assertField(self::TYPED, $window, '//input[@name="title"]');

        // The page only saves a title that differs from data-original.
        $page = $this->titleField('show', $article);
        $this->assertField(self::TYPED, $page, '//input[@id="wikiTitleEditable"]');
        $this->assertField(self::TYPED, $page, '//input[@id="wikiTitleEditable"]', 'data-original');
    }

    private function titleField(string $template, Article $article): \DOMXPath
    {
        $source = file_get_contents(APP_ROOT.'/app/Domain/Wiki/Templates/'.$template.'.blade.php');
        $found = preg_match('/<x-global::forms\.text-input\s[^>]*?variant="headline".*?\/>/s', $source, $tag);
        $this->assertSame(1, $found, 'No title field in '.$template.'.');

        $html = Blade::render($tag[0], [
            'tpl' => $this->make(Template::class),
            'currentArticle' => $article,
        ]);
        $this->assertStringNotContainsString('<script>alert(1)', $html);

        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new \DOMXPath($dom);
    }

    public function test_the_project_integrations_show_the_values_as_typed(): void
    {
        $fields = [
            'zulip' => ['zulipURL', 'zulipEmail', 'zulipBotKey', 'zulipStream', 'zulipTopic'],
            'telegram' => ['telegramBotToken', 'telegramChatId', 'telegramTopicId'],
            'urls' => ['mattermostWebhookURL', 'slackWebhookURL', 'discordWebhookURL1', 'discordWebhookURL2', 'discordWebhookURL3'],
        ];

        $page = $this->page('projects::showProject', array_fill_keys($fields['urls'], self::TYPED) + [
            'project' => [
                'id' => 1, 'name' => 'Project', 'details' => '', 'clientId' => 1, 'type' => 'project', 'parent' => 0,
                'state' => 0, 'psettings' => '', 'hourBudget' => 0, 'dollarBudget' => 0, 'start' => '', 'end' => '',
                'assignedUsers' => [], 'menuType' => '', 'modified' => '',
            ],
            'zulipHook' => array_fill_keys($fields['zulip'], self::TYPED),
            'telegramHook' => array_fill_keys($fields['telegram'], self::TYPED),
            'roles' => new Roles,
            'projectMuteCount' => 0, 'availableUsers' => [], 'todoStatus' => [], 'clients' => [], 'projectTypes' => [], 'menuTypes' => [],
            'comments' => [],
        ]);

        foreach (array_merge(...array_values($fields)) as $name) {
            $this->assertField(self::TYPED, $page, '//input[@name="'.$name.'"]');
        }
    }

    public function test_a_refused_quick_add_keeps_the_title_as_typed(): void
    {
        $page = $this->page('tickets::partials.quickadd-form', [
            'statusId' => 3,
            'swimlaneKey' => null,
            'reopenState' => ['status' => 3, 'swimlane' => null, 'headline' => self::TYPED, 'error' => 'No'],
        ]);

        $this->assertField(self::TYPED, $page, '//input[@name="headline"]');
    }

    public function test_the_company_name_is_shown_as_typed(): void
    {
        $this->assertField(self::TYPED, $this->companySettingsPage(), '//input[@name="name"]');
    }

    /**
     * Turning the phone notifications off sends '0'. While the switch is grayed out nothing is
     * sent, so the stored choice stays.
     */
    public function test_the_phone_notification_switch_is_sent_only_while_it_can_be_used(): void
    {
        $off = '//input[@type="hidden"][@name="pushRelayEnabled"][@value="0"]';

        $this->assertSame(1, $this->companySettingsPage(['pushRelayAvailable' => true])->query($off)->length);
        $this->assertSame(0, $this->companySettingsPage(['pushRelayAvailable' => false])->query($off)->length);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function companySettingsPage(array $values = []): \DOMXPath
    {
        return $this->page('setting::editCompanySettings', $values + [
            'companySettings' => [
                // As Setting::saveCompanySettings() stores it.
                'name' => htmlspecialchars(addslashes(self::TYPED)),
                'language' => 'en-US', 'telemetryAllowedByConfig' => false, 'telemetryActive' => false,
                'messageFrequency' => '', 'emojiSuggestions' => true, 'defaultClientId' => 0,
                'idleTimeoutMinutes' => 0, 'helpGuideAllowedByConfig' => false,
                'logo' => '', 'primarycolor' => '', 'secondarycolor' => '',
            ],
            'languageList' => [], 'clients' => null, 'emailFrequencyChoices' => [], 'idleTimeoutOptions' => [], 'notificationCategories' => [],
            'defaultNotificationTypes' => [], 'defaultRelevance' => 'all', 'relevanceLevels' => [], 'apiKeys' => [],
            'pushRelayEnabled' => false, 'pushRelayContent' => 'full', 'pushDirectConfigured' => false,
            'pushRelayAvailable' => false, 'pluginSettings' => null,
        ]);
    }
}
