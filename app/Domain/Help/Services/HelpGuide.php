<?php

declare(strict_types=1);

namespace Leantime\Domain\Help\Services;

use Illuminate\Support\Facades\Log;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Events\DispatchesEvents;
use Leantime\Core\Modules\ProjectModules;
use Leantime\Core\UI\UiState;
use Leantime\Domain\Plugins\Services\Plugins;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Setting\Services\Setting;
use Leantime\Domain\Users\Permissions\UsersPermissions;

/**
 * The help guide: one button in the bottom-right corner of every page.
 *
 * It holds:
 *  - This page: three things to do on the page as a checklist that ticks itself
 *    ({@see PageChecklist}) and how the page fits with the others. On My Work the checklist is
 *    "Getting started" ({@see OnboardingProgress}); once its three are done, a new account sees
 *    "More to try" there instead.
 *  - Tabs that plugins add next to it (the "sections" filter below).
 *
 * On a new account's first visit to My Work only an arrow shows, on the + in My To-Dos (it takes the
 * place of the old first-login pop-up); the guide waits closed. Once the first to-do is saved, the
 * guide opens by itself, once, on the next step. "Show me" on a step points the arrow at that
 * step's target on the page.
 *
 * Page entries are data: one file per page in app/Domain/Help/Guide/*.php, with language keys.
 * A small dot on the button marks a page with an entry the person has not opened the guide on yet.
 *
 * Plugin hooks (filters, add with EventDispatcher::add_filter_listener):
 *
 *  - leantime.domain.help.services.helpguide.pages
 *    Payload: array<string, array> page entries by key. Add or replace an entry:
 *      $pages['weekly-planner'] = [
 *          'key' => 'weekly-planner',
 *          'routes' => ['myweek.show'],               // FrontController routes, lower or camel case
 *          'title' => 'myweek.guide.title',           // language key or plain text
 *          'lead' => 'myweek.guide.lead',
 *          'items' => [['title' => '…', 'text' => '…', 'check' => '…', 'target' => '.css', 'point' => '…'], …], // up to 3
 *              // 'module': a project module id (e.g. 'goalcanvas'); the step is left out, and not
 *              // counted, while that module is switched off for the current project.
 *              // 'permission': a permission the step needs (e.g. 'tickets.create'); it is left out
 *              // the same way for people without it. Checked in the current project, like the
 *              // page's own buttons, or with 'anyProject' => true in any of the person's projects.
 *              // 'check': a PageChecklist key, any other key (ticks on click), or a callable
 *              // fn (int $userId, ?int $projectId): bool; or pass 'done' => bool. Items without
 *              // either are plain rows. 'target': what "Show me" points at (a selector, or a list
 *              // tried in order); 'point': the words. A drag step adds 'source' (where the drag
 *              // starts): both get a ring, marked 1 and 2. 'empty' => ['target' => …, 'point' => …]
 *              // is where "Show me" points when there's nothing to drag; its target can be a list too.
 *              // 'far' => ['target' => …, 'point' => …] is where it points when the start and the end
 *              // of the drag aren't on the screen together (a phone).
 *          'fits' => 'myweek.guide.fits',
 *      ];
 *    Params: route, userId.
 *
 *  - leantime.domain.help.services.helpguide.sections
 *    Payload: list of extra rows and tabs for the widget:
 *      ['type' => 'row', 'key' => 'leo', 'label' => 'Ask a question', 'href' => '…', 'target' => '_blank']
 *      ['type' => 'row', 'key' => 'leo', 'label' => 'Ask a question', 'event' => 'lt:myplugin:open']
 *          (a click dispatches that CustomEvent on document, detail {key})
 *      ['type' => 'tab', 'key' => 'leo', 'label' => 'Leo', 'view' => 'myplugin::partials.chatTab',
 *       'icon' => 'leo', 'wide' => true, 'hint' => 'Who Leo is, as hover text']
 *          (a tab next to Guide; 'icon' is 'leo' for Leo's head or a Font Awesome class, 'wide'
 *          widens the card while the tab shows, for a chat. 'key' is up to 40 letters, digits,
 *          "-" or "_"; a tab with a longer one is left out. The guide remembers the last tab and
 *          dispatches "lt:guide:view" on document, detail {view, open}, when the view changes.)
 *    Rows show with the links under the steps. Params: route, userId.
 *
 * All state is per user (Core UiState, "usersetting.{userId}.ui.{name}") and always belongs to the
 * signed-in user, so the JSON-RPC methods below only change the caller's own guide.
 */
