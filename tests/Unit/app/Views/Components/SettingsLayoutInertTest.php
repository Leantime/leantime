<?php

namespace Unit\app\Views\Components;

use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Unit\TestCase;

/**
 * Guard for the settings layout building blocks: they are opt-in, so nothing that doesn't ask for them may change.
 *
 * - Every section-tabs set in the app (project switcher, To-Do window and page, New To-Do window and page, Company
 *   settings, My Profile, Client, New project, Project settings) renders byte for byte what the same component
 *   renders with the `layout` prop and its class taken out, with the same props and tabs each page passes. The
 *   baseline is built from the current component file, so other changes to section tabs don't break this check;
 *   only the opt-in part is compared.
 * - Only the pages in MENU_LAYOUT_PAGES pass `layout=` to section tabs. A page that switches to the new layout
 *   has to change this test on purpose.
 * - ListItem and ButtonGroup without the new props render byte for byte what they rendered before.
 * - Every selector in settings-layout.css names one of the new classes, so the stylesheet can't reach existing markup.
 */
final class SettingsLayoutInertTest extends TestCase
{
    private const FIXTURES = __DIR__.'/fixtures/settings-layout-inert';

    /** Pages on the new layout. Each is only shown while Setting::usesNewSettingsLayout() is on. */
    private const MENU_LAYOUT_PAGES = ['app/Domain/Projects/Templates/partials/settings/page.blade.php'];

    /**
     * Isolated Blade stack (see SectionTabsTest): the app's view factory needs a database.
     *
     * @param  string|null  $overrides  A folder searched before app/Views/Templates for `global::` views.
     */
    private function render(string $template, array $data = [], ?string $overrides = null): string
    {
        $files = new Filesystem;
        $cache = sys_get_temp_dir().'/lt-settings-inert-blade-'.getmypid();
        $files->ensureDirectoryExists($cache);

        $compiler = new BladeCompiler($files, $cache);
        $compiler->anonymousComponentNamespace('global::components', 'global');

        $resolver = new EngineResolver;
        $resolver->register('blade', fn () => new CompilerEngine($compiler, $files));

        $finder = new FileViewFinder($files, [APP_ROOT.'/app/Views/Templates']);
        $finder->addNamespace('global', array_values(array_filter([$overrides, APP_ROOT.'/app/Views/Templates'])));

        $factory = new Factory($resolver, $finder, new Dispatcher);
        app()->instance(\Illuminate\Contracts\View\Factory::class, $factory);
        app()->instance('view', $factory);

        $file = $cache.'/snippet-'.md5($template).'.blade.php';
        $files->put($file, $template);

        return (string) $factory->file($file, $data)->render();
    }

    private static function tab(string $for, string $label, string $icon = '', string $extra = ''): string
    {
        return '<x-global::navigation.section-tabs.tab for="'.$for.'"'.($icon !== '' ? ' icon="'.$icon.'"' : '').$extra.'>'
            .$label.'</x-global::navigation.section-tabs.tab>';
    }

