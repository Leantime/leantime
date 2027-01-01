<?php

namespace Unit\app\Domain\Plugins\Templates;

use Codeception\Test\Feature\Stub;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Plugins\Plugins as CorePlugins;
use Leantime\Core\UI\Template;
use Leantime\Domain\Plugins\Hxcontrollers\Manage;
use Leantime\Domain\Plugins\Models\InstalledPlugin;
use Leantime\Domain\Plugins\Models\MarketplacePlugin;
use Leantime\Domain\Plugins\Models\PluginProblem;
use Leantime\Domain\Plugins\Permissions\PluginsPermissions;
use Unit\TestCase;

/**
 * The rows on Plugins > Manage: what each one says, which one button it has, and what never shows:
 * a whole license key, or marketplace text as HTML.
 */
final class ManageRowsRenderTest extends TestCase
{
    use Stub;

    private const KEY = 'MADE-UP-KEY-7K2F';

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        // The view factory discovers plugin composer paths and can() checks the permission
        // engine; both hit the database, which unit tests do not have.
        $plugins = $this->createMock(CorePlugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(CorePlugins::class, $plugins);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturn(true);
        app()->instance(PermissionService::class, $permissions);

        $settings = new AppSettings;
        $settings->appVersion = '3.18.0';
        app()->instance(AppSettings::class, $settings);

        $this->helpPages(true);
    }

    private function helpPages(bool $known): void
    {
        view()->share('tpl', $this->make(Template::class, [
            'dispatchTplEvent' => null,
            'dispatchTplFilter' => fn (string $hook, mixed $payload, array $params = []) => $hook === 'problemHelp' && $known && ($params['problem'] ?? '') !== ''
                ? '<a href="#'.$params['problem'].'">Help</a>'
                : $payload,
        ]));
    }

    private function installed(array $values = []): InstalledPlugin
    {
        $plugin = new InstalledPlugin;
        foreach ($values + [
            'id' => 7, 'name' => 'Notes', 'description' => 'Keep notes.', 'version' => '1.5.2', 'foldername' => 'Notes',
            'enabled' => true, 'type' => 'marketplace', 'format' => 'phar', 'license' => self::KEY, 'compatible' => true,
        ] as $property => $value) {
            $plugin->{$property} = $value;
        }

        return $plugin;
    }