class HelpGuide
{
    use DispatchesEvents;

    /** Event context of the filters above. */
    public const HOOK_CONTEXT = 'leantime.domain.help.services.helpguide';

    /** UI state: "1" while the guide is open. */
    public const STATE_OPEN = 'helpGuide.open';

    /** UI state: which view the guide shows (one of VIEWS). */
    public const STATE_VIEW = 'helpGuide.view';

    /** UI state: "1" once the guide opened (by itself or by the person). It then never opens by itself. */
    public const STATE_AUTO_OPENED = 'helpGuide.autoOpened';

    /** UI state prefix (+ page key): "1" once the person opened the guide on that page (no dot there any more). */
    public const STATE_SEEN = 'helpGuide.seen.';

    public const VIEWS = ['page'];

    /** UI state: "1" once the arrow on My To-Dos' + was used or closed. It never shows again. */
    public const STATE_COACH = 'helpGuide.coach.addTodo';

    /**
     * UI state: "full" for accounts that start with the guide (Getting started, the first-to-do
     * flag, dots for pages not opened yet), "quiet" for accounts that existed before it (a plain
     * Guide button; everything is there once opened). Set once, on the first page load.
     */
    public const STATE_MODE = 'helpGuide.mode';

    /** The page the guide opens by itself on, once. */
    public const AUTO_OPEN_ROUTE = 'dashboard.home';

    public const DOCS_URL = 'https://docs.leantime.io/';

    public const APP_GUIDE_URL = 'https://docs.leantime.io/using-leantime/mobile-app/';

    /** Folder with the core page entries. */
    private string $pagesPath;

    public function __construct(
        private UiState $uiState,
        private ?OnboardingProgress $progress = null,
        ?string $pagesPath = null,
        private ?PageChecklist $checklist = null,
        private ?ProjectModules $modules = null,
        private ?PermissionService $permissions = null,
        private ?Projects $projects = null,
    ) {
        $this->pagesPath = $pagesPath ?? dirname(__DIR__).'/Guide';
    }

    /** Off in Company Settings, or with LEAN_HELP_GUIDE_ENABLED = false in config/.env: nothing of it loads. */
    public static function enabled(): bool
    {
        return (bool) env('LEAN_HELP_GUIDE_ENABLED', true)
            && app(SettingRepository::class)->getSetting(Setting::SETTING_HELP_GUIDE) !== '0';
    }

    /**
     * Whether the guide opens by itself on this page load: only on My Work, only for someone who
     * still has "Getting started" to do, and only once.
     */
    public static function shouldAutoOpen(string $route, bool $autoOpened, bool $hasGettingStarted, bool $firstTodoDone = true): bool
    {
        // Only after the first to-do: closing the arrow without one doesn't bring the guide up instead.
        return strtolower($route) === self::AUTO_OPEN_ROUTE
            && ! $autoOpened
            && $hasGettingStarted
            && $firstTodoDone;
    }

    /**
     * Whether the arrow on My To-Dos' + shows: My Work, someone who hasn't finished their first
     * login (it replaces that pop-up), hasn't closed the arrow, and has no to-do of their own yet.
     */
    public static function showCoach(string $route, bool $firstLoginPending, bool $coachDone, bool $hasTodo): bool
    {
        return strtolower($route) === self::AUTO_OPEN_ROUTE
            && $firstLoginPending
            && ! $coachDone
            && ! $hasTodo;
    }

    /**
     * The guide's mode for this person: the stored one, else "full" while the first login is still
     * ahead (a new account or a new teammate) and "quiet" for an account that already finished it.
     */
    public static function modeFor(?string $stored, bool $firstLoginPending): string
    {
        if ($stored === 'full' || $stored === 'quiet') {
            return $stored;
        }

        return $firstLoginPending ? 'full' : 'quiet';
    }

    /** A plugin tab's view name: "tab-" and the tab's key. */
    public static function isTabView(string $view): bool
    {
        return preg_match('/^tab-[a-z0-9_-]{1,40}$/i', $view) === 1;
    }

