<?php

declare(strict_types=1);

namespace Leantime\Domain\Help\Services;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Core\Support\EntityRelationshipEnum;
use Leantime\Core\UI\UiState;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;

/**
 * Ticks for the help guide's page checklists: three things to do on a page, each ticked by what the
 * person actually did there.
 *
 * A page entry item names its check with 'check' => '<key>':
 *  - a core check below (one small query, only for the page being shown),
 *  - or any other key, which ticks when the person clicks the item (saved through
 *    Help.HelpGuide.tickItem). Plugins can also pass 'done' => bool or 'check' => callable.
 *
 * Checks about the person (My Work, the Project Hub, views they used) stay ticked once done (a
 * sticky UI state), so they cost nothing after that. Checks about a project (its to-dos,
 * milestones and goals) read the current project, so a new project starts with open items.
 */
class PageChecklist
{
    /** UI state prefix (+ check key): "1" once done (sticky checks and click ticks). */
    public const STATE_DONE = 'helpGuide.done.';

    /** My Work's checks are the Getting started steps (OnboardingProgress). */
    private const MY_WORK = ['mywork.todo' => 'todo', 'mywork.plan' => 'plan', 'mywork.timer' => 'timer'];

    /** Checks about the person: sticky once done. */
    private const STICKY = ['todos.views', 'projects.opened', 'projects.starred', 'projects.second'];

    /** Checks about the current project: read each time. */
    private const PROJECT = [
        'todos.exists', 'todos.moved',
        'milestones.exists', 'milestones.grouped',
        'goals.exists', 'goals.tracked', 'goals.linked',
        'overview.goal', 'overview.milestone', 'overview.todo',
    ];

    /** Checks about the whole workspace (Company settings): read each time. */
    private const WORKSPACE = ['company.name', 'company.logo', 'company.team'];

    /** The project overview's steps: each one's own check, also done once the old Project Checklist was finished. */
    private const OVERVIEW = ['overview.goal' => 'goals.exists', 'overview.milestone' => 'milestones.exists', 'overview.todo' => 'todos.exists'];

    /** @var array<int, bool> projectId => the old Project Checklist was finished (read once per request) */
    private array $oldChecklistDone = [];

    /** To-Do views other than the default Kanban: visiting one ticks "See them another way". */
    public const OTHER_TODO_VIEWS = ['tickets.showall', 'tickets.showlist'];

    /** The default New status, when a project's own status list can't be read. */
    private const NEW_STATUS = 3;

    public function __construct(
        private ?ConnectionInterface $db = null,
        private ?UiState $uiState = null,
        private ?OnboardingProgress $progress = null,
    ) {}

    /**
     * Whether a click or a visit can tick this key from the page: any key that is not a core
     * check computed from data.
     */
    public static function isClickTicked(string $check): bool
    {
        return preg_match('/^[a-z0-9._-]{1,64}$/', $check) === 1
            && ! isset(self::MY_WORK[$check])
            && ! in_array($check, self::PROJECT, true)
            && ! in_array($check, self::WORKSPACE, true)
            && ! in_array($check, ['projects.opened', 'projects.starred', 'projects.second'], true);
    }

    /**
     * Whether the item is done. Items without a check aren't checklist items: null.
     *
     * @param  array<string, mixed>  $item
     */
    public function itemDone(array $item, int $userId, ?int $projectId, string $route): ?bool
    {
        if (array_key_exists('done', $item) && is_bool($item['done'])) {
            return $item['done'];
        }

        $check = $item['check'] ?? null;
        if (is_callable($check) && ! is_string($check)) {
            try {
                return (bool) $check($userId, $projectId);
            } catch (\Throwable $e) {
                Log::error('Help guide: a plugin check failed: '.$e->getMessage());

                return false;
            }
        }

        if (! is_string($check) || $check === '') {
            return null;
        }

        return $this->isDone($check, $userId, $projectId, $route);
    }

