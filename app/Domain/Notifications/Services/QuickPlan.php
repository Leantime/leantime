<?php

declare(strict_types=1);

namespace Leantime\Domain\Notifications\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Domains\BaseService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\UI\UiState;
use Leantime\Domain\Calendar\Permissions\CalendarPermissions;
use Leantime\Domain\Calendar\Services\Calendar;
use Leantime\Domain\Plugins\Services\Plugins;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Leantime\Domain\Tickets\Services\Planning;
use Leantime\Domain\Tickets\Services\Suggestions;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Support\WorkStart;
use Leantime\Domain\Users\Services\Users;

/**
 * "Set a quick plan for tomorrow?": a question in the bell near the end of the work day, and the
 * dialog it opens, where the signed-in person picks a few to-dos for the next day.
 *
 * The bell asks from an hour before the person's work day ends until midnight, when tomorrow is
 * Monday to Friday, they have a few open to-dos and nothing is planned for tomorrow yet. It never
 * opens by itself and sends nothing. "Not today" (and finishing the plan) closes it for the day.
 *
 * A pick is a normal plan ({@see Planning}): saved at once, and it never changes a due date.
 */
class QuickPlan extends BaseService
{
    /** With fewer open to-dos than this there is little to choose from, so the bell doesn't ask. */
    public const MIN_OPEN_TODOS = 3;

    /** The UiState that holds the day (YYYY-MM-DD) the person closed the question. */
    private const CLOSED_ON = 'quickPlan.closedOn';

    public function __construct(
        private readonly Suggestions $suggestions,
        private readonly Planning $planning,
        private readonly Tickets $tickets,
        private readonly Projects $projects,
        private readonly Users $users,
        private readonly Plugins $plugins,
        private readonly Calendar $calendar,
        private readonly ReminderSettings $settings,
        private readonly UiState $uiState,
        private readonly LanguageCore $language,
    ) {}

    /**
     * Whether the bell asks now. The to-dos are read last, only when everything else fits.
     */
    public function shouldAsk(): bool
    {
        $userId = (int) $this->currentUserId();
        $now = dtHelper()->userNow();

        if ($userId <= 0
            || ! $now->addDay()->isWeekday()
            || $this->uiState->get(self::CLOSED_ON) === $now->format('Y-m-d')
            || ! $this->nearEndOfWorkDay($userId, $now)
            || ! $this->settings->workspaceEnabled()
            || ! $this->settings->quickPlanOn($userId)) {
            return false;
        }

        $tomorrow = $this->suggestions->forTomorrow(1);

        return $tomorrow['openCount'] >= self::MIN_OPEN_TODOS
            && $tomorrow['planned'] === []
            && $tomorrow['suggestions'] !== [];
    }

    /**
     * What the dialog shows: tomorrow's to-dos, and the ones to pick from.
     *
     * @return array{date: string, day: string, planned: list<array{id: int, title: string, why: string, canClear: bool}>, suggestions: list<array{id: int, title: string, why: string}>, projects: array<int, array<string, mixed>>, plannerUrl: string|null, calendarUrl: string|null}
     */
    public function getPanel(): array
    {
        $tomorrow = $this->suggestions->forTomorrow();
        $day = CarbonImmutable::parse($tomorrow['day']);
        $hasPlanner = $this->plugins->isEnabled('MyWeek');

        return [
            'date' => $tomorrow['day'],
            'day' => WeeklyLines::dayName($this->language, $day->dayOfWeekIso, true).' '.$day->day,
            'planned' => array_map(fn (array $task): array => $this->row($task, $task['timeBoxed'] ? format($task['editFrom'])->time() : '')
                + ['canClear' => $task['canClear']], $tomorrow['planned']),
            'suggestions' => array_map(fn (array $task): array => $this->row($task, $this->reason($task)), $tomorrow['suggestions']),
            'projects' => $this->projectsForNewToDo(),
            // When tomorrow is a Monday, it's in the planner's next week.
            'plannerUrl' => $hasPlanner ? BASE_URL.'/my-week/show'.($day->isMonday() ? '?week=1' : '') : null,
            'calendarUrl' => ! $hasPlanner && $this->calendarShowsPlans() ? BASE_URL.'/calendar/showMyCalendar?date='.$tomorrow['day'] : null,
        ];
    }