    /**
     * The view the guide opens on. The page guide comes first while a new account still has steps
     * on this page; otherwise the view used last (a plugin tab only while that tab exists).
     *
     * @param  list<string>  $tabViews
     */
    public static function viewFor(string $stored, array $tabViews, bool $stepsLeftHere): string
    {
        if (self::isTabView($stored)) {
            return ! $stepsLeftHere && in_array($stored, $tabViews, true) ? $stored : 'page';
        }

        return $stored;
    }

    /**
     * Whether the button shows the dot: the page has an entry, the person never opened the guide
     * on it, and the guide is closed. One button, so one dot at most.
     */
    public static function showDot(bool $hasEntry, bool $seen, bool $open): bool
    {
        return $hasEntry && ! $seen && ! $open;
    }

    /**
     * Page entries by key: the core files, then the "pages" filter.
     *
     * @return array<string, array<string, mixed>>
     */
    public function pages(string $route = '', int $userId = 0): array
    {
        $pages = [];
        foreach (glob($this->pagesPath.'/*.php') ?: [] as $file) {
            $entry = require $file;
            if (is_array($entry) && isset($entry['key']) && is_string($entry['key'])) {
                $pages[$entry['key']] = $entry;
            }
        }

        $pages = self::dispatch_filter('pages', $pages, ['route' => $route, 'userId' => $userId], self::HOOK_CONTEXT);

        return is_array($pages) ? array_filter($pages, is_array(...)) : [];
    }

    /**
     * The entry for a route, or null.
     *
     * @param  array<string, array<string, mixed>>  $pages
     * @return array<string, mixed>|null
     */
    public static function pageForRoute(array $pages, string $route): ?array
    {
        $route = strtolower($route);
        foreach ($pages as $key => $page) {
            $routes = array_map(fn ($r): string => strtolower((string) $r), (array) ($page['routes'] ?? []));
            if (in_array($route, $routes, true)) {
                return $page + ['key' => (string) $key];
            }
        }

        return null;
    }

    /**
     * Extra rows and tabs from plugins, cleaned up.
     *
     * @return array{rows: list<array<string, string>>, tabs: list<array<string, string|bool>>}
     */
    public function sections(string $route = '', int $userId = 0): array
    {
        $sections = self::dispatch_filter('sections', [], ['route' => $route, 'userId' => $userId], self::HOOK_CONTEXT);

        $rows = [];
        $tabs = [];
        foreach (is_array($sections) ? $sections : [] as $section) {
            if (! is_array($section) || empty($section['key']) || empty($section['label'])) {
                continue;
            }
            $key = (string) preg_replace('/[^a-z0-9_-]/i', '', (string) $section['key']);
            if ($key === '') {
                continue;
            }
            if (($section['type'] ?? 'row') === 'tab') {
                if (! empty($section['view']) && is_string($section['view']) && self::isTabView('tab-'.$key)) {
                    $icon = isset($section['icon']) ? (string) $section['icon'] : '';
                    $tabs[] = [
                        'key' => $key,
                        'label' => self::text($section['label']),
                        'view' => $section['view'],
                        'icon' => $icon === 'leo' || preg_match('/^fa-[a-z0-9-]+$/', $icon) === 1 ? $icon : '',
                        'wide' => ! empty($section['wide']),
                        'hint' => isset($section['hint']) ? self::text($section['hint']) : '',
                    ];
                }

                continue;
            }
            $rows[] = [
                'key' => $key,
                'label' => self::text($section['label']),
                'href' => self::safeHref($section['href'] ?? ''),
                'target' => isset($section['target']) ? (string) $section['target'] : '',
                'event' => isset($section['event']) ? (string) preg_replace('/[^a-z0-9:._-]/i', '', (string) $section['event']) : '',
            ];
        }

        return ['rows' => $rows, 'tabs' => $tabs];
    }