    public function isDone(string $check, int $userId, ?int $projectId, string $route): bool
    {
        if (isset(self::MY_WORK[$check])) {
            return $this->progress()->stepDone(self::MY_WORK[$check], $userId);
        }

        if ($this->isSaved($check)) {
            return true;
        }

        if ($check === 'todos.views' && in_array(strtolower($route), self::OTHER_TODO_VIEWS, true)) {
            // Saved from the page (tickItem), since nothing is written while a page renders.
            return true;
        }

        try {
            if (in_array($check, self::PROJECT, true)) {
                return $projectId !== null && $projectId > 0 && $this->projectCheck($check, $projectId);
            }

            if (in_array($check, self::WORKSPACE, true)) {
                return $this->workspaceCheck($check, $userId);
            }

            if (in_array($check, self::STICKY, true)) {
                $done = $this->personCheck($check, $userId);
                if ($done) {
                    $this->ui()->set(self::STATE_DONE.$check, '1');
                }

                return $done;
            }
        } catch (\Throwable $e) {
            Log::error('Help guide: could not check "'.$check.'": '.$e->getMessage());
        }

        return false;
    }

    /**
     * Whether the item's tick is already saved for the person.
     */
    public function isSaved(string $check): bool
    {
        return $this->ui()->get(self::STATE_DONE.$check) === '1';
    }

    /**
     * Saves a click tick. Only keys that aren't computed from data can be ticked this way.
     */
    public function tick(string $check): bool
    {
        if (! self::isClickTicked($check)) {
            return false;
        }

        $this->ui()->set(self::STATE_DONE.$check, '1');

        return true;
    }

