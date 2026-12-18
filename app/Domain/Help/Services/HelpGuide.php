<?php

declare(strict_types=1);

namespace Leantime\Domain\Help\Services;

use Illuminate\Support\Facades\Log;
use Leantime\Core\Events\DispatchesEvents;
use Leantime\Core\UI\UiState;
use Leantime\Domain\Plugins\Services\Plugins;

/**
 * The help guide: one button in the bottom-right corner of every page.
 *
 * It holds two views:
 *  - This page: what the page is for, three things to do there as a checklist that ticks itself
 *    ({@see PageChecklist}), how it fits, and a tour that only starts from its button. On My Work
 *    the checklist is "Getting started" ({@see OnboardingProgress}); once its three are done, a
 *    new account sees "More to try" there instead.
 *  - Hello (My Work, new accounts): the top bar in four lines and the way into the checklist.
 *
 * On a new account's first visit to My Work only an arrow shows, on the + in My ToDos (it takes the
 * place of the old first-login pop-up); the guide waits closed. Once the first to-do is saved, the
 * guide opens by itself, once, on the next step. "Show me" on a step points the arrow at that
 * step's target on the page (or starts the page tour when the target isn't there).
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
 *              // 'check': a PageChecklist key, any other key (ticks on click), or a callable
 *              // fn (int $userId, ?int $projectId): bool; or pass 'done' => bool. Items without
 *              // either are plain rows. 'target': what "Show me" points at (a selector, or a list
 *              // tried in order); 'point': the words. A drag step adds 'source' (where the drag
 *              // starts): both get a ring, marked 1 and 2. 'empty' => ['target' => …, 'point' => …]
 *              // is where "Show me" points when there's nothing to drag yet. Without a target,
 *              // "Show me" starts the page tour.
 *          'fits' => 'myweek.guide.fits',
 *          'also' => [['title' => '…', 'text' => '…', 'icon' => 'fa-book', 'href' => '/wiki/show'], …], // optional, up to 4 tiles
 *          'tour' => ['stops' => [['title' => '…', 'text' => '…', 'attach' => [['selector' => '.css', 'on' => 'bottom']]]]],
 *      ];
 *    Params: route, userId.
 *
 *  - leantime.domain.help.services.helpguide.tours
 *    Payload: array<string, array{routes: list<string>, stops: list<array>, closing?: string}> tours by key.
 *    Add a tour for a plugin page without a page entry; the "Show me around" button of a route uses the
 *    page entry's tour first, then the first tour that lists the route. Params: route, userId.
 *
 *  - leantime.domain.help.services.helpguide.sections
 *    Payload: list of extra rows and tabs for the widget:
 *      ['type' => 'row', 'key' => 'leo', 'label' => 'Ask Leo', 'href' => '…', 'target' => '_blank']
 *      ['type' => 'row', 'key' => 'leo', 'label' => 'Ask Leo', 'event' => 'lt:copilot:open']
 *          (a click dispatches that CustomEvent on document, detail {key})
 *      ['type' => 'tab', 'key' => 'leo', 'label' => 'Leo', 'view' => 'copilot::partials.guideTab',
 *       'icon' => 'leo', 'wide' => true, 'hint' => 'Who Leo is, as hover text']
 *          (a tab next to Guide; 'icon' is 'leo' for Leo's head or a Font Awesome class, 'wide'
 *          widens the card while the tab shows, for a chat. The guide remembers the last tab and
 *          dispatches "lt:guide:view" on document, detail {view, open}, when the view changes.)
 *    Rows show with the quiet links on Hello. Params: route, userId.
 *
 * Plugin helper modals ("addHelperModal" on {@see Helper}) show as a row in This page.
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

    /** UI state: comma-separated page keys the person opened the guide on (no dot there any more). */
    public const STATE_SEEN = 'helpGuide.seen';

    public const VIEWS = ['hello', 'page'];

    /** UI state: "1" once the arrow on My ToDos' + was used or closed. It never shows again. */
    public const STATE_COACH = 'helpGuide.coach.addTodo';

    /**
     * UI state: "full" for accounts that start with the guide (Getting started, the first-to-do
     * flag, dots for pages not opened yet), "quiet" for accounts that existed before it (a plain
     * Guide button; everything is there once opened). Set once, on the first page load.
     */
    public const STATE_MODE = 'helpGuide.mode';

    /** The page the guide opens by itself on, once. */
    public const AUTO_OPEN_ROUTE = 'dashboard.home';

    /** How many seen page keys are kept. */
    private const MAX_SEEN = 100;

    public const DOCS_URL = 'https://docs.leantime.io/';

    public const APP_GUIDE_URL = 'https://docs.leantime.io/using-leantime/mobile-app/';

    public const COMMUNITY_URL = 'https://discord.gg/4zMzJtAq9z';

    /** Folder with the core page entries. */
    private string $pagesPath;

    public function __construct(
        private UiState $uiState,
        private ?OnboardingProgress $progress = null,
        private ?Helper $helper = null,
        ?string $pagesPath = null,
        private ?PageChecklist $checklist = null,
    ) {
        $this->pagesPath = $pagesPath ?? dirname(__DIR__).'/Guide';
    }

    /**
     * Whether the guide opens by itself on this page load: only on My Work, only for someone who
     * still has "Getting started" to do, and only once.
     */
    public static function shouldAutoOpen(string $route, bool $autoOpened, bool $hasGettingStarted): bool
    {
        return strtolower($route) === self::AUTO_OPEN_ROUTE
            && ! $autoOpened
            && $hasGettingStarted;
    }

    /**
     * Whether the arrow on My ToDos' + shows: My Work, someone who hasn't finished their first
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
     * Whether the button shows the dot: the page has an entry, the person never opened the guide
     * on it, and the guide is closed. One button, so one dot at most.
     *
     * @param  list<string>  $seen
     */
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

    public static function showDot(?string $pageKey, array $seen, bool $open): bool
    {
        return $pageKey !== null && ! $open && ! in_array($pageKey, $seen, true);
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

        return is_array($pages) ? array_filter($pages, 'is_array') : [];
    }

    /**
     * Tours by key: each page entry's tour (under the page key), then the "tours" filter.
     *
     * @param  array<string, array<string, mixed>>  $pages
     * @return array<string, array<string, mixed>>
     */
    public function tours(array $pages, string $route = '', int $userId = 0): array
    {
        $tours = [];
        foreach ($pages as $key => $page) {
            if (isset($page['tour']['stops']) && is_array($page['tour']['stops'])) {
                $tours[(string) $key] = $page['tour'] + ['routes' => $page['routes'] ?? []];
            }
        }

        $tours = self::dispatch_filter('tours', $tours, ['route' => $route, 'userId' => $userId], self::HOOK_CONTEXT);

        return is_array($tours) ? array_filter($tours, 'is_array') : [];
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
            $routes = array_map(fn ($r) => strtolower((string) $r), (array) ($page['routes'] ?? []));
            if (in_array($route, $routes, true)) {
                return $page + ['key' => (string) $key];
            }
        }

        return null;
    }

    /**
     * The tour for a route: the page entry's own tour first, then the first tour listing the route.
     *
     * @param  array<string, array<string, mixed>>  $tours
     * @return array{key: string, stops: list<array<string, mixed>>, closing: ?string}|null
     */
    public static function tourForRoute(array $tours, ?array $page, string $route): ?array
    {
        $key = null;
        if ($page !== null && isset($tours[$page['key']])) {
            $key = $page['key'];
        } else {
            $route = strtolower($route);
            foreach ($tours as $tourKey => $tour) {
                $routes = array_map(fn ($r) => strtolower((string) $r), (array) ($tour['routes'] ?? []));
                if (in_array($route, $routes, true)) {
                    $key = (string) $tourKey;
                    break;
                }
            }
        }

        if ($key === null || empty($tours[$key]['stops'])) {
            return null;
        }

        $stops = [];
        foreach ((array) $tours[$key]['stops'] as $stop) {
            if (! is_array($stop)) {
                continue;
            }
            $attach = [];
            foreach ((array) ($stop['attach'] ?? []) as $option) {
                if (is_array($option) && ! empty($option['selector'])) {
                    $attach[] = [
                        'selector' => (string) $option['selector'],
                        'on' => (string) ($option['on'] ?? 'bottom'),
                        'when' => isset($option['when']) ? (string) $option['when'] : null,
                    ];
                }
            }
            $stops[] = [
                'title' => self::text($stop['title'] ?? ''),
                'text' => self::text($stop['text'] ?? ''),
                'attach' => $attach,
            ];
        }

        return [
            'key' => $key,
            'stops' => $stops,
            'closing' => isset($tours[$key]['closing']) ? self::text($tours[$key]['closing']) : null,
        ];
    }

    /**
     * Extra rows and tabs from plugins, cleaned up.
     *
     * @return array{rows: list<array<string, string>>, tabs: list<array<string, string>>}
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
            $key = preg_replace('/[^a-z0-9_-]/i', '', (string) $section['key']);
            if ($key === '') {
                continue;
            }
            if (($section['type'] ?? 'row') === 'tab') {
                if (! empty($section['view']) && is_string($section['view'])) {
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
                'href' => isset($section['href']) ? (string) $section['href'] : '',
                'target' => isset($section['target']) ? (string) $section['target'] : '',
                'event' => isset($section['event']) ? preg_replace('/[^a-z0-9:._-]/i', '', (string) $section['event']) : '',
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
        $tour = self::tourForRoute($this->tours($pages, $route, $userId), $page, $route);
        $onMyWork = strtolower($route) === self::AUTO_OPEN_ROUTE;

        $storedMode = $this->uiState->get(self::STATE_MODE);
        $mode = self::modeFor(is_string($storedMode) ? $storedMode : null, $firstLoginPending);
        if ($storedMode !== $mode) {
            $this->uiState->set(self::STATE_MODE, $mode);
        }
        $quiet = $mode === 'quiet';

        // Quiet: no Getting started (ring, hello, extras), no first-to-do flag, no dots.
        $progress = null;
        if (! $quiet) {
            try {
                $progress = ($this->progress ?? app(OnboardingProgress::class))->forUser($userId);
            } catch (\Throwable $e) {
                Log::warning('Help guide: could not read Getting started: '.$e->getMessage());
            }
        }
        $gettingStarted = $progress === null ? null : $this->presentProgress($progress);

        $autoOpen = self::shouldAutoOpen(
            $route,
            $this->uiState->get(self::STATE_AUTO_OPENED) === '1',
            $progress !== null && $progress['stage'] === 'steps'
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
        // Opening by itself shows the checklist. Hello is for My Work and new accounts only.
        $seen = $this->seen();
        $pageHelpModal = $this->helper !== null && $this->helper->hasHelperModalForRoute($route);
        $projectId = is_numeric(session('currentProject')) ? (int) session('currentProject') : null;

        $pageIsNew = $page !== null && ! in_array($page['key'], $seen, true);
        $presentedPage = $page === null ? null : $this->presentPage(
            $page,
            $userId,
            $projectId,
            $route,
            $gettingStarted,
            fn () => $plannerEnabled ?? $this->plannerEnabled()
        );
        $sections = $this->sections($route, $userId);

        $view = $autoOpen ? 'page' : (string) $this->uiState->get(self::STATE_VIEW, 'page');
        if ($view === 'hello' && ($progress === null || ! $onMyWork)) {
            $view = 'page';
        }
        $view = self::viewFor(
            $view,
            array_map(fn (array $tab) => 'tab-'.$tab['key'], $sections['tabs']),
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
            'dot' => ! $quiet && self::showDot($page['key'] ?? null, $seen, $open),
            'pageIsNew' => $pageIsNew,
            // How it fits shows in full the first time the guide opens on a page, then as a link.
            'fitsOpen' => $pageIsNew,
            'page' => $presentedPage,
            'tour' => $tour,
            'pageHelpModal' => $pageHelpModal,
            'gettingStarted' => $gettingStarted,
            'sections' => $sections,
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
     * Remembers that the person opened the guide on this page, so its dot goes away.
     *
     * @api
     */
    public function markSeen(string $page): bool
    {
        $page = strtolower(trim($page));
        if ($page === '' || strlen($page) > 64 || preg_match('/^[a-z0-9._-]+$/', $page) !== 1) {
            return false;
        }

        $seen = $this->seen();
        if (! in_array($page, $seen, true)) {
            $seen[] = $page;
            $this->uiState->set(self::STATE_SEEN, implode(',', array_slice($seen, -self::MAX_SEEN)));
        }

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
     * Hides the project overview's "Get this project going" list, on every project.
     *
     * @api
     */
    public function hideProjectStart(): bool
    {
        $this->uiState->set(\Leantime\Domain\Dashboard\Services\ProjectStart::STATE_HIDDEN, '1');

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
    public function tickItem(string $check): bool
    {
        return ($this->checklist ?? app(PageChecklist::class))->tick($check);
    }

    /**
     * The arrow on My ToDos' + was used or closed: it never shows again, and the first login
     * counts as done (the arrow took the place of the first-login pop-up).
     *
     * @api
     */
    public function finishCoach(): bool
    {
        $this->uiState->set(self::STATE_COACH, '1');

        $userId = (int) session('userdata.id');
        if ($userId > 0) {
            try {
                app(\Leantime\Domain\Setting\Repositories\Setting::class)
                    ->saveSetting('user.'.$userId.'.firstLoginCompleted', true);
            } catch (\Throwable $e) {
                Log::warning('Help guide: could not save the first login: '.$e->getMessage());
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    public function seen(): array
    {
        $stored = (string) $this->uiState->get(self::STATE_SEEN, '');

        return $stored === '' ? [] : array_values(array_filter(explode(',', $stored), fn ($k) => $k !== ''));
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
    private function presentPage(array $page, int $userId, ?int $projectId, string $route, ?array $gettingStarted, callable $plannerEnabled): array
    {
        $checklist = $this->checklist ?? app(PageChecklist::class);

        $items = [];
        $autoTick = [];
        foreach (array_slice((array) ($page['items'] ?? []), 0, 3) as $item) {
            if (! is_array($item) || empty($item['title'])) {
                continue;
            }

            $withPlanner = (isset($item['text_planner']) || isset($item['href_planner']) || isset($item['point_planner'])) && $plannerEnabled();
            // One selector or a list tried in order; a drag step also names where it starts.
            [$targets, $targetPoints] = $this->targets($item['target'] ?? null, $projectId);
            $source = is_string($item['source'] ?? null) ? trim($item['source']) : '';
            $point = $withPlanner && isset($item['point_planner']) ? $item['point_planner'] : ($item['point'] ?? '');
            $text = $withPlanner && isset($item['text_planner']) ? $item['text_planner'] : ($item['text'] ?? '');
            $href = $withPlanner && isset($item['href_planner']) ? $item['href_planner'] : ($item['href'] ?? '');
            $href = is_string($href) && str_starts_with($href, '/') ? BASE_URL.$href : (string) $href;

            $done = $checklist->itemDone($item, $userId, $projectId, $route);

            // "Plan two to-dos" with one open to-do: ask for one more.
            if ($done === false && isset($item['text_one']) && $checklist->openTodoCount($userId) === 1) {
                $text = $item['text_one'];
            }

            // A drag step with nothing to drag yet points at the add button instead.
            $empty = is_array($item['empty'] ?? null) ? $item['empty'] : [];
            $emptyTarget = is_string($empty['target'] ?? null) ? trim($empty['target']) : '';
            $check = is_string($item['check'] ?? null) ? $item['check'] : '';
            $clickTicked = $done === false && $check !== '' && PageChecklist::isClickTicked($check);

            // A visit that ticks an item (another To-Dos view) is saved from the page.
            if ($done === true && $check === 'todos.views' && in_array(strtolower($route), PageChecklist::OTHER_TODO_VIEWS, true)) {
                $autoTick[] = $check;
            }

            $items[] = [
                'title' => self::text($item['title']),
                'text' => self::text($text),
                'href' => $href,
                'done' => $done,
                'tick' => $clickTicked ? $check : '',
                'target' => implode('||', $targets),
                // The words to use when that target is the one found ('' = the step's own).
                'targetPoints' => implode('||', $targetPoints),
                'source' => $source,
                'emptyTarget' => $emptyTarget,
                'emptyPoint' => $emptyTarget === '' ? '' : self::text($empty['point'] ?? ''),
                'point' => self::text($point) ?: self::text($item['title']),
                // Ticks on the page right away when a to-do is added (the data says so on the next load).
                'live' => in_array($check, ['mywork.todo', 'todos.exists'], true) ? 'todo-created' : '',
            ];
        }

        $checked = array_values(array_filter($items, fn ($i) => $i['done'] !== null));
        $doneCount = count(array_filter($checked, fn ($i) => $i['done'] === true));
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

        $also = [];
        foreach (array_slice((array) ($page['also'] ?? []), 0, 4) as $tile) {
            if (! is_array($tile) || empty($tile['title']) || empty($tile['href'])) {
                continue;
            }
            $tileHref = (string) $tile['href'];
            $also[] = [
                'title' => self::text($tile['title']),
                'text' => self::text($tile['text'] ?? ''),
                'icon' => preg_match('/^fa-[a-z0-9-]+$/', (string) ($tile['icon'] ?? '')) === 1 ? (string) $tile['icon'] : 'fa-circle',
                'href' => str_starts_with($tileHref, '/') ? BASE_URL.$tileHref : $tileHref,
            ];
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
            'also' => $also,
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
        $done = count(array_filter(OnboardingProgress::STEPS, fn ($key) => (bool) ($progress['steps'][$key] ?? false)));

        $extras = [];
        if ($progress['stage'] === 'extras') {
            $links = [
                'app' => [self::APP_GUIDE_URL, true, 'fa-mobile-screen'],
                'logicmodel' => [BASE_URL.'/logicmodelcanvas/showCanvas', false, 'fa-diagram-project'],
                'community' => [self::COMMUNITY_URL, true, 'fa-comments'],
                'docs' => [self::DOCS_URL, true, 'fa-book'],
            ];
            foreach (OnboardingProgress::EXTRAS as $key) {
                $extras[] = [
                    'key' => $key,
                    'label' => __('help.guide.extras.'.$key),
                    // "Read the docs" shows as a link under the list, without a line of its own.
                    'why' => $key === 'docs' ? '' : __('help.guide.extras.'.$key.'_why'),
                    'icon' => $links[$key][2],
                    'href' => $links[$key][0],
                    'external' => $links[$key][1],
                    'clickTicked' => in_array($key, OnboardingProgress::CLICK_TICKED, true),
                    'done' => (bool) ($progress['extras'][$key] ?? false),
                ];
            }
        }

        return [
            'stage' => $progress['stage'],
            'done' => $done,
            'total' => count(OnboardingProgress::STEPS),
            'extras' => $extras,
        ];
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