    /**
     * Everything the widget shows on this page load.
     *
     * @return array<string, mixed>
     */
    public function forPage(int $userId, string $route, bool $firstLoginPending, ?bool $plannerEnabled = null): array
    {
        $pages = $this->pages($route, $userId);
        $page = self::pageForRoute($pages, $route);
        $leftOut = [];
        if ($page !== null) {
            [$page['items'], $leftOut] = $this->allowedItems($page);
        }
        $onMyWork = strtolower($route) === self::AUTO_OPEN_ROUTE;

        $storedMode = $this->uiState->get(self::STATE_MODE);
        $mode = self::modeFor(is_string($storedMode) ? $storedMode : null, $firstLoginPending);
        if ($storedMode !== $mode) {
            $this->uiState->set(self::STATE_MODE, $mode);
        }
        $quiet = $mode === 'quiet';

        // Quiet: no Getting started (ring, extras), no first-to-do flag, no dots. Only My Work shows
        // it, so the other pages don't look it up.
        $progress = null;
        if (! $quiet && $onMyWork) {
            try {
                $steps = array_values(array_filter(OnboardingProgress::STEPS, fn (string $step): bool => ! in_array('mywork.'.$step, $leftOut, true)));
                $progress = ($this->progress ?? app(OnboardingProgress::class))->forUser($userId, null, $this->canInvite(), $steps);
            } catch (\Throwable $e) {
                Log::error('Help guide: could not read Getting started: '.$e->getMessage());
            }
        }
        $gettingStarted = $progress === null ? null : $this->presentProgress($progress);

        $autoOpen = self::shouldAutoOpen(
            $route,
            $this->uiState->get(self::STATE_AUTO_OPENED) === '1',
            $progress !== null && $progress['stage'] === 'steps',
            (bool) ($progress['steps']['todo'] ?? false)
        );

        $coach = ! $quiet && self::showCoach(
            $route,
            $firstLoginPending,
            $this->uiState->get(self::STATE_COACH) === '1',
            (bool) ($progress['steps']['todo'] ?? true)
        );

        // One thing at a time: while the arrow shows, the guide waits closed and opens once the
        // first to-do is saved (helpGuide.js).
        $autoOpen = $autoOpen && ! $coach;

        $open = $autoOpen || (! $coach && $this->uiState->get(self::STATE_OPEN) === '1');
        $projectId = is_numeric(session('currentProject')) ? (int) session('currentProject') : null;

        $pageIsNew = $page !== null && ! $this->isSeen((string) $page['key']);
        $presentedPage = $page === null ? null : $this->presentPage(
            $page,
            $userId,
            $projectId,
            $route,
            $gettingStarted,
            fn (): bool => $plannerEnabled ?? $this->plannerEnabled(),
            fn (): bool => $this->canInvite()
        );
        $sections = $this->sections($route, $userId);
        // The phone app, as a link under the steps on My Work, until "More to try" has it or the
        // person uses it. Not a step: it isn't counted or ticked.
        if ($onMyWork && ($gettingStarted['stage'] ?? '') !== 'extras' && ! ($this->progress ?? app(OnboardingProgress::class))->knowsApp($userId)) {
            array_unshift($sections['rows'], ['key' => 'app', 'label' => __('help.guide.extras.app'), 'href' => self::APP_GUIDE_URL, 'target' => '_blank', 'event' => '']);
        }

        // Getting started on My Work is only its three steps: How it fits waits for "More to try".
        $gettingStartedHere = $onMyWork && ($gettingStarted['stage'] ?? '') === 'steps';
        if ($gettingStartedHere && $presentedPage !== null) {
            $presentedPage['fits'] = '';
        }

        $view = $autoOpen ? 'page' : (string) $this->uiState->get(self::STATE_VIEW, 'page');
        $view = self::viewFor(
            $view,
            array_map(fn (array $tab): string => 'tab-'.$tab['key'], $sections['tabs']),
            ! $quiet && ($presentedPage['mode'] ?? '') === 'checklist'
        );
        if (! in_array($view, self::VIEWS, true) && ! self::isTabView($view)) {
            $view = 'page';
        }

        return [
            'route' => $route,
            'onMyWork' => $onMyWork,
            'open' => $open,
            'autoOpen' => $autoOpen,
            'coach' => $coach,
            // Opens by itself once the first to-do is saved (only while it never opened before).
            'openAfterTodo' => $coach && $this->uiState->get(self::STATE_AUTO_OPENED) !== '1',
            'view' => $view,
            'mode' => $mode,
            'dot' => ! $quiet && self::showDot($page !== null, ! $pageIsNew, $open),
            'pageIsNew' => $pageIsNew,
            // How it fits shows in full the first time the guide opens on a page, then as a link.
            'fitsOpen' => $pageIsNew,
            'page' => $presentedPage,
            'gettingStarted' => $gettingStarted,
            'sections' => $sections,
            // The links under the steps (the app, plugins) wait for the first to-do.
            'rowsWait' => $gettingStartedHere && ! ($progress['steps']['todo'] ?? true),
        ];
    }