    private function row(string $view, array $data): \DOMXPath
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.view('plugins::partials.manage.'.$view, $data + ['pluginsReadOnly' => false])->render());

        return new \DOMXPath($dom);
    }

    private function text(\DOMXPath $row, string $query = '//li'): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $row->query($query)->item(0)?->textContent));
    }

    /** @return array<int, string> */
    private function buttons(\DOMXPath $row): array
    {
        return array_map(fn (\DOMNode $button): string => trim($button->textContent), iterator_to_array($row->query('//*[contains(@class, "plugin-action")]/*')));
    }

    private function problem(array $values = []): array
    {
        return $values + ['id' => 7, 'plugin' => 'Notes', 'problem' => 'license_not_confirmed', 'message' => 'Reason <b>here</b>', 'help' => 'plugin-wont-enable', 'helpUrl' => null, 'accountUrl' => 'https://store.example/my-account/'];
    }

    public function test_an_installed_row_shows_the_end_of_the_key_and_never_the_key(): void
    {
        $plugin = $this->installed(['place' => ['path' => ['My Work', 'Notes'], 'url' => BASE_URL.'/notes/show']]);
        $row = $this->row('installedRow', ['plugin' => $plugin]);

        $this->assertStringContainsString('Ending in 7K2F', $this->text($row));
        $this->assertStringNotContainsString(self::KEY, $row->document->saveHTML());
        $this->assertSame('My Work > Notes', $this->text($row, '//dd/a'));
        $this->assertSame(BASE_URL.'/notes/show', $row->query('//dd/a')->item(0)->getAttribute('href'));

        // Too short to show a part of it.
        $this->assertStringNotContainsString('abc-12', $this->row('installedRow', ['plugin' => $this->installed(['license' => 'abc-12'])])->document->saveHTML());
    }

    public function test_each_state_has_its_own_word_and_at_most_one_button(): void
    {
        foreach ([
            ['On', [], []],
            ['Turned off', ['Turn on'], ['enabled' => false]],
            ['On', ['Update to 1.6.0'], ['availableUpdate' => '1.6.0']],
            ['Not compatible', [], ['compatible' => false, 'needsLeantime' => '3.19', 'enabled' => false]],
            ['Not compatible', ['Update to 1.6.0'], ['compatible' => false, 'availableUpdate' => '1.6.0']],
        ] as [$state, $buttons, $values]) {
            $row = $this->row('installedRow', ['plugin' => $this->installed($values)]);

            $this->assertStringContainsString($state, $this->text($row, '//*[contains(@class, "lt-accordion-actions")]'));
            $this->assertSame($buttons, $this->buttons($row));
        }

        $this->assertStringContainsString('Needs Leantime 3.19 or newer. You have 3.18.0.', $this->text($this->row('installedRow', ['plugin' => $this->installed(['compatible' => false, 'needsLeantime' => '3.19'])])));
    }

    public function test_deleting_asks_first_and_a_name_cannot_break_out_of_the_question(): void
    {
        foreach (['marketplace' => 'license key', 'custom' => 'its files'] as $type => $words) {
            $row = $this->row('installedRow', ['plugin' => $this->installed(['type' => $type, 'enabled' => false, 'name' => '"onclick="alert(1)" 100% <b>More</b>'])]);
            $link = $row->query('//a[@data-post-field="remove"]')->item(0);
            $question = $link->getAttribute('data-post-confirm');

            $this->assertFalse($link->hasAttribute('onclick'));
            $this->assertStringContainsString('Delete "onclick="alert(1)" 100% <b>More</b>?', $question);
            $this->assertStringContainsString($words, $question);
            $this->assertStringContainsString('To keep the data, leave it turned off.', $question);
            $this->assertSame(0, $row->query('//b')->length);
        }
    }

    public function test_deleting_a_plugin_that_is_on_offers_to_turn_it_off_first(): void
    {
        $row = $this->row('installedRow', ['plugin' => $this->installed()]);
        $delete = $row->query('//a[contains(@class, "delete")]')->item(0);

        $this->assertSame(0, $row->query('//*[@data-post-field="remove"]')->length);
        $this->assertSame('disable', $delete->getAttribute('data-post-field'));
        $this->assertSame("Notes is on, and a plugin that is on can't be deleted. Turn it off now? Its data is kept. After that, you can delete it.", $delete->getAttribute('data-post-confirm'));
    }

    public function test_where_plugins_are_read_only_a_row_only_turns_on_and_off(): void
    {
        $fields = fn (array $values): array => array_map(
            fn (\DOMElement $link): string => $link->getAttribute('data-post-field'),
            iterator_to_array($this->row('installedRow', ['pluginsReadOnly' => true, 'plugin' => $this->installed($values)])->query('//*[@data-post-field]'))
        );

        $this->assertSame(['disable'], $fields([]));
        $this->assertSame(['enable'], $fields(['enabled' => false]));

        // Nobody here can put its files back, so it says who can and asks for no key.
        foreach ([self::KEY, ''] as $key) {
            $row = $this->row('installedRow', ['pluginsReadOnly' => true, 'plugin' => $this->installed(['filesMissing' => true, 'license' => $key])]);
            $this->assertStringContainsString(__('text.plugin_files_missing_read_only'), $this->text($row));
            $this->assertSame(0, $row->query('//form | //*[@data-plugin-key-toggle]')->length);
        }
    }

    public function test_a_plugin_from_the_config_file_has_no_buttons(): void
    {
        $row = $this->row('installedRow', ['plugin' => $this->installed(['type' => 'system', 'id' => null])]);

        $this->assertSame(0, $row->query('//*[@data-post-field]')->length);
        $this->assertStringContainsString(__('text.system_plugin_locked'), $this->text($row));
    }

    public function test_why_it_was_not_turned_on_is_text_with_one_help_link(): void
    {
        $off = $this->installed(['enabled' => false]);
        $links = fn (\DOMXPath $row): array => array_map(fn (\DOMElement $link): string => $link->getAttribute('href'), iterator_to_array($row->query('//dd//a')));

        $row = $this->row('installedRow', ['plugin' => $off, 'problem' => $this->problem()]);
        $this->assertStringContainsString('Reason <b>here</b>', $this->text($row));
        $this->assertSame(['Try again'], $this->buttons($row));
        $this->assertSame(['#plugin-wont-enable'], $links($row));
        $this->assertFalse($row->query('//details')->item(0)->hasAttribute('open'));

        $row = $this->row('installedRow', ['plugin' => $off, 'problem' => $this->problem(['helpUrl' => 'https://docs.leantime.io/x'])]);
        $this->assertSame(['https://docs.leantime.io/x'], $links($row), "the marketplace's own page takes the place of ours");

        $this->helpPages(false);
        $this->assertSame([], $links($this->row('installedRow', ['plugin' => $off, 'problem' => $this->problem()])));

        $row = $this->row('installedRow', ['plugin' => $off, 'problem' => $this->problem(['problem' => 'too_many_users'])]);
        $this->assertSame(['Upgrade license'], $this->buttons($row));
    }

    public function test_a_key_problem_opens_the_row_at_the_key_box(): void
    {
        $row = $this->row('installedRow', ['plugin' => $this->installed(['enabled' => false]), 'problem' => $this->problem(['problem' => 'license_key_unknown'])]);

        $this->assertTrue($row->query('//details')->item(0)->hasAttribute('open'));
        $this->assertFalse($row->query('//*[contains(@class, "plugin-key-box")]')->item(0)->hasAttribute('hidden'));

        $row = $this->row('installedRow', ['plugin' => $this->installed()]);
        $this->assertFalse($row->query('//details')->item(0)->hasAttribute('open'));
        $this->assertTrue($row->query('//*[contains(@class, "plugin-key-box")]')->item(0)->hasAttribute('hidden'));
    }

    public function test_a_plugin_without_its_files_never_says_on(): void
    {
        $missing = ['filesMissing' => true, 'enabled' => true];

        // With a key, one button puts them back.
        $row = $this->row('installedRow', ['plugin' => $this->installed($missing)]);
        $actions = $this->text($row, '//*[contains(@class, "lt-accordion-actions")]');
        $this->assertStringContainsString('Files missing', $actions);
        $this->assertStringContainsString('Install again', $actions);
        $this->assertStringNotContainsString(' On ', $actions);
        $form = $row->query('//form[contains(@hx-post, "/installAgain")]')->item(0);
        $this->assertSame('post', $form->getAttribute('method'));
        $this->assertSame(0, $row->query('.//input[@name="license"]', $form)->length);
        $this->assertStringNotContainsString(self::KEY, $row->document->saveHTML());

        // Without one, the key box is open.
        $row = $this->row('installedRow', ['plugin' => $this->installed($missing + ['license' => ''])]);
        $this->assertFalse($row->query('//*[contains(@class, "plugin-key-box")]')->item(0)->hasAttribute('hidden'));
        $this->assertStringContainsString('Paste its key', $this->text($row));

        // A copied plugin has no key.
        $row = $this->row('installedRow', ['plugin' => $this->installed($missing + ['type' => 'custom', 'format' => 'folder'])]);
        $this->assertStringContainsString('Copy its folder into app/Plugins', $this->text($row));
        $this->assertSame(0, $row->query('//form')->length);
    }

    public function test_the_bundles_box_never_sends_its_key_and_hides_without_a_use(): void
    {
        $box = $this->row('bundle', ['canUseBundleKey' => true]);
        $this->assertSame('Bought a bundle?', $this->text($box, '//h2'));
        // Without a name the browser never sends the bundle's key, with or without the script.
        $this->assertSame(0, $box->query('//input[@name]')->length);
        $this->assertSame('Install all', $this->text($box, '//*[@data-plugin-bundle-install]'));
        $this->assertSame(0, $box->query('//*[@data-plugin-bundle][@hidden]')->length);

        $this->assertSame(1, $this->row('bundle', ['canUseBundleKey' => false])->query('//*[@data-plugin-bundle][@hidden]')->length);
    }

    public function test_the_list_is_called_more_plugins_once_something_is_installed(): void
    {
        $listing = new MarketplacePlugin;
        $listing->identifier = 'acme_notes';
        $listing->name = 'Notes';

        foreach (['Install plugins' => false, 'More plugins' => true] as $title => $hasInstalled) {
            $this->assertSame($title, $this->text($this->row('available', [
                'available' => ['byHand' => [], 'store' => [$listing], 'unreadable' => [], 'storeReachable' => true],
                'hasInstalled' => $hasInstalled,
            ]), '//h2'));
        }
    }

    public function test_a_plugin_that_was_just_installed_looks_like_any_other_that_is_off(): void
    {
        $row = fn (array $plugin = [], array $data = []): \DOMXPath => $this->row('installedRow', ['plugin' => $this->installed($plugin + ['enabled' => false])] + $data);
        $isNew = ['neverTurnedOn' => true];

        foreach ([[], $isNew] as $plugin) {
            $this->assertSame(['Turn on'], $this->buttons($row($plugin)));
            // The button says it; the words are for screen readers.
            $this->assertStringContainsString('sr-only', $row($plugin)->query('//*[contains(@class, "plugin-state")]')->item(0)->getAttribute('class'));
        }
        $this->assertStringNotContainsString('sr-only', $row(['availableUpdate' => '1.6.0'])->query('//*[contains(@class, "plugin-state")]')->item(0)->getAttribute('class'));

        // "Turn on all" goes by these: installed and never on, and without a note about other people.
        $this->assertSame(1, $row($isNew)->query('//li[@data-plugin-installed][not(@data-plugin-note)]//button[@data-plugin-turn-on]')->length);
        $this->assertSame(0, $row()->query('//li[@data-plugin-installed]|//button[@data-plugin-turn-on]')->length);
        $note = $row($isNew + ['turnOnNote' => 'Others can do more.']);
        $this->assertSame(1, $note->query('//li[@data-plugin-note]')->length);
        $this->assertSame('Others can do more.', $this->text($note, '//*[contains(@class, "lt-accordion-subtitle")]'));

        // A reason doesn't hide the note, and trying again stays in place.
        $refused = $row($isNew + ['turnOnNote' => 'Others can do more.'], ['problem' => $this->problem()]);
        $this->assertSame(2, $refused->query('//*[contains(@class, "lt-accordion-subtitle")]')->length);
        $this->assertSame(1, $refused->query('//button[@data-plugin-turn-on][@hx-post]')->length);
    }

    public function test_a_plugin_that_can_be_installed_has_a_key_box_and_shows_what_went_wrong(): void
    {
        $listing = new MarketplacePlugin;
        $listing->identifier = 'acme_week';
        $listing->name = '<i>Week</i>';
        $listing->excerpt = 'A <script>alert(1)</script> plan.';
        $listing->startingPrice = '$0.00';
        $listing->imageUrl = 'https://store.example/week.png';

        $row = $this->row('availableRow', ['plugin' => $listing]);
        $form = $row->query('//form')->item(0);
        $this->assertSame(BASE_URL.'/hx/plugins/manage/install', $form->getAttribute('hx-post'));
        $this->assertSame('post', $form->getAttribute('method'), 'without htmx the key does not go in an address either');
        // Where the page asks how an install without an answer ended: by name, without the key.
        $this->assertSame(BASE_URL.'/hx/plugins/manage/installed?identifier=acme_week', $row->query('//li')->item(0)->getAttribute('data-plugin-ask'));
        $this->assertStringNotContainsString('Reload', $form->getAttribute('data-failed'));
        $this->assertSame('License key for <i>Week</i>', $row->query('//input[@name="license"]')->item(0)->getAttribute('aria-label'));
        $this->assertStringContainsString('Free. Get your key in the store.', $this->text($row));
        $this->assertSame(0, $row->query('//script|//i[text()="Week"]')->length);
        $this->assertSame(1, $row->query('//img[@src="https://store.example/week.png"]')->length);

        $row = $this->row('availableRow', ['plugin' => $listing, 'showPictures' => false, 'problem' => PluginProblem::fromTypedKey(['error' => 'x', 'reason' => 'license_key_not_found'], 4)]);
        $this->assertSame(0, $row->query('//img')->length);
        $this->assertStringContainsString(__('text.plugin_install_key_unknown'), $this->text($row, '//*[@role="alert"]'));
        $this->assertStringContainsString('Try again', $this->text($row, '//form'));
    }

    public function test_install_all_can_tell_which_plugin_no_bundle_includes(): void
    {
        $marked = function (string $identifier): int {
            $listing = new MarketplacePlugin;
            $listing->identifier = $identifier;
            $listing->name = 'Week';

            return $this->row('availableRow', ['plugin' => $listing, 'showPictures' => false])->query('//*[@data-plugin-never-in-bundles]')->length;
        };

        $this->assertSame([1, 0], [$marked('leantime_sponsorLeantime'), $marked('acme_week')]);
    }

    public function test_the_words_about_the_key_open_the_same_tip_as_the_question_mark(): void
    {
        $tip = $this->row('whereIsMyKey', []);
        $button = $tip->query('//button[@data-lt-info]')->item(0);

        $this->assertSame(1, $tip->query('//button')->length);
        $this->assertSame("Where's my key?", $button->getAttribute('aria-label'));
        $this->assertSame("Where's my key?", $this->text($tip, '//button/span[1]'));
        $this->assertStringContainsString('order email', $button->getAttribute('data-lt-info'));
    }

    public function test_a_copied_plugin_needs_no_key_and_one_that_does_not_fit_has_no_button(): void
    {
        $copied = $this->installed(['type' => 'custom', 'format' => 'folder', 'enabled' => false]);
        $row = $this->row('availableRow', ['plugin' => $copied]);
        $this->assertSame(0, $row->query('//input[@name="license"]')->length);
        $this->assertSame('Notes', $row->query('//input[@name="folder"]')->item(0)->getAttribute('value'));

        $row = $this->row('availableRow', ['plugin' => $this->installed(['compatible' => false, 'needsLeantime' => '3.19'])]);
        $this->assertSame(0, $row->query('//button')->length);
        $this->assertStringContainsString('Needs Leantime 3.19 or newer. You have 3.18.0.', $this->text($row));
    }

    public function test_every_action_needs_the_permission_to_manage_plugins(): void
    {
        $actions = array_filter(
            (new \ReflectionClass(Manage::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
            fn (\ReflectionMethod $method): bool => $method->getDeclaringClass()->getName() === Manage::class && ! in_array($method->getName(), ['init', '__construct'], true)
        );
        $this->assertCount(7, $actions);

        foreach ($actions as $action) {
            $permission = ($action->getAttributes(RequiresPermission::class)[0] ?? null)?->newInstance();
            $this->assertSame(PluginsPermissions::MANAGE, $permission?->permission, $action->getName());
            $this->assertTrue($permission->global);
        }
    }
}
