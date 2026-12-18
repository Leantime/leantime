<?php

namespace Leantime\Domain\Dashboard\Services;

use Illuminate\Database\ConnectionInterface;
use Leantime\Core\Db\Db as DbCore;

/**
 * The three things to do on a project's overview, in the order a project fits together: set a goal
 * (what you want to reach), add a milestone (a step toward it) and add a to-do (the work). Anyone can
 * finish all three alone. Each one ticks itself once the project has it; the list goes away when all
 * three are done, or when the person hides it.
 */
class ProjectStart
{
    /** UiState name: the person hid the list (for every project). */
    public const STATE_HIDDEN = 'projectStart.hidden';

    public function __construct(private ?ConnectionInterface $db = null) {}

    /**
     * Whether the project's old Project Checklist (the one this list replaces) was finished: then
     * the project is past getting going and the list stays away.
     *
     * @param  int|float|null  $percentDone  getProjectSetupChecklist()'s percent
     */
    public static function oldChecklistFinished(int|float|null $percentDone): bool
    {
        return $percentDone !== null && $percentDone >= 100;
    }

    /**
     * @return list<array{key: string, label: string, done: bool, href: string}>|null null when all three are done.
     */
    public static function steps(int $goals, int $milestones, int $todos): ?array
    {
        $steps = [
            ['key' => 'goal', 'label' => 'dashboard.start.goal', 'done' => $goals > 0, 'href' => BASE_URL.'/goalcanvas/dashboard'],
            ['key' => 'milestone', 'label' => 'dashboard.start.milestone', 'done' => $milestones > 0, 'href' => '#/tickets/editMilestone'],
            ['key' => 'todo', 'label' => 'dashboard.start.todo', 'done' => $todos > 0, 'href' => '#/tickets/newTicket'],
        ];

        foreach ($steps as $step) {
            if (! $step['done']) {
                return $steps;
            }
        }

        return null;
    }

    /**
     * The first step not done yet, or null.
     *
     * @param  list<array{key: string, done: bool}>|null  $steps
     */
    public static function next(?array $steps): ?string
    {
        foreach ($steps ?? [] as $step) {
            if (! $step['done']) {
                return $step['key'];
            }
        }

        return null;
    }

    /**
     * The steps for a project, counted from the database (done to-dos count too).
     *
     * @return list<array{key: string, label: string, done: bool, href: string}>|null
     */
    public function forProject(int $projectId): ?array
    {
        $db = $this->db ?? app(DbCore::class)->getConnection();

        $goals = $db->table('zp_canvas_items')
            ->join('zp_canvas', 'zp_canvas.id', '=', 'zp_canvas_items.canvasId')
            ->where('zp_canvas.type', 'goalcanvas')
            ->where('zp_canvas.projectId', $projectId)
            ->count();

        $milestones = $db->table('zp_tickets')
            ->where('projectId', $projectId)
            ->where('type', 'milestone')
            ->count();

        $todos = $db->table('zp_tickets')
            ->where('projectId', $projectId)
            ->whereNotIn('type', ['milestone', 'subtask'])
            ->count();

        return self::steps($goals, $milestones, $todos);
    }
}