    /**
     * Each section-tabs set as its page renders it: the page's class, label and remember, its tabs, the plugin
     * hook's output where the page has one, and its panels.
     *
     * @return array<string, array{0: string, 1: string}> set name => [template file, Blade snippet]
     */
    public static function sectionTabSets(): array
    {
        $set = fn (string $attributes, string $tabs, array $panels) => '<x-global::navigation.section-tabs '.$attributes.'>'
            .'<x-slot:tabs>'.$tabs.'</x-slot:tabs>'
            .implode('', array_map(fn ($id) => '<div id="'.$id.'">'.$id.'</div>', $panels))
            .'</x-global::navigation.section-tabs>';

        return [
            'project-switcher' => ['app/Domain/Menu/Templates/partials/projectSelector.blade.php', $set(
                'class="projectSelectorTabs" label="All Projects" remember="local:currentMenuTab"',
                self::tab('myProjects', 'My Projects').self::tab('favorites', 'Favorites').self::tab('recentProjects', 'Recent').self::tab('allProjects', 'All Projects'),
                ['myProjects', 'favorites', 'recentProjects', 'allProjects'],
            )],
            'todo-window' => ['app/Domain/Tickets/Templates/showTicketModal.blade.php', $set(
                'class="ticketTabs" label="To-Do" remember="query:tab"',
                self::tab('ticketdetails', 'To-Do', 'fa-star').self::tab('files', 'Files (2)', 'fa-file').self::tab('timesheet', 'Time Tracking', 'fa-clock')
                    .self::tab('history', 'History', 'fa-clock-rotate-left').'<li><a href="#customfields">Custom fields</a></li>',
                ['ticketdetails', 'files', 'timesheet', 'history', 'customfields'],
            )],
            'todo-page' => ['app/Domain/Tickets/Templates/showTicket.blade.php', $set(
                'class="ticketTabs" label="To-Do" remember="query:tab"',
                self::tab('ticketdetails', 'To-Do', 'fa-star').self::tab('subtasks', 'Subtasks (3)', 'fa-list-check').self::tab('files', 'Files (2)', 'fa-file')
                    .self::tab('timesheet', 'Time Tracking', 'fa-clock', ' id="timesheetTab"').self::tab('history', 'History', 'fa-clock-rotate-left'),
                ['ticketdetails', 'subtasks', 'files', 'timesheet', 'history'],
            )],
            'new-todo-window' => ['app/Domain/Tickets/Templates/newTicketModal.blade.php', $set(
                'class="ticketTabs" label="To-Do" remember="query:tab"',
                self::tab('ticketdetails', 'To-Do', 'fa-star'),
                ['ticketdetails'],
            )],
            'new-todo-page' => ['app/Domain/Tickets/Templates/newTicket.blade.php', $set(
                'class="ticketTabs" label="To-Do" remember="query:tab"',
                self::tab('ticketdetails', 'To-Do', 'fa-star'),
                ['ticketdetails'],
            )],
            'company-settings' => ['app/Domain/Setting/Templates/editCompanySettings.blade.php', $set(
                'class="companyTabs" label="Company Settings" remember="hash"',
                self::tab('details', 'Details', 'fa-building').self::tab('apiKeys', 'API Keys', 'fa-solid fa-key')
                    .'<li><a href="#authsettings"><i class="fa fa-lock"></i> Authentication</a></li>',
                ['details', 'apiKeys', 'authsettings'],
            )],
            'my-profile' => ['app/Domain/Users/Templates/editOwn.blade.php', $set(
                'class="accountTabs" label="Account Settings" remember="hash"',
                self::tab('myProfile', 'My Profile').self::tab('security', 'Security').self::tab('settings', 'Settings').self::tab('notifications', 'Notifications')
                    .self::tab('webhooks', 'Webhooks').self::tab('theme', 'Theme').self::tab('background', 'Background')
                    .'<li><a href="#pluginTab">Plugin</a></li>'.self::tab('personalTokens', 'Personal Access Tokens', 'fa-solid fa-key'),
                ['myProfile', 'security', 'settings', 'notifications', 'webhooks', 'theme', 'background', 'pluginTab', 'personalTokens'],
            )],
            'client' => ['app/Domain/Clients/Templates/showClient.blade.php', $set(
                'class="clientTabs" label="Client Details" remember="hash"',
                self::tab('clientDetails', 'Client Details', 'fa-building').self::tab('comment', 'Discussion (1)', 'fa-comments').self::tab('files', 'Files (0)', 'fa-file'),
                ['clientDetails', 'comment', 'files'],
            )],
            'new-project' => ['app/Domain/Projects/Templates/newProject.blade.php', $set(
                'class="projectTabs" label="Project Details"',
                self::tab('projectdetails', 'Project Details', 'fa-leaf'),
                ['projectdetails'],
            )],
            'project-settings' => ['app/Domain/Projects/Templates/showProject.blade.php', $set(
                'class="projectTabs" label="Project Details" remember="hash"',
                self::tab('projectdetails', 'Project Details', 'fa-leaf').self::tab('team', 'Team', 'fa-group').self::tab('modules', 'Modules', 'fa-puzzle-piece')
                    .self::tab('integrations', 'Integrations', 'fa-asterisk').self::tab('todosettings', 'To-Do Statuses', 'fa-list-ul')
                    ."<li><a href='#aisettings'><span class='fa fa-robot'></span> AI Settings</a></li>",
                ['projectdetails', 'team', 'modules', 'integrations', 'todosettings', 'aisettings'],
            )],
        ];
    }

