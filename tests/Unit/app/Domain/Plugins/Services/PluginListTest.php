<?php

namespace Unit\app\Domain\Plugins\Services;

use Codeception\Test\Feature\Stub;
use Leantime\Core\Configuration\Environment;
use Leantime\Domain\Menu\Repositories\Menu;
use Leantime\Domain\Plugins\Exceptions\MarketplaceUnreachableException;
use Leantime\Domain\Plugins\Models\InstalledPlugin;
use Leantime\Domain\Plugins\Models\MarketplacePlugin;
use Leantime\Domain\Plugins\Services\PluginList;
use Leantime\Domain\Plugins\Services\Plugins;
use Leantime\Domain\Widgets\Services\Widgets;
use Unit\TestCase;

/**
 * What the two lists on Plugins > Manage hold, in plain text and by name.
 */
final class PluginListTest extends TestCase
{
    use Stub;

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }
    }

    private function installedPlugin(string $folder, string $name, string $identifier = '', string $format = 'phar', bool $enabled = true): InstalledPlugin
    {
        $plugin = new InstalledPlugin;
        $plugin->id = crc32($folder);
        $plugin->foldername = $folder;
        $plugin->name = $name;
        $plugin->description = '';
        $plugin->identifier = $identifier;
        $plugin->format = $format;
        $plugin->enabled = $enabled;

        return $plugin;
    }

    private function listing(string $identifier, string $name, array $categories = ['plugins']): MarketplacePlugin
    {
        $plugin = new MarketplacePlugin;
        $plugin->identifier = $identifier;
        $plugin->name = $name;
        $plugin->excerpt = 'One. Two.';
        $plugin->categories = $categories;

        return $plugin;
    }

    /**
     * @param  array<int, InstalledPlugin>  $installed
     * @param  array<int, InstalledPlugin>  $inFolder
     * @param  array<int, MarketplacePlugin>|null  $listed  Null: the marketplace can't be reached.
     */
    private function pluginList(array $installed = [], array $inFolder = [], ?array $listed = [], array $menuItems = [], array $widgets = [], bool $readOnly = false, array $neverTurnedOn = []): PluginList
    {
        return new PluginList(
            $this->make(Plugins::class, [
                'config' => $this->make(Environment::class, ['plugins' => '']),
                'isPluginFolderReadOnly' => $readOnly,
                'getAllPlugins' => $installed,
                'neverTurnedOn' => $neverTurnedOn,
                'discoverNewPlugins' => $inFolder,
                'unreadablePluginFolders' => [],
                'areFilesMissing' => fn (InstalledPlugin $plugin): bool => $plugin->foldername === 'Gone',
                'withDisplayNames' => fn (array $plugins): array => $plugins,
                // Not the plugins and the store's list that happen to be on this machine.
                'marketplaceIdentifier' => fn (InstalledPlugin $plugin): string => $plugin->getIdentifier(),
                'knownListings' => array_combine(array_map(fn ($plugin): string => strtolower($plugin->identifier), $listed ?? []), $listed ?? []),
                'getMarketplacePlugins' => function () use ($listed): array {
                    if ($listed === null) {
                        throw new MarketplaceUnreachableException;
                    }

                    // The marketplace lists a plugin under each of its categories.
                    $plugins = array_combine(array_map(fn ($plugin): string => strtolower($plugin->identifier), $listed), $listed);

                    return ['plugins' => ['plugins' => $plugins], 'focus' => ['plugins' => $plugins]];
                },
            ]),
            $this->make(Menu::class, ['listItems' => $menuItems]),
            $this->make(Widgets::class, ['availableWidgets' => $widgets]),
        );
    }

    /** @return array<int, string> */
    private function names(array $plugins): array
    {
        return array_map(fn ($plugin) => $plugin->name, $plugins);
    }

    public function test_only_what_is_not_installed_can_be_installed_and_bundles_are_left_out(): void
    {
        $available = $this->pluginList(
            installed: [$this->installedPlugin('Notes', 'Notes', 'acme_Notes')],
            listed: [$this->listing('acme_notes', 'Notes'), $this->listing('acme_week', 'Week &amp; day'), $this->listing('acme_all', 'Everything', ['plugins', 'bundles']), $this->listing('acme_boards', 'boards')],
        )->available();

        $this->assertSame(['boards', 'Week & day'], $this->names($available['store']));
        $this->assertSame('One.', $available['store'][0]->excerpt);
        $this->assertTrue($available['storeReachable']);
    }

    public function test_what_no_bundle_includes_comes_last(): void
    {
        $available = $this->pluginList(
            listed: [$this->listing('leantime_sponsorLeantime', 'Support Leantime'), $this->listing('acme_week', 'Week'), $this->listing('acme_boards', 'boards')],
        )->available();

        $this->assertSame(['boards', 'Week', 'Support Leantime'], $this->names($available['store']));
    }

    public function test_a_bundles_key_has_a_use_while_two_plugins_can_be_installed(): void
    {
        $listed = [$this->listing('acme_notes', 'Notes'), $this->listing('acme_week', 'Week'), $this->listing('acme_all', 'Everything', ['bundles'])];

        $this->assertTrue($this->pluginList(listed: $listed)->canUseBundleKey());
        $this->assertFalse($this->pluginList(installed: [$this->installedPlugin('Notes', 'Notes', 'acme_Notes')], listed: $listed)->canUseBundleKey());
        $this->assertTrue($this->pluginList(listed: [])->canUseBundleKey(), 'not known yet');
        $this->assertFalse($this->pluginList(listed: $listed, readOnly: true)->canUseBundleKey());
    }

    public function test_nothing_is_offered_where_plugins_are_read_only(): void
    {
        // Asked, this marketplace would say that it can't be reached.
        $available = $this->pluginList(inFolder: [$this->installedPlugin('Week', 'Week', format: 'folder')], listed: null, readOnly: true)->available();

        $this->assertSame(['byHand' => [], 'store' => [], 'unreadable' => [], 'storeReachable' => true], $available);
    }

    public function test_a_plugin_copied_in_by_hand_is_listed_once_and_needs_no_key(): void
    {
        $available = $this->pluginList(
            inFolder: [$this->installedPlugin('Week', 'Week', 'acme_week', 'folder'), $this->installedPlugin('Own', 'Own', 'me_own', 'folder')],
            listed: [$this->listing('acme_week', 'Week'), $this->listing('acme_notes', 'Notes')],
        )->available();

        $this->assertSame(['Own', 'Week'], $this->names($available['byHand']));
        $this->assertSame(['Notes'], $this->names($available['store']));
    }

    public function test_a_marketplace_archive_in_the_folder_asks_for_its_key_unless_the_marketplace_is_away(): void
    {
        $archive = fn (): array => [$this->installedPlugin('Notes', 'Notes', 'acme_notes', 'phar')];

        $available = $this->pluginList(inFolder: $archive(), listed: [$this->listing('acme_notes', 'Notes')])->available();
        $this->assertSame([], $available['byHand']);
        $this->assertSame(['Notes'], $this->names($available['store']));

        $available = $this->pluginList(inFolder: $archive(), listed: null)->available();
        $this->assertSame(['Notes'], $this->names($available['byHand']));
        $this->assertSame([], $available['store']);
        $this->assertFalse($available['storeReachable']);
    }

    public function test_the_place_comes_from_the_menu(): void
    {
        $places = [];
        $list = $this->pluginList(
            installed: [
                $this->installedPlugin('MyWeek', 'Week'), $this->installedPlugin('CustomRoles', 'Roles'), $this->installedPlugin('Boards', 'Boards'),
                $this->installedPlugin('Pomodoro', 'Pomodoro'), $this->installedPlugin('Repeat', 'Repeat'), $this->installedPlugin('Notes', 'Notes', enabled: false),
                $this->installedPlugin('Gone', 'Gone'),
            ],
            menuItems: [
                ['menu' => 'personal', 'group' => null, 'title' => 'Notes', 'href' => '/notes/showNotes', 'module' => 'notes'],
                ['menu' => 'personal', 'group' => null, 'title' => 'Weekly Planner', 'href' => '/my-week/show', 'module' => 'my-week'],
                ['menu' => 'company', 'group' => 'Administration', 'title' => 'Roles & Permissions', 'href' => '/custom-roles/show', 'module' => ''],
                ['menu' => 'personal', 'group' => null, 'title' => 'Gone', 'href' => '/gone/show', 'module' => 'gone'],
                ['menu' => 'default', 'group' => 'Make', 'title' => 'Boards', 'href' => '/boards/show', 'module' => 'boards'],
            ],
            widgets: ['pomodoro' => (object) ['widgetUrl' => BASE_URL.'/pomodoro/pomodoro/get'], 'todos' => (object) ['widgetUrl' => BASE_URL.'/widgets/myToDos/get']],
        );
        foreach ($list->installed() as $plugin) {
            $places[$plugin->foldername] = $plugin->place;
        }

        $this->assertSame(['path' => ['My Work', 'Weekly Planner'], 'url' => BASE_URL.'/my-week/show'], $places['MyWeek']);
        $this->assertSame(['path' => ['Company', 'Roles & Permissions'], 'url' => BASE_URL.'/custom-roles/show'], $places['CustomRoles']);
        $this->assertSame(['path' => ['Any project', 'Make', 'Boards'], 'url' => null], $places['Boards'], 'each project has its own, so there is no one address');
        $this->assertSame(['path' => ['My Work', 'Dashboard'], 'url' => BASE_URL.'/dashboard/home'], $places['Pomodoro']);
        $this->assertNull($places['Repeat']);
        $this->assertNull($places['Notes'], 'a plugin that is off has no place');
        $this->assertNull($places['Gone'], 'and one without its files does not run');
    }

    public function test_the_first_sentence_is_plain_text_and_keeps_numbers_whole(): void
    {
        foreach ([
            "Single sign-on with SAML 2.0 and more. It's also for phones." => 'Single sign-on with SAML 2.0 and more.',
            '<p class="x">Plan &amp; do.</p><p>More text</p>' => 'Plan & do.',
            'No full stop here' => 'No full stop here',
            '' => '',
            '<b>One</b><i>Two</i>' => 'One Two',
        ] as $html => $sentence) {
            $this->assertSame($sentence, MarketplacePlugin::firstSentence($html));
        }

        $this->assertLessThanOrEqual(201, mb_strlen(MarketplacePlugin::firstSentence(str_repeat('word ', 100))));
    }

    public function test_only_a_plugin_that_is_off_and_was_never_on_is_new(): void
    {
        $plugins = [];
        foreach (['On' => 7, 'New' => 8, 'Off' => 9] as $name => $id) {
            $plugins[$id] = $this->installedPlugin($name, $name, enabled: $name === 'On');
            $plugins[$id]->id = $id;
        }

        // What yesterday's version kept in the session says nothing any more.
        session(['pluginInstalled-9' => 'acme_off']);

        $new = array_filter($this->pluginList(installed: $plugins, neverTurnedOn: [7, 8])->installed(), fn (InstalledPlugin $plugin): bool => $plugin->neverTurnedOn);

        $this->assertSame(['New'], array_values($this->names($new)));
    }

    public function test_only_plugins_that_change_things_for_others_have_a_note(): void
    {
        $notes = fn (bool $enabled): array => array_map(fn ($plugin) => $plugin->turnOnNote, $this->pluginList(installed: [
            $this->installedPlugin('CalDAV', 'CalDAV', 'leantime_calDAV', enabled: $enabled),
            $this->installedPlugin('Notes', 'Notes', 'leantime_notes', enabled: $enabled),
        ])->installed());

        $this->assertSame([__('text.plugin_turn_on_opens_calendar'), null], $notes(false));
        $this->assertSame([null, null], $notes(true), 'it is on already');
    }
}