    /** Whether the person's calendar shows the picks: they may open it and didn't turn planned days off. */
    private function calendarShowsPlans(): bool
    {
        return $this->can(CalendarPermissions::VIEW) && $this->calendar->getShowPlannedDays();
    }

    /**
     * Whether a day is still tomorrow. A dialog that stays open past midnight shows a day that no
     * longer is, and must not save to one the person didn't see.
     *
     * @param  string  $day  YYYY-MM-DD, as the page showed it.
     */
    public function isTomorrow(string $day): bool
    {
        return $day === $this->tomorrow();
    }

    /** Tomorrow in the signed-in person's timezone, as YYYY-MM-DD. */
    public function tomorrow(): string
    {
        return dtHelper()->userNow()->startOfDay()->addDay()->format('Y-m-d');
    }

    /**
     * Plans a to-do for tomorrow.
     *
     * @throws ValidationException When the to-do can't be planned, see {@see Planning::planTaskForDay()}.
     */
    public function add(int $taskId): void
    {
        $this->planning->planTaskForDay($taskId, $this->tomorrow());
    }

    /**
     * Takes a to-do off tomorrow. The to-do itself stays.
     *
     * @throws ValidationException When the plan can't be cleared, see {@see Planning::clearTaskPlan()}.
     */
    public function remove(int $taskId): void
    {
        $this->planning->clearTaskPlan($taskId);
    }

    /**
     * Creates a to-do for the signed-in person, planned for tomorrow.
     *
     * @throws AuthorizationException When they may not create to-dos in the project.
     * @throws ValidationException When there is no name, the project isn't one the dialog offers, or the to-do wasn't created.
     */
    public function addNew(string $headline, int $projectId): void
    {
        $headline = trim($headline);
        $projectIds = array_map(intval(...), array_column($this->projectsForNewToDo(), 'id'));
        if ($headline === '' || ! in_array($projectId, $projectIds, true)) {
            throw new ValidationException(['headline' => ['A to-do needs a name and a project.']]);
        }

        $created = $this->tickets->quickAddTicket([
            'headline' => $headline,
            'projectId' => $projectId,
            'editFrom' => WorkStart::startOfLocalDay($this->tomorrow(), dtHelper()->userNow()->getTimezone()->getName()),
        ]);
        if (! is_numeric($created) || (int) $created <= 0) {
            throw new ValidationException(['headline' => ["The to-do couldn't be added."]]);
        }
    }

    /**
     * Closes the question for the rest of the day.
     */
    public function closeForToday(): void
    {
        $this->uiState->set(self::CLOSED_ON, dtHelper()->userNow()->format('Y-m-d'));
    }

    /**
     * The open projects the signed-in person may add a to-do to.
     *
     * @return array<int, array<string, mixed>>
     */
    private function projectsForNewToDo(): array
    {
        $projects = $this->projects->todoProjects($this->projects->getProjectsAssignedToUser((int) $this->currentUserId(), 'open'));

        return $this->projects->whereAllowed($projects, TicketsPermissions::CREATE);
    }

    /**
     * From an hour before the work day ends until midnight. Someone whose work day ends after
     * midnight starts "tomorrow" in the middle of it, so they aren't asked.
     */
    private function nearEndOfWorkDay(int $userId, CarbonImmutable $now): bool
    {
        ['workStart' => $start, 'workEnd' => $end] = $this->users->getWorkHours($userId);
        $end = $end === 0 ? 24 : $end;

        return $end > $start && $now->hour >= $end - 1;
    }

    /**
     * @param  array<string, mixed>  $task
     * @return array{id: int, title: string, why: string}
     */
    private function row(array $task, string $detail): array
    {
        return [
            'id' => (int) $task['id'],
            'title' => (string) $task['headline'],
            'why' => implode(' · ', array_filter([$detail, (string) ($task['projectName'] ?? '')], fn (string $part): bool => $part !== '')),
        ];
    }

    /**
     * Why a to-do is suggested, in a few words; empty when it's simply open.
     *
     * @param  array<string, mixed>  $task
     */
    private function reason(array $task): string
    {
        return match ($task['reason']) {
            'other' => '',
            'due_soon' => sprintf($this->language->__('quickplan.reason_due_soon'), WeeklyLines::dayName($this->language, CarbonImmutable::parse($task['dueDay'])->dayOfWeekIso, true)),
            default => $this->language->__('quickplan.reason_'.$task['reason']),
        };
    }
}