    /**
     * Saves whether the guide is open and which view it shows. Any save also means the guide never
     * opens by itself again.
     *
     * @api
     */
    public function saveState(bool $open, string $view = 'page'): bool
    {
        $this->uiState->set(self::STATE_OPEN, $open ? '1' : '0');
        if (in_array($view, self::VIEWS, true) || self::isTabView($view)) {
            $this->uiState->set(self::STATE_VIEW, $view);
        }
        $this->uiState->set(self::STATE_AUTO_OPENED, '1');

        return true;
    }

    /**
     * Remembers that the person opened the guide on this page, so its dot goes away. Only a page that
     * has an entry (core's or a plugin's), so the saved keys stay a short, known list.
     *
     * @param  string  $route  The page's route, for a plugin that adds its entry only there.
     *
     * @api
     */
    public function markSeen(string $page, string $route = ''): bool
    {
        $page = self::seenKey($page);
        $route = preg_match('/^[a-z0-9._-]{1,80}$/i', $route) === 1 ? $route : '';
        $declared = [];
        foreach ($this->pages($route, (int) session('userdata.id')) as $key => $entry) {
            $declared[] = self::seenKey((string) ($entry['key'] ?? $key));
        }
        if ($page === '' || ! in_array($page, $declared, true)) {
            return false;
        }

        // One state per page, so two tabs that save at the same time both count.
        $this->uiState->set(self::STATE_SEEN.$page, '1');

        return true;
    }

    /**
     * Hides "Getting started" for good. The rest of the guide stays.
     *
     * @api
     */
    public function hideGettingStarted(): bool
    {
        $this->uiState->set(OnboardingProgress::STATE_HIDDEN, '1');
        if ($this->uiState->get(self::STATE_VIEW) !== 'page') {
            $this->uiState->set(self::STATE_VIEW, 'page');
        }

        return true;
    }

    /**
     * Ticks an extra that ticks on click (phone app guide, community chat, docs).
     *
     * @api
     */
    public function tickExtra(string $extra): bool
    {
        if (! in_array($extra, OnboardingProgress::CLICK_TICKED, true)) {
            return false;
        }

        $this->uiState->set(OnboardingProgress::STATE_DONE.$extra, '1');

        return true;
    }

    /**
     * Ticks a checklist item that ticks on click, or on a visit (a To-Dos view other than Kanban).
     * Items computed from data can't be ticked this way.
     *
     * @api
     */
    public function tickItem(string $check, string $route = ''): bool
    {
        // Only a step that a page entry declares (so the saved keys stay a short, known list). The
        // page's route and the person go to the pages filter, as when the guide was drawn.
        $declared = [];
        $route = preg_match('/^[a-z0-9._-]{1,80}$/i', $route) === 1 ? $route : '';
        foreach ($this->pages($route, (int) session('userdata.id')) as $page) {
            foreach ((array) ($page['items'] ?? []) as $item) {
                if (is_array($item) && is_string($item['check'] ?? null)) {
                    $declared[] = $item['check'];
                }
            }
        }
        if (! in_array($check, $declared, true)) {
            return false;
        }

        return ($this->checklist ?? app(PageChecklist::class))->tick($check);
    }

    /**
     * A plugin row's link: a page in Leantime, an anchor, or a web address. Anything else (a
     * javascript: link, for one) becomes no link.
     */
    public static function safeHref(mixed $href): string
    {
        $href = trim((string) (is_scalar($href) ? $href : ''));
        if ($href === '' || preg_match('#^(/(?!/)|\#|https?://)#i', $href) === 1) {
            return $href;
        }

        return '';
    }