    /**
     * ListItem as pages use it today: every existing prop and slot, none of the new ones.
     *
     * @return array<string, string>
     */
    public static function listItems(): array
    {
        return [
            'list-item-title' => '<ul class="lt-list"><x-global::elements.list-item title="Spring menu &lt;launch&gt;" /></ul>',
            'list-item-icon-meta' => '<x-global::elements.list-item icon="fa-solid fa-briefcase" title="Kitchen">3 to-dos</x-global::elements.list-item>',
            'list-item-tones' => '<x-global::elements.list-item icon="fa fa-clock" tone="danger" title="Late" />'
                .'<x-global::elements.list-item icon="fa fa-bullseye" tone="warning" title="Goal" />'
                .'<x-global::elements.list-item icon="fa fa-check" tone="success" title="Done" />'
                .'<x-global::elements.list-item icon="fa fa-info" tone="info" title="Info" />'
                .'<x-global::elements.list-item icon="fa fa-star" tone="accent" title="Accent" />'
                .'<x-global::elements.list-item icon="fa fa-minus" tone="muted" title="Muted" />'
                .'<x-global::elements.list-item icon="fa fa-minus" tone="nonsense" title="Unknown tone" />',
            'list-item-link' => '<x-global::elements.list-item icon="fa-solid fa-list-check" title="Open me" href="/tickets/showTicket/1" linkClass="ticketModal" />',
            'list-item-div-attributes' => '<x-global::elements.list-item as="div" id="row-1" class="lt-import-subtask" data-id="7" hx-get="/x" title="Div row" />',
            'list-item-slots' => "<x-global::elements.list-item>\n"
                ."<x-slot:title><strong>Markup</strong> title</x-slot:title>\n"
                ."<x-slot:leading><img class=\"lt-avatar\" src=\"/a.png\" alt=\"\" /></x-slot:leading>\n"
                ."<x-slot:trailing><span class=\"lt-badge\">2</span><select name=\"role\"><option>Editor</option></select></x-slot:trailing>\n"
                ."Meta line\n"
                .'</x-global::elements.list-item>',
            'list-item-empty' => '<x-global::elements.list-item />',
        ];
    }

    /**
     * ButtonGroup as pages use it today (My Profile background, Reports chart metric, joined buttons).
     *
     * @return array<string, string>
     */
    public static function buttonGroups(): array
    {
        return [
            'button-group-segmented' => '<x-global::forms.button-group segmented label="Chart metric">'
                .'<x-global::forms.button inputType="button" class="active" aria-pressed="true">To-Dos</x-global::forms.button>'
                .'<x-global::forms.button inputType="button" aria-pressed="false">Hours</x-global::forms.button>'
                .'</x-global::forms.button-group>',
            'button-group-joined' => '<x-global::forms.button-group class="tw-mb-4" id="saveGroup">'
                .'<x-global::forms.button contentRole="primary">Save</x-global::forms.button>'
                .'<x-global::forms.button contentRole="primary" icon="fa fa-caret-down" ariaLabel="More" />'
                .'</x-global::forms.button-group>',
            'button-group-no-label' => '<x-global::forms.button-group segmented><button type="button" class="btn">A</button></x-global::forms.button-group>',
        ];
    }

    private function fixture(string $name): string
    {
        $path = self::FIXTURES.'/'.$name.'.html';
        $this->assertFileExists($path, 'Missing master snapshot '.$name.'.html');

        return (string) file_get_contents($path);
    }

    /**
     * The section-tabs component as it is now, minus the opt-in `layout` prop and the class it adds, in a folder
     * that render() searches first.
     */
    private function sectionTabsWithoutLayout(): string
    {
        $component = '/components/navigation/section-tabs.blade.php';
        $source = (string) file_get_contents(APP_ROOT.'/app/Views/Templates'.$component);

        $prop = "    'layout' => null,\n";
        $class = "@php\n    if (\$layout === 'menu') {\n        \$attributes = \$attributes->class(['lt-section-tabs--menu']);\n    }\n@endphp\n\n";
        $this->assertSame(1, substr_count($source, $prop), 'the layout prop is where this test expects it');
        $this->assertSame(1, substr_count($source, $class), 'the menu class is added where this test expects it');

        $dir = sys_get_temp_dir().'/lt-settings-inert-baseline-'.getmypid();
        (new Filesystem)->ensureDirectoryExists(dirname($dir.$component));
        file_put_contents($dir.$component, str_replace([$prop, $class], '', $source));

        return $dir;
    }

