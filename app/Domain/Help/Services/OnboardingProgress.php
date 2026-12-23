<?php

declare(strict_types=1);

namespace Leantime\Domain\Help\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Core\UI\UiState;

/**
 * The "Getting started" part of the help guide (HelpGuide): three first steps that tick
 * themselves, then a list of optional extras.
 *
 * Steps (same order as the onboarding emails):
 *  - todo:  the person has a to-do they created or are assigned (not a milestone, not one of the
 *           to-dos Leantime seeds into their first project).
 *  - plan:  two of their to-dos have a planned date (editFrom), which is what planning a to-do for a
 *           day sets (My Work calendar drag, the to-do's "Planned date").
 *  - timer: they have logged time (zp_timesheets) or a timer is running (zp_punch_clock).
 *
 * Extras, shown once all three steps are done:
 *  - app:        signed in from the phone app (a bearer token named by the app), or clicked the link.
 *  - team:       (people who can add users) someone else has an account here.
 *  - docs:       clicked the link.
 *
 * Who sees it: only people whose account was created in the last NEW_USER_DAYS days, so nobody
 * gets it after an upgrade. "Hide for good" hides it (the rest of the help guide stays).
 *
 * A step or extra that was done once stays done (a sticky UI state), so deleting a to-do or
 * stopping a short timer never un-ticks a step. All states are per-user rows written by UiState
 * (usersetting.{userId}.ui.{name}); the page writes click ticks and "Hide for good" through
 * Help.HelpGuide.tickExtra and Help.HelpGuide.hideGettingStarted.
 *
 * UiState reads and writes the signed-in user's states: pass that user's id.
 */
class OnboardingProgress
{
    public const NEW_USER_DAYS = 30;

    /** UI state: "1" when the person hid "Getting started" for good. */
    public const STATE_HIDDEN = 'gettingStarted.hidden';

    /** UI state prefix (+ step or extra key): "1" once done. Click-ticked extras write it from the page. */
    public const STATE_DONE = 'gettingStarted.done.';

    public const STEPS = ['todo', 'plan', 'timer'];

    public const EXTRAS = ['app', 'docs'];

    /** Extras for people who can add users (owners and admins): bring in a teammate. */
    public const TEAM_EXTRAS = ['app', 'team', 'docs'];

    /** Extras that tick when their link is clicked. */
    public const CLICK_TICKED = ['app', 'docs'];

    /** Bearer token names the phone app signs in with (password login, SSO). */
    public const MOBILE_TOKEN_NAMES = ['Leantime Mobile', 'mobile-sso'];

    /** Number of planned to-dos the "plan" step asks for. */
    public const PLANNED_TODOS = 2;

    /** Seeded to-dos are created right after their milestone; anything later is the person's own. */
    private const SEED_WINDOW_SECONDS = 120;

    private const TOKEN_OWNER_TYPE = 'Leantime\\Domain\\Auth\\Services\\Auth';

    private const ONBOARDING_PROJECT_SETTING = 'user.%d.onboardingProjectId';

    public function __construct(
        private ?ConnectionInterface $db = null,
        private ?UiState $uiState = null
    ) {}

    /**
     * What "Getting started" shows for this person, or null when it shows nothing.
     *
     * @param  list<string>  $only  The steps the person may do; without any, there's nothing to show.
     * @return array{stage: 'steps'|'extras', steps: array<string, bool>, extras: array<string, bool>}|null
     */
    public function forUser(int $userId, ?CarbonInterface $now = null, bool $canInvite = false, array $only = self::STEPS): ?array
    {
        if ($userId <= 0 || $only === [] || $this->ui()->get(self::STATE_HIDDEN) === '1') {
            return null;
        }

        if (! $this->isNewUser($userId, $now ?? CarbonImmutable::now('UTC'))) {
            return null;
        }

        $steps = [];
        foreach ($only as $key) {
            $steps[$key] = $this->sticky($key, fn (): bool => $this->checkStep($key, $userId));
        }

        if (in_array(false, $steps, true)) {
            return ['stage' => 'steps', 'steps' => $steps, 'extras' => []];
        }

        $extras = [];
        foreach ($canInvite ? self::TEAM_EXTRAS : self::EXTRAS as $key) {
            $extras[$key] = $this->sticky($key, fn (): bool => $this->checkExtra($key, $userId));
        }

        // Everything done: nothing left to show.
        if (! in_array(false, $extras, true)) {
            return null;
        }

        return ['stage' => 'extras', 'steps' => $steps, 'extras' => $extras];
    }