    /**
     * The arrow on My To-Dos' + was used or closed: it never shows again, and the first login
     * counts as done (the arrow took the place of the first-login pop-up).
     *
     * @api
     */
    public function finishCoach(): bool
    {
        $this->uiState->set(self::STATE_COACH, '1');

        $userId = (int) session('userdata.id');
        if ($userId <= 0) {
            return true;
        }

        try {
            return app(Helper::class)->markFirstLoginComplete($userId);
        } catch (\Throwable $e) {
            Log::error('Help guide: could not save the first login: '.$e->getMessage());

            return false;
        }
    }

    /**
     * A page's key as markSeen() saves it, so a plugin page with capitals in its key is found again.
     */
    private static function seenKey(string $page): string
    {
        return strtolower(trim($page));
    }

    /** Whether the person opened the guide on this page before. */
    private function isSeen(string $page): bool
    {
        return $this->uiState->get(self::STATE_SEEN.self::seenKey($page)) === '1';
    }

    /**
     * Language key or plain text: plugins may pass either.
     */
    public static function text(mixed $value): string
    {
        $value = is_string($value) ? trim($value) : '';
        if ($value === '') {
            return '';
        }

        // Language keys look like "help.guide.todos.title": no spaces, at least one dot.
        if (preg_match('/^[A-Za-z0-9_-]+(\.[A-Za-z0-9_-]+)+$/', $value) === 1) {
            return (string) __($value);
        }

        return $value;
    }

    /**
     * The page entry as the view shows it. Items with a check become a checklist: done items
     * crossed out, the first open one highlighted. When every item is done, or none has a check,
     * the items show as plain rows (nothing reads like a finished assignment). On My Work, once
     * Getting started is done, a new account sees "More to try" instead.
     *
     * @param  array<string, mixed>  $page
     * @param  array<string, mixed>|null  $gettingStarted
     * @return array<string, mixed>
     */
    private function presentPage(array $page, int $userId, ?int $projectId, string $route, ?array $gettingStarted, callable $plannerEnabled, ?callable $canInvite = null): array
    {
        $checklist = $this->checklist ?? app(PageChecklist::class);

        $items = [];
        $autoTick = [];
        foreach (array_slice((array) ($page['items'] ?? []), 0, 3) as $item) {
            if (! is_array($item) || empty($item['title'])) {
                continue;
            }

            // A step about a module that is switched off for this project: left out and not counted,
            // so it can't block the next step or the page's "done".
            if (is_string($item['module'] ?? null) && ! $this->moduleEnabled($item['module'], $projectId)) {
                continue;
            }

            $withPlanner = (isset($item['text_planner']) || isset($item['href_planner']) || isset($item['point_planner'])) && $plannerEnabled();
            // One selector or a list tried in order; a drag step also names where it starts.
            [$targets, $targetPoints] = $this->targets($item['target'] ?? null, $projectId);
            $source = is_string($item['source'] ?? null) ? trim($item['source']) : '';
            $point = $withPlanner && isset($item['point_planner']) ? $item['point_planner'] : ($item['point'] ?? '');
            $text = $withPlanner && isset($item['text_planner']) ? $item['text_planner'] : ($item['text'] ?? '');
            // People who were invited (they can't add users) start from what's assigned to them.
            $title = $item['title'];
            if (isset($item['title_invited']) && $canInvite !== null && ! $canInvite()) {
                $title = $item['title_invited'];
                $text = $item['text_invited'] ?? $text;
            }
            $href = $withPlanner && isset($item['href_planner']) ? $item['href_planner'] : ($item['href'] ?? '');
            $href = is_string($href) && str_starts_with($href, '/') ? BASE_URL.$href : (string) $href;

            $done = $checklist->itemDone($item, $userId, $projectId, $route);

            // "Plan two to-dos" with one open to-do: ask for one more.
            if ($done === false && isset($item['text_one']) && $checklist->openTodoCount($userId) === 1) {
                $text = $item['text_one'];
            }

            // A drag step with nothing to drag points somewhere else instead (the add button).
            $empty = is_array($item['empty'] ?? null) ? $item['empty'] : [];
            [$emptyTargets, $emptyPoints] = $this->targets($empty['target'] ?? null, $projectId);
            // A drag that doesn't fit on the screen (a phone) points at another way to do it.
            $far = is_array($item['far'] ?? null) ? $item['far'] : [];
            [$farTargets] = $this->targets($far['target'] ?? null, $projectId);
            $check = is_string($item['check'] ?? null) ? $item['check'] : '';
            $clickTicked = $done === false && $check !== '' && PageChecklist::isClickTicked($check);

            // A visit that ticks an item (another To-Dos view) is saved from the page, once.
            if ($done === true && $check === 'todos.views' && in_array(strtolower($route), PageChecklist::OTHER_TODO_VIEWS, true)
                && ! $checklist->isSaved($check)) {
                $autoTick[] = $check;
            }

            $items[] = [
                'title' => self::text($title),
                'text' => self::text($text),
                'href' => $href,
                'done' => $done,
                'tick' => $clickTicked ? $check : '',
                'target' => implode('||', $targets),
                // The words to use when that target is the one found ('' = the step's own).
                'targetPoints' => implode('||', $targetPoints),
                'source' => $source,
                'emptyTarget' => implode('||', $emptyTargets),
                'emptyPoint' => $emptyTargets === [] ? '' : self::text($empty['point'] ?? ''),
                'emptyPoints' => implode('||', $emptyPoints),
                'farTarget' => implode('||', $farTargets),
                'farPoint' => $farTargets === [] ? '' : self::text($far['point'] ?? ''),
                'point' => self::text($point) ?: self::text($item['title']),
                // Ticks on the page right away when a to-do is added (the data says so on the next load).
                'live' => in_array($check, ['mywork.todo', 'todos.exists', 'overview.todo'], true) ? 'todo-created' : '',
            ];
        }

        $checked = array_values(array_filter($items, fn (array $i): bool => $i['done'] !== null));
        $doneCount = count(array_filter($checked, fn (array $i): bool => $i['done'] === true));
        // checklist: something left to do; done: all three done (calm, no step); plain: no checks.
        $mode = count($checked) === 0 ? 'plain' : ($doneCount < count($checked) ? 'checklist' : 'done');

        $extras = [];
        if ((string) $page['key'] === 'my-work' && $gettingStarted !== null && $gettingStarted['stage'] === 'extras') {
            $mode = 'extras';
            $extras = $gettingStarted['extras'];
        }

        $next = null;
        if ($mode === 'checklist') {
            foreach ($items as $index => $item) {
                if ($item['done'] === false) {
                    $next = $index;
                    break;
                }
            }
        }

        return [
            'key' => (string) $page['key'],
            'title' => self::text($page['title'] ?? ''),
            'lead' => self::text($page['lead'] ?? ''),
            'items' => $items,
            'mode' => $mode,
            'next' => $next,
            'done' => $doneCount,
            'total' => count($checked),
            'extras' => $extras,
            'autoTick' => $autoTick,
            'fits' => self::text($page['fits'] ?? ''),
        ];
    }