    /**
     * How many open to-dos My To-Dos shows the signed-in person, counting to 2 at most: the same
     * search as the widget, so the same rules for who, which projects and what counts as open.
     * Null when it can't be read.
     */
    public function openTodoCount(int $userId): ?int
    {
        try {
            $todos = app(TicketRepository::class)->getAllBySearchCriteria(
                searchCriteria: ['currentProject' => '', 'users' => (string) $userId, 'status' => 'not_done', 'excludeType' => 'milestone', 'sprint' => ''],
                sort: 'duedate',
                limit: 2,
                includeCounts: false
            );

            return is_array($todos) ? count($todos) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function projectCheck(string $check, int $projectId): bool
    {
        if (isset(self::OVERVIEW[$check])) {
            // The one small query first: the old checklist takes several.
            return $this->projectCheck(self::OVERVIEW[$check], $projectId) || $this->oldChecklistFinished($projectId);
        }

        $todos = fn (): ?Builder => $this->db()?->table('zp_tickets')
            ->where('projectId', $projectId)
            ->where(fn (Builder $q) => $q->whereNull('type')->orWhere('type', '<>', 'milestone'));
        $milestones = fn (): ?Builder => $this->db()?->table('zp_tickets')
            ->where('projectId', $projectId)
            ->where('type', 'milestone');
        $goals = fn (): ?Builder => $this->db()?->table('zp_canvas_items as item')
            ->join('zp_canvas as canvas', 'canvas.id', '=', 'item.canvasId')
            ->where('canvas.type', 'goalcanvas')
            ->where('canvas.projectId', $projectId)
            ->where('item.box', 'goal');

        return match ($check) {
            'todos.exists' => (bool) $todos()?->exists(),
            'todos.moved' => (bool) $todos()?->where(fn (Builder $q) => $q->whereNull('status')->orWhereNotIn('status', $this->newStatuses($projectId)))->exists(),
            'milestones.exists' => (bool) $milestones()?->exists(),
            'milestones.grouped' => (bool) $todos()?->where('milestoneid', '>', 0)->exists(),
            'goals.exists' => (bool) $goals()?->exists(),
            // A current value other than 0: a new goal stores 0.00, and its value history also has
            // creation and daily snapshots, so neither tells an entered 0 from an untouched goal. A
            // number column: PostgreSQL refuses to compare it with an empty string.
            'goals.tracked' => (bool) $goals()?->whereNotNull('item.currentValue')->where('item.currentValue', '<>', 0)->exists(),
            'goals.linked' => $this->goalNamesMilestone($goals(), $milestones()) || $this->goalTracksMilestone($projectId),
            default => false,
        };
    }

    /**
     * Whether the project's old Project Checklist (the one these steps replace) was finished. Then the
     * project is past getting going, and the project overview's steps count as done.
     */
    public static function oldChecklistComplete(int|float|null $percentDone): bool
    {
        return $percentDone !== null && $percentDone >= 100;
    }

    private function oldChecklistFinished(int $projectId): bool
    {
        if (! array_key_exists($projectId, $this->oldChecklistDone)) {
            try {
                $percent = app(ProjectService::class)->getProjectSetupChecklist($projectId)[1] ?? null;
            } catch (\Throwable) {
                $percent = null;
            }
            $this->oldChecklistDone[$projectId] = self::oldChecklistComplete($percent);
        }

        return $this->oldChecklistDone[$projectId];
    }

    /**
     * A goal that names one of the project's milestones in its older milestoneId column. The column
     * is text and can still hold a milestone that is gone, so the milestone has to be there.
     */
    private function goalNamesMilestone(?Builder $goals, ?Builder $milestones): bool
    {
        $ids = array_values(array_filter(array_map(intval(...), $goals?->whereNotNull('item.milestoneId')->distinct()->pluck('item.milestoneId')->all() ?? [])));

        return $ids !== [] && $milestones !== null && $milestones
            ->whereIn('id', $ids)
            ->where(fn (Builder $q) => $q->whereNull('status')->orWhere('status', '<>', -1))
            ->exists();
    }

    /**
     * A goal in the project tracked by one of the project's milestones: the link the goal dialog
     * makes (zp_entity_relationship, tracked_by), beside the older milestoneId column.
     */
    private function goalTracksMilestone(int $projectId): bool
    {
        try {
            return (bool) $this->db()?->table('zp_entity_relationship as link')
                ->join('zp_canvas_items as item', 'item.id', '=', 'link.entityA')
                ->join('zp_canvas as canvas', 'canvas.id', '=', 'item.canvasId')
                ->join('zp_tickets as milestone', 'milestone.id', '=', 'link.entityB')
                ->where('link.entityAType', 'GoalItem')
                ->where('link.entityBType', 'Ticket')
                ->where('link.relationship', EntityRelationshipEnum::TrackedBy->value)
                ->where('canvas.type', 'goalcanvas')
                ->where('canvas.projectId', $projectId)
                ->where('item.box', 'goal')
                ->where('milestone.type', 'milestone')
                ->where('milestone.projectId', $projectId)
                ->where('milestone.status', '<>', -1)
                ->exists();
        } catch (\Throwable $e) {
            Log::error('Help guide: could not read goal links: '.$e->getMessage());

            return false;
        }
    }

    /**
     * The project's "not started" statuses (statusType NEW), from its own status list. Projects can
     * rename or renumber statuses, so this reads the list instead of assuming New is 3.
     *
     * @return list<int>
     */
    private function newStatuses(int $projectId): array
    {
        try {
            $labels = app(TicketRepository::class)->getStateLabels($projectId);
        } catch (\Throwable $e) {
            Log::error('Help guide: could not read the status list: '.$e->getMessage());

            return [self::NEW_STATUS];
        }

        // None is fine: a project can turn its New status into another one.
        $ids = [];
        foreach ($labels as $id => $label) {
            if (is_array($label) && strtoupper((string) ($label['statusType'] ?? '')) === 'NEW') {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    private function workspaceCheck(string $check, int $userId): bool
    {
        $setting = fn (string $key) => $this->db()?->table('zp_settings')->where('key', $key)->value('value');

        return match ($check) {
            // A name of its own, not the default.
            'company.name' => ! in_array(trim((string) $setting('companysettings.sitename')), ['', 'Leantime'], true),
            'company.logo' => trim((string) $setting('companysettings.logoPath')) !== '',
            'company.team' => ($db = $this->db()) !== null && OnboardingProgress::teammates($db, $userId)->exists(),
            default => false,
        };
    }

    private function personCheck(string $check, int $userId): bool
    {
        $db = $this->db();
        if ($db === null) {
            return false;
        }

        return match ($check) {
            'projects.opened' => $db->table('zp_settings')->where('key', 'usersettings.'.$userId.'.lastProject')->exists(),
            'projects.starred' => $db->table('zp_reactions')
                ->where('userId', $userId)->where('module', 'project')->where('reaction', 'favorite')->exists(),
            // A person can be on a project's list twice, so count projects, not rows.
            'projects.second' => $db->table('zp_relationuserproject')->where('userId', $userId)->distinct()->count('projectId') >= 2,
            default => false,
        };
    }

    private function progress(): OnboardingProgress
    {
        return $this->progress ??= app(OnboardingProgress::class);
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
