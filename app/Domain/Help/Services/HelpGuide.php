<?php

declare(strict_types=1);

namespace Leantime\Domain\Help\Services;

use Illuminate\Support\Facades\Log;
use Leantime\Core\Events\DispatchesEvents;
use Leantime\Core\UI\UiState;

/**
 * The help guide: one button in the bottom-right corner of every page.
 *
 * This part holds the page entries, the plugin hooks and the person's saved state. Nothing shows the
 * guide yet: the button, and what it shows on a page, come next.
 *
 * It holds:
 *  - This page: three things to do on the page as a checklist that ticks itself
 *    (PageChecklist) and how the page fits with the others. On My Work the checklist is
 *    "Getting started" (OnboardingProgress); once its three are done, a new account sees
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

    /** Folder with the core page entries. */
    private string $pagesPath;

    public function __construct(
        private UiState $uiState,
        ?string $pagesPath = null,
    ) {
        $this->pagesPath = $pagesPath ?? dirname(__DIR__).'/Guide';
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

        return is_array($pages) ? array_filter($pages, 'is_array') : [];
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
}