    /**
     * A step's targets as selectors, each with its own words or ''. A target is a selector, or
     * ['selector' => …, 'point' => …]. "{inProgressStatus}" in a selector is the project's first
     * in-progress status that isn't Blocked; without one, that target is left out. "%s" in its
     * words is that status's name.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function targets(mixed $target, ?int $projectId): array
    {
        $selectors = [];
        $points = [];
        $options = is_array($target) && (! isset($target['selector'])) ? $target : [$target];
        foreach ($options as $option) {
            $selector = is_array($option) ? ($option['selector'] ?? '') : $option;
            $selector = is_string($selector) ? trim($selector) : '';
            if ($selector === '') {
                continue;
            }
            $point = is_array($option) ? self::text($option['point'] ?? '') : '';

            if (str_contains($selector, '{inProgressStatus}')) {
                $status = $this->inProgressStatus($projectId);
                if ($status === null) {
                    continue;
                }
                $selector = str_replace('{inProgressStatus}', (string) $status['id'], $selector);
                $point = str_contains($point, '%s') ? sprintf($point, $status['name']) : $point;
            }

            // "||" separates the options for the page.
            $selectors[] = str_replace('||', '', $selector);
            $points[] = str_replace('||', '', $point);
        }

        return [$selectors, $points];
    }

    /**
     * The project's first in-progress status (by board order) that isn't Blocked, or null.
     *
     * @return array{id: int, name: string}|null
     */
    private function inProgressStatus(?int $projectId): ?array
    {
        try {
            $labels = app(\Leantime\Domain\Tickets\Services\Tickets::class)->getStatusLabels($projectId);
        } catch (\Throwable) {
            return null;
        }

        $found = null;
        foreach ($labels as $id => $label) {
            if (! is_array($label) || ($label['statusType'] ?? '') !== 'INPROGRESS' || ($label['kanbanCol'] ?? true) === false) {
                continue;
            }
            if (($label['class'] ?? '') === 'label-important' || ($label['name'] ?? '') === 'status.blocked') {
                continue;
            }
            $sort = (int) ($label['sortKey'] ?? 0);
            if ($found === null || $sort < $found['sort']) {
                $found = ['id' => (int) $id, 'name' => self::text((string) ($label['name'] ?? '')), 'sort' => $sort];
            }
        }

        return $found === null ? null : ['id' => $found['id'], 'name' => $found['name']];
    }