    /**
     * Whether one step is done, for anyone (My Work's checklist uses the steps for everyone; only
     * the "More to try" extras and the ring are for new accounts). Sticky like the rest.
     */
    public function stepDone(string $key, int $userId): bool
    {
        if ($userId <= 0 || ! in_array($key, self::STEPS, true)) {
            return false;
        }

        return $this->sticky($key, fn (): bool => $this->checkStep($key, $userId));
    }

    /** Whether the person signed in from the phone app, or opened its guide from "More to try". Sticky like the rest. */
    public function knowsApp(int $userId): bool
    {
        return $userId > 0 && $this->sticky('app', fn (): bool => $this->hasSignedInFromApp($userId));
    }

    /**
     * Whether the account was created in the last NEW_USER_DAYS days. Accounts without a
     * created date (made before Leantime stored one) count as existing users.
     */
    public function isNewUser(int $userId, CarbonInterface $now): bool
    {
        try {
            $createdOn = $this->db()?->table('zp_user')->where('id', $userId)->value('createdOn');
        } catch (\Throwable $e) {
            Log::error('Getting started: could not read the user: '.$e->getMessage());

            return false;
        }

        if (! is_string($createdOn) || $createdOn === '' || str_starts_with($createdOn, '0000')) {
            return false;
        }

        try {
            $created = CarbonImmutable::parse($createdOn, 'UTC');
        } catch (\Throwable) {
            return false;
        }

        return $created->greaterThanOrEqualTo($now->copy()->subDays(self::NEW_USER_DAYS))
            && $created->lessThanOrEqualTo($now->copy()->addDay());
    }

    private function sticky(string $key, callable $check): bool
    {
        if ($this->ui()->get(self::STATE_DONE.$key) === '1') {
            return true;
        }

        try {
            $done = (bool) $check();
            if ($done) {
                $this->ui()->set(self::STATE_DONE.$key, '1');
            }

            return $done;
        } catch (\Throwable $e) {
            Log::error('Getting started: could not check "'.$key.'": '.$e->getMessage());

            return false;
        }
    }

    private function checkStep(string $key, int $userId): bool
    {
        return match ($key) {
            'todo' => $this->hasOwnTodo($userId),
            'plan' => $this->plannedTodoCount($userId) >= self::PLANNED_TODOS,
            'timer' => $this->hasUsedTimer($userId),
            default => false,
        };
    }

    private function checkExtra(string $key, int $userId): bool
    {
        return match ($key) {
            'app' => $this->hasSignedInFromApp($userId),
            'team' => $this->hasTeammate($userId),
            // Click-ticked only: the page saves the done state.
            default => false,
        };
    }

    private function hasTeammate(int $userId): bool
    {
        $db = $this->db();

        return $db !== null && self::teammates($db, $userId)->exists();
    }

    /**
     * The other people with an account here (active or invited). An API key has a row in the user
     * table too (source "api"), but isn't a person.
     */
    public static function teammates(ConnectionInterface $db, int $userId): Builder
    {
        return $db->table('zp_user')
            ->where('id', '<>', $userId)
            ->where(fn (Builder $q) => $q->whereNull('status')->orWhereIn('status', ['a', 'A', 'i', 'I']))
            ->where(fn (Builder $q) => $q->whereNull('source')->orWhere('source', '<>', 'api'));
    }