    public function test_every_section_tab_set_renders_exactly_as_without_the_layout_prop(): void
    {
        $baseline = $this->sectionTabsWithoutLayout();

        foreach (self::sectionTabSets() as $name => [$file, $snippet]) {
            $html = $this->render($snippet);
            $this->assertSame($this->render($snippet, [], $baseline), $html, $name.' ('.$file.') renders differently with the layout option in the component.');
            $this->assertStringNotContainsString('lt-section-tabs--menu', $html, $name);
            $this->assertStringNotContainsString('aria-orientation', $html, $name);
        }
    }

    public function test_only_the_pages_that_moved_use_the_menu_layout(): void
    {
        $setsFound = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(APP_ROOT.'/app/Domain', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            $relative = substr($file->getPathname(), strlen(APP_ROOT) + 1);
            if (in_array($relative, self::MENU_LAYOUT_PAGES, true)) {
                continue;
            }

            $this->assertStringNotContainsString('lt-section-tabs--menu', $source, $relative.' uses the menu layout.');

            preg_match_all('/<x-global::navigation\.section-tabs\s[^>]*>/s', $source, $openingTags);
            foreach ($openingTags[0] as $tag) {
                $setsFound[] = $relative;
                $this->assertDoesNotMatchRegularExpression('/\s:?layout=/', $tag, $relative.' passes layout to section tabs.');
            }
        }

        // The sets this guard pins. A new set (or one moved to another file) means updating sectionTabSets().
        $expected = array_values(array_unique(array_map(fn ($set) => $set[0], self::sectionTabSets())));
        sort($expected);
        $setsFound = array_values(array_unique($setsFound));
        sort($setsFound);
        $this->assertSame($expected, $setsFound);
    }

    public function test_list_item_without_the_new_props_renders_exactly_as_on_master(): void
    {
        foreach (self::listItems() as $name => $snippet) {
            $html = $this->render($snippet);
            $this->assertSame($this->fixture($name), $html, $name.' no longer renders as on master.');
            $this->assertDoesNotMatchRegularExpression('/lt-list-item--|lt-list-item-tile|lt-list-item-edge|aria-current/', $html, $name);
        }
    }

    public function test_button_group_without_a_name_renders_exactly_as_on_master(): void
    {
        foreach (self::buttonGroups() as $name => $snippet) {
            $html = $this->render($snippet);
            $this->assertSame($this->fixture($name), $html, $name.' no longer renders as on master.');
            $this->assertStringNotContainsString('radiogroup', $html, $name);
        }
    }

    /** Splits a selector list on its top-level commas (not the ones inside :is(…) / :not(…)). */
    private static function selectors(string $selectorList): array
    {
        $parts = [];
        $depth = 0;
        $current = '';
        foreach (str_split($selectorList) as $char) {
            $depth += $char === '(' ? 1 : ($char === ')' ? -1 : 0);
            if ($char === ',' && $depth === 0) {
                $parts[] = trim($current);
                $current = '';

                continue;
            }
            $current .= $char;
        }
        $parts[] = trim($current);

        return array_filter($parts, fn ($part) => $part !== '');
    }

    public function test_every_rule_in_the_settings_layout_stylesheet_is_scoped_to_a_new_class(): void
    {
        $css = (string) file_get_contents(APP_ROOT.'/public/assets/css/components/settings-layout.css');
        $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);

        // Selector lists: the text before each "{", skipping at-rules (@media).
        preg_match_all('/([^{};]+)\{/', $css, $matches);
        $scopes = '/lt-section-tabs--menu|lt-list-item--tile|lt-list-item--current|lt-list-item--edge|lt-btn-group--radio|lt-settings-section|lt-settings-row|lt-settings-page/';

        $checked = 0;
        foreach ($matches[1] as $selectorList) {
            $selectorList = trim($selectorList);
            if ($selectorList === '' || str_starts_with($selectorList, '@')) {
                continue;
            }
            foreach (self::selectors($selectorList) as $selector) {
                $this->assertMatchesRegularExpression($scopes, $selector, 'Selector "'.$selector.'" is not scoped to a new class.');
                $checked++;
            }
        }
        $this->assertGreaterThan(20, $checked);
    }
}