    /**
     * Getting started for the ring, the count and "More to try".
     *
     * @param  array{stage: string, steps: array<string, bool>, extras: array<string, bool>}  $progress
     * @return array<string, mixed>
     */
    private function presentProgress(array $progress): array
    {
        $extras = [];
        if ($progress['stage'] === 'extras') {
            $links = [
                'app' => [self::APP_GUIDE_URL, true, 'fa-mobile-screen'],
                // Managers may invite people, but not open User Management.
                'team' => [$this->may(UsersPermissions::VIEW) ? BASE_URL.'/users/showAll' : '#/users/newUser', false, 'fa-user-plus'],
                'docs' => [self::DOCS_URL, true, 'fa-book'],
            ];
            foreach (array_keys($progress['extras']) as $key) {
                $extras[] = [
                    'key' => $key,
                    'label' => __('help.guide.extras.'.$key),
                    // "Read the docs" shows as a link under the list, without a line of its own.
                    'why' => $key === 'docs' ? '' : __('help.guide.extras.'.$key.'_why'),
                    'icon' => $links[$key][2],
                    'href' => $links[$key][0],
                    'external' => $links[$key][1],
                    'clickTicked' => in_array($key, OnboardingProgress::CLICK_TICKED, true),
                    'done' => $progress['extras'][$key],
                ];
            }
        }

        return [
            'stage' => $progress['stage'],
            'done' => count(array_filter($progress['steps'])),
            'total' => count($progress['steps']),
            'extras' => $extras,
        ];
    }

    /** Whether the person can add users, for "Invite a teammate" and the invited path. */
    private function canInvite(): bool
    {
        return $this->may(UsersPermissions::CREATE);
    }

    /**
     * A page's steps (up to three) without the ones the person has no permission for, and the checks
     * of the steps left out.
     *
     * @param  array<string, mixed>  $page
     * @return array{0: list<mixed>, 1: list<mixed>}
     */
    private function allowedItems(array $page): array
    {
        $allowed = [];
        $leftOut = [];
        foreach (array_slice((array) ($page['items'] ?? []), 0, 3) as $item) {
            if (is_string($item['permission'] ?? null) && ! $this->may($item['permission'], ! empty($item['anyProject']))) {
                $leftOut[] = $item['check'] ?? null;
            } else {
                $allowed[] = $item;
            }
        }

        return [$allowed, $leftOut];
    }

    /** Whether the person has the permission: in the current project (or company-wide), or in any of their projects. */
    private function may(string $permission, bool $inAnyProject = false): bool
    {
        try {
            if (! $inAnyProject) {
                return ($this->permissions ?? app(PermissionService::class))->currentUserCan($permission);
            }
            $projects = $this->projects ?? app(Projects::class);

            return $projects->whereAllowed($projects->todoProjects($projects->getProjectsAssignedToUser((int) session('userdata.id'))), $permission) !== [];
        } catch (\Throwable $e) {
            Log::error('Help guide: could not check a permission: '.$e->getMessage());

            return false;
        }
    }

    /** Whether a project module is on for the project (on when it can't be read). */
    private function moduleEnabled(string $moduleId, ?int $projectId): bool
    {
        try {
            return ($this->modules ?? app(ProjectModules::class))->isEnabled($moduleId, $projectId);
        } catch (\Throwable) {
            return true;
        }
    }

    private function plannerEnabled(): bool
    {
        try {
            return app(Plugins::class)->isEnabled('MyWeek');
        } catch (\Throwable) {
            return false;
        }
    }
}