    /**
     * Up to $limit of the person's own to-dos (any type but milestone): the ones assigned to them,
     * then the ones they created in the projects they're on. Two small queries instead of one with
     * "assigned or created", which no index covers, so it read the whole table on a big install. The
     * second one only runs when the first doesn't find enough.
     *
     * @param  callable(Builder): mixed  $only  Narrows both queries down.
     * @return list<int>
     */
    private function ownTodos(int $userId, int $limit, callable $only): array
    {
        $db = $this->db();
        $ids = [];
        $mine = [
            fn (Builder $q) => $q->where('editorId', (string) $userId),
            fn (Builder $q) => $q->where('userId', $userId)->whereIn(
                'projectId',
                fn (Builder $p) => $p->select('projectId')->from('zp_relationuserproject')->where('userId', $userId)
            ),
        ];

        foreach ($db === null ? [] : $mine as $isMine) {
            $query = $db->table('zp_tickets')->where(fn (Builder $q) => $q->whereNull('type')->orWhere('type', '<>', 'milestone'));
            $isMine($query);
            $only($query);
            foreach ($query->limit($limit)->pluck('id') as $id) {
                $ids[(int) $id] = (int) $id;
            }
            if (count($ids) >= $limit) {
                break;
            }
        }

        return array_values($ids);
    }

    private function hasOwnTodo(int $userId): bool
    {
        // Nothing at all: no need to look for seeded to-dos.
        if ($this->ownTodos($userId, 1, fn (Builder $q): Builder => $q) === []) {
            return false;
        }

        // Leave out the to-dos Leantime seeds under the "Getting Started" milestone of the
        // person's first project: they were not added by the person.
        $seed = $this->seedMilestone($userId);

        return $seed === null || $this->ownTodos($userId, 1, fn (Builder $q) => $q->where(fn (Builder $q) => $q
            ->whereNull('milestoneid')
            ->orWhere('milestoneid', '<>', $seed['id'])
            ->orWhere('date', '>', $seed['cutoff']))) !== [];
    }

    /**
     * The milestone seeded into the person's onboarding project, with the time after which a
     * to-do under it is the person's own.
     *
     * @return array{id: int, cutoff: string}|null
     */
    private function seedMilestone(int $userId): ?array
    {
        $db = $this->db();
        $projectId = $db?->table('zp_settings')
            ->where('key', sprintf(self::ONBOARDING_PROJECT_SETTING, $userId))
            ->value('value');

        if (! is_numeric($projectId) || (int) $projectId <= 0) {
            return null;
        }

        // Only the milestone Leantime itself seeded ("🚀 Getting Started" in any language): a
        // starter project made since #4272 has none, and a person's own first milestone isn't one.
        $milestone = $db->table('zp_tickets')
            ->where('projectId', (int) $projectId)
            ->where('type', 'milestone')
            ->where('headline', 'like', '🚀 %')
            ->orderBy('id')
            ->first(['id', 'date']);

        if ($milestone === null || ! is_string($milestone->date) || str_starts_with($milestone->date, '0000')) {
            return null;
        }

        try {
            $cutoff = CarbonImmutable::parse($milestone->date, 'UTC')->addSeconds(self::SEED_WINDOW_SECONDS);
        } catch (\Throwable) {
            return null;
        }

        return ['id' => (int) $milestone->id, 'cutoff' => $cutoff->format('Y-m-d H:i:s')];
    }

    private function plannedTodoCount(int $userId): int
    {
        // An unset Work Start is stored as NULL, a zero date or the Unix epoch.
        return count($this->ownTodos($userId, self::PLANNED_TODOS, fn (Builder $q) => $q
            ->whereNotNull('editFrom')
            ->where('editFrom', '>', '1971-01-01 00:00:00')));
    }

    private function hasUsedTimer(int $userId): bool
    {
        $db = $this->db();
        if ($db === null) {
            return false;
        }

        return $db->table('zp_punch_clock')->where('userId', $userId)->exists()
            || $db->table('zp_timesheets')->where('userId', $userId)->exists();
    }

    private function hasSignedInFromApp(int $userId): bool
    {
        return (bool) $this->db()?->table('zp_access_tokens')
            ->where('tokenable_type', self::TOKEN_OWNER_TYPE)
            ->where('tokenable_id', $userId)
            ->where(fn (Builder $q) => $q
                ->whereIn('name', self::MOBILE_TOKEN_NAMES)
                ->orWhereNotNull('push_token'))
            ->exists();
    }

    private function ui(): UiState
    {
        return $this->uiState ??= app(UiState::class);
    }

    private function db(): ?ConnectionInterface
    {
        if ($this->db !== null) {
            return $this->db;
        }

        try {
            return $this->db = app(DbCore::class)->getConnection();
        } catch (\Throwable) {
            return null;
        }
    }
}
