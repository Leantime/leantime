<?php

declare(strict_types=1);

namespace Leantime\Domain\Tickets\Services;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidArgumentException as CarbonInvalidArgument;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Domains\BaseService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Modules\ProjectModules;
use Leantime\Domain\Comments\Permissions\CommentsPermissions;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Leantime\Domain\Tickets\Repositories\TicketHistory;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Timesheets\Permissions\TimesheetsPermissions;
use Leantime\Domain\Timesheets\Services\Timesheets as TimesheetService;

/**
 * Everything a project's standup or weekly summary needs, in one read.
 *
 * - Done: to-dos whose last status change within the period moved them into a Done status, or that
 *   were added in one (from the status history, so a to-do finished earlier and only edited in the
 *   period doesn't count, and one reopened later in the period doesn't either), with who closed it.
 * - Open: to-dos in an in-progress status (Blocked, In Progress, Waiting for Approval by default),
 *   grouped by status name, with the assignee, the hours logged on each and its latest comment.
 * - Coming up and overdue: open to-dos due within the next 7 days, and those past due.
 * - Milestones that aren't done, with progress and dates.
 * - Project updates posted within the period.
 * - Time logged per person on the days of the period. Everyone's time needs timesheets.manage;
 *   without it the person sees only their own.
 *
 * Comments and project updates need comments.view in the project; without it the latest comments
 * are null and the project updates are empty.
 *
 * Days and dates are read in the signed-in person's timezone.
 */
class Standup extends BaseService
{
    /** "Coming up" covers to-dos due within this many days from the end of the period. */
    public const UPCOMING_DAYS = 7;

    /** The longest period one call covers, in days. */
    public const MAX_PERIOD_DAYS = 92;

    /** Comment and update texts are cut to this many characters. */
    public const EXCERPT_LENGTH = 400;

    public function __construct(
        private readonly TicketRepository $ticketRepository,
        private readonly TicketHistory $ticketHistory,
        private readonly CommentRepository $comments,
        private readonly TimesheetService $timesheets,
        private readonly ProjectService $projects,
        private ProjectModules $projectModules,
    ) {}

    /**
     * The standup of one project for a period.
     *
     * @param  int  $projectId  The project.
     * @param  string|null  $since  Start of the period, ISO 8601 in the person's timezone. Default:
     *                              the start of the previous working day.
     * @param  string|null  $until  End of the period, ISO 8601 in the person's timezone. Default: now.
     * @return array<string, mixed> Keys: project, period, done, open, comingUp, overdue, milestones,
     *                              projectUpdates, time. See the class description.
     *
     * @throws ValidationException When a date can't be read, or the period is reversed or too long.
     * @throws AuthorizationException When the person may not view the project's to-dos.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getStandup(int $projectId, ?string $since = null, ?string $until = null): array
    {
        if ($projectId <= 0) {
            throw new ValidationException(['projectId' => ['projectId must be a positive id.']], 'projectId must be a positive id.');
        }

        // MCP tools call services directly, so authorize in-body as well.
        $this->authorize(TicketsPermissions::VIEW, $projectId);

        $now = dtHelper()->userNow();
        $timezone = $now->getTimezone()->getName();
        $sinceAt = $since !== null && $since !== '' ? $this->parseDate('since', $since) : self::previousWorkingDay($now);
        $untilAt = $until !== null && $until !== '' ? $this->parseDate('until', $until) : $now;

        if ($untilAt->lessThan($sinceAt)) {
            throw new ValidationException(['until' => ['until must be after since.']], 'until must be after since.');
        }

        if ($sinceAt->diffInDays($untilAt) > self::MAX_PERIOD_DAYS) {
            $message = 'The period can be at most '.self::MAX_PERIOD_DAYS.' days.';

            throw new ValidationException(['since' => [$message]], $message);
        }

        $project = $this->projects->getProject($projectId);
        $labels = $this->statusLabels($projectId);
        $canViewComments = $this->can(CommentsPermissions::VIEW, $projectId);
        $sinceDb = $sinceAt->setTimezone('UTC')->format('Y-m-d H:i:s');
        $untilDb = $untilAt->setTimezone('UTC')->format('Y-m-d H:i:s');

        $openTickets = $this->ticketRepository->getAllBySearchCriteria(
            ['currentProject' => $projectId, 'status' => 'not_done', 'excludeType' => 'milestone'],
            'duedate',
            null,
            false
        ) ?: [];

        $done = $this->done($projectId, $labels, $sinceDb, $untilDb, $timezone);
        [$comingUp, $overdue] = $this->dueLists($openTickets, $labels, $untilAt);

        return [
            'project' => ['id' => $projectId, 'name' => (string) ($project['name'] ?? '')],
            'period' => [
                'since' => $sinceAt->toIso8601String(),
                'until' => $untilAt->toIso8601String(),
                'timezone' => $timezone,
            ],
            'done' => $done,
            'open' => $this->openByStatus($openTickets, $labels, $canViewComments),
            'comingUp' => $comingUp,
            'overdue' => $overdue,
            'milestones' => $this->milestones($projectId, $labels, $untilAt),
            'projectUpdates' => $canViewComments ? $this->projectUpdates($projectId, $sinceDb, $untilDb, $timezone) : [],
            'time' => $this->time($projectId, $sinceAt, $untilAt),
        ];
    }

    /**
     * Project updates (the posts on a project's overview) within a period, newest first.
     *
     * @param  int  $projectId  The project.
     * @param  string|null  $since  Start, ISO 8601 in the person's timezone. Default: 7 days ago.
     * @param  string|null  $until  End, ISO 8601 in the person's timezone. Default: now.
     * @return list<array{id: int, date: string, author: string, status: string, text: string}>
     *
     * @throws ValidationException When a date can't be read, or the period is reversed.
     * @throws AuthorizationException When the person may not view the project's comments.
     *
     * @api
     */
    #[RequiresPermission(CommentsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getProjectUpdates(int $projectId, ?string $since = null, ?string $until = null): array
    {
        if ($projectId <= 0) {
            throw new ValidationException(['projectId' => ['projectId must be a positive id.']], 'projectId must be a positive id.');
        }

        $this->authorize(CommentsPermissions::VIEW, $projectId);

        $now = dtHelper()->userNow();
        $sinceAt = $since !== null && $since !== '' ? $this->parseDate('since', $since) : $now->subDays(7);
        $untilAt = $until !== null && $until !== '' ? $this->parseDate('until', $until) : $now;

        if ($untilAt->lessThan($sinceAt)) {
            throw new ValidationException(['until' => ['until must be after since.']], 'until must be after since.');
        }

        return $this->projectUpdates(
            $projectId,
            $sinceAt->setTimezone('UTC')->format('Y-m-d H:i:s'),
            $untilAt->setTimezone('UTC')->format('Y-m-d H:i:s'),
            $now->getTimezone()->getName()
        );
    }

    /**
     * The start of the previous working day (Friday when today is Monday, Saturday or Sunday).
     */
    public static function previousWorkingDay(CarbonImmutable $now): CarbonImmutable
    {
        $day = $now->startOfDay()->subDay();

        while ($day->isWeekend()) {
            $day = $day->subDay();
        }

        return $day;
    }

    /**
     * The project's status labels, ordered as the project orders them.
     *
     * @return array<int, array{name: string, statusType: string}>
     */
    private function statusLabels(int $projectId): array
    {
        $labels = $this->ticketRepository->getStateLabels($projectId);

        uasort($labels, fn ($a, $b): int => ((int) ($a['sortKey'] ?? 0)) <=> ((int) ($b['sortKey'] ?? 0)));

        $out = [];
        foreach ($labels as $key => $label) {
            $out[(int) $key] = [
                'name' => (string) ($label['name'] ?? $key),
                'statusType' => (string) ($label['statusType'] ?? 'NONE'),
            ];
        }

        return $out;
    }

    /**
     * To-dos whose last status change within the period moved them into a Done status.
     *
     * Any Done status counts, so a to-do moved on to another Done status after the period still
     * shows. Archived (-1) doesn't: archiving isn't finishing.
     *
     * @param  array<int, array{name: string, statusType: string}>  $labels
     * @return list<array<string, mixed>>
     */
    private function done(int $projectId, array $labels, string $sinceDb, string $untilDb, string $timezone): array
    {
        $events = $this->ticketHistory->getStatusChangesInProject($projectId, $sinceDb, $untilDb);

        if ($events === []) {
            return [];
        }

        $tickets = [];
        foreach ($this->ticketRepository->getTicketsByIdsWithinProjects(array_values(array_unique(array_column($events, 'ticketId'))), [$projectId]) as $ticket) {
            $tickets[(int) $ticket['id']] = $ticket;
        }

        $closed = [];
        $seen = [];
        foreach ($events as $event) {
            $ticket = $tickets[$event['ticketId']] ?? null;

            if ($ticket === null) {
                continue;
            }

            // Events are newest first, so the first one per to-do is its last change in the period.
            if (isset($seen[$event['ticketId']])) {
                continue;
            }

            $seen[$event['ticketId']] = true;
            $status = (int) $event['changeValue'];

            if ($event['changeValue'] !== '' && $status !== -1 && ($labels[$status]['statusType'] ?? '') === 'DONE') {
                $closed[$event['ticketId']] = ['ticket' => $ticket, 'event' => $event, 'status' => $status];
            }
        }

        $names = $this->ticketHistory->getUserNames(array_values(array_unique(array_filter(array_merge(
            array_map(fn (array $c): int => (int) ($c['ticket']['editorId'] ?? 0), $closed),
            array_map(fn (array $c): int => (int) $c['event']['userId'], $closed),
        )))));

        $out = [];
        foreach ($closed as $id => $item) {
            $out[] = [
                'id' => $id,
                'headline' => (string) $item['ticket']['headline'],
                'status' => $labels[$item['status']]['name'] ?? '',
                'assignee' => $names[(int) ($item['ticket']['editorId'] ?? 0)] ?? null,
                'closedAt' => self::dbToUser($item['event']['dateModified'], $timezone),
                'closedBy' => $names[(int) $item['event']['userId']] ?? null,
            ];
        }

        return $out;
    }

    /**
     * Open to-dos in an in-progress status, grouped by status in the project's order.
     *
     * @param  array<int, array<string, mixed>>  $openTickets
     * @param  array<int, array{name: string, statusType: string}>  $labels
     * @param  bool  $withComments  Whether to add each to-do's latest comment (needs comments.view).
     * @return list<array{status: string, tasks: list<array<string, mixed>>}>
     */
    private function openByStatus(array $openTickets, array $labels, bool $withComments): array
    {
        $inProgress = array_values(array_filter(
            $openTickets,
            fn (array $ticket): bool => ($labels[(int) $ticket['status']]['statusType'] ?? '') === 'INPROGRESS'
        ));

        $latest = $withComments ? $this->comments->getLatestComments('ticket', array_map(fn (array $t): int => (int) $t['id'], $inProgress)) : [];
        $timezone = dtHelper()->userNow()->getTimezone()->getName();

        $groups = [];
        foreach ($inProgress as $ticket) {
            $comment = $latest[(int) $ticket['id']] ?? null;

            $groups[(int) $ticket['status']][] = [
                'id' => (int) $ticket['id'],
                'headline' => (string) $ticket['headline'],
                'type' => (string) ($ticket['type'] ?? 'task'),
                'assignee' => self::name($ticket['editorFirstname'] ?? null, $ticket['editorLastname'] ?? null),
                'hoursLogged' => round((float) ($ticket['bookedHours'] ?? 0), 2),
                'due' => self::dueDay($ticket['dateToFinish'] ?? null, $timezone),
                'latestComment' => $comment === null ? null : [
                    'author' => self::name($comment['firstname'] ?? null, $comment['lastname'] ?? null),
                    'date' => self::dbToUser((string) $comment['date'], $timezone),
                    'text' => self::excerpt((string) $comment['text']),
                ],
            ];
        }

        $out = [];
        foreach ($labels as $key => $label) {
            if (isset($groups[$key])) {
                $out[] = ['status' => $label['name'], 'tasks' => $groups[$key]];
            }
        }

        return $out;
    }

    /**
     * Open to-dos due from the end of the period through the next 7 days, and those past due.
     *
     * @param  array<int, array<string, mixed>>  $openTickets
     * @param  array<int, array{name: string, statusType: string}>  $labels
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function dueLists(array $openTickets, array $labels, CarbonImmutable $untilAt): array
    {
        $timezone = $untilAt->getTimezone()->getName();
        $today = $untilAt->format('Y-m-d');
        $lastDay = $untilAt->addDays(self::UPCOMING_DAYS)->format('Y-m-d');

        $comingUp = [];
        $overdue = [];
        foreach ($openTickets as $ticket) {
            $due = self::dueDay($ticket['dateToFinish'] ?? null, $timezone);

            if ($due === null || $due > $lastDay) {
                continue;
            }

            $row = [
                'id' => (int) $ticket['id'],
                'headline' => (string) $ticket['headline'],
                'status' => $labels[(int) $ticket['status']]['name'] ?? '',
                'assignee' => self::name($ticket['editorFirstname'] ?? null, $ticket['editorLastname'] ?? null),
                'due' => $due,
            ];

            if ($due < $today) {
                $overdue[] = $row;
            } else {
                $comingUp[] = $row;
            }
        }

        $byDue = fn ($a, $b): int => [$a['due'], $a['id']] <=> [$b['due'], $b['id']];
        usort($comingUp, $byDue);
        usort($overdue, $byDue);

        return [$comingUp, $overdue];
    }

    /**
     * Milestones that aren't done, with progress and dates.
     *
     * Reads the flat repository list: the service's getAllMilestones() builds a tree, which drops
     * open milestones whose parent milestone is done. Progress comes from one query for all of
     * them, across every sprint (the person's sprint filter in the app doesn't apply).
     *
     * @param  array<int, array{name: string, statusType: string}>  $labels
     * @return list<array<string, mixed>>
     */
    private function milestones(int $projectId, array $labels, CarbonImmutable $untilAt): array
    {
        $timezone = $untilAt->getTimezone()->getName();
        $today = $untilAt->format('Y-m-d');

        $milestones = array_map(
            fn ($milestone): array => (array) $milestone,
            $this->ticketRepository->getAllMilestones(['currentProject' => $projectId, 'type' => 'milestone', 'status' => 'not_done']) ?: []
        );

        if ($milestones === []) {
            return [];
        }

        $byMilestone = [];
        foreach ($this->ticketRepository->getAllBySearchCriteria([
            'currentProject' => $projectId,
            'milestone' => implode(',', array_map(fn (array $m): int => (int) $m['id'], $milestones)),
            'excludeType' => 'milestone',
            'sprint' => '',
            'status' => 'all',
        ], 'standard', null, false) ?: [] as $ticket) {
            $byMilestone[(int) $ticket['milestoneid']][] = $ticket;
        }

        $out = [];
        foreach ($milestones as $milestone) {
            $end = self::dueDay($milestone['editTo'] ?? null, $timezone);

            $out[] = [
                'id' => (int) $milestone['id'],
                'headline' => (string) $milestone['headline'],
                'progress' => round(Tickets::progressOf($byMilestone[(int) $milestone['id']] ?? [], $labels), 1),
                'start' => self::dueDay($milestone['editFrom'] ?? null, $timezone),
                'end' => $end,
                'pastEnd' => $end !== null && $end < $today,
            ];
        }

        // Soonest end first; milestones without an end date last.
        usort($out, fn (array $a, array $b): int => [$a['end'] === null, $a['end'], $a['id']] <=> [$b['end'] === null, $b['end'], $b['id']]);

        return $out;
    }

    /**
     * Project updates posted within the period, newest first.
     *
     * @return list<array{id: int, date: string, author: string, status: string, text: string}>
     */
    private function projectUpdates(int $projectId, string $sinceDb, string $untilDb, string $timezone): array
    {
        $out = [];

        foreach ($this->comments->getCommentsBetween('project', $projectId, $sinceDb, $untilDb) as $update) {
            $date = (string) ($update['date'] ?? '');

            $out[] = [
                'id' => (int) $update['id'],
                'date' => self::dbToUser($date, $timezone),
                'author' => self::name($update['firstname'] ?? null, $update['lastname'] ?? null),
                'status' => (string) ($update['status'] ?? ''),
                'text' => self::excerpt((string) $update['text']),
            ];
        }

        return $out;
    }

    /**
     * Hours logged on the project per person, on the days of the period.
     *
     * `scope` says whose time it is: "everyone", "you" (the person sees only their own time),
     * "off" (time tracking is switched off in the project) or "none" (the person can't see time).
     *
     * @return array{scope: string, from: string, to: string, total: float, byPerson: list<array{userId: int, name: string|null, hours: float}>}
     */
    private function time(int $projectId, CarbonImmutable $sinceAt, CarbonImmutable $untilAt): array
    {
        $from = $sinceAt->startOfDay();
        $to = $untilAt->endOfDay();
        $result = ['scope' => 'none', 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'total' => 0.0, 'byPerson' => []];

        if (! $this->projectModules->isEnabled('timesheets', $projectId)) {
            $result['scope'] = 'off';

            return $result;
        }

        $everyone = $this->can(TimesheetsPermissions::MANAGE);

        try {
            $entries = $this->timesheets->getAll(
                dateFrom: $from->setTimezone('UTC'),
                dateTo: $to->setTimezone('UTC'),
                projectId: $projectId,
                kind: 'all',
                userId: $everyone ? null : $this->currentUserId(),
            ) ?: [];
        } catch (AuthorizationException) {
            return $result;
        }

        $byPerson = [];
        foreach ($entries as $entry) {
            $userId = (int) $entry['userId'];
            $byPerson[$userId] ??= ['userId' => $userId, 'name' => self::name($entry['firstname'] ?? null, $entry['lastname'] ?? null), 'hours' => 0.0];
            $byPerson[$userId]['hours'] += (float) $entry['hours'];
        }

        foreach ($byPerson as &$person) {
            $person['hours'] = round($person['hours'], 2);
        }
        unset($person);

        usort($byPerson, fn (array $a, array $b): int => [$b['hours'], $a['name']] <=> [$a['hours'], $b['name']]);

        $result['scope'] = $everyone ? 'everyone' : 'you';
        $result['byPerson'] = $byPerson;
        $result['total'] = round(array_sum(array_column($byPerson, 'hours')), 2);

        return $result;
    }

    /**
     * Parses a date argument as a time in the person's timezone. A date with its own offset (like
     * Z) keeps its instant but is moved to the person's timezone, so days are counted there.
     */
    private function parseDate(string $field, string $value): CarbonImmutable
    {
        try {
            return dtHelper()->parseUserDateTime($value)->setTimezone(dtHelper()->userNow()->getTimezone());
        } catch (CarbonInvalidArgument $e) {
            $message = "{$field} must be a date and time in ISO 8601 format, like 2026-11-30T09:00:00.";

            throw new ValidationException([$field => [$message]], $message, $e);
        }
    }

    /** A UTC database date as ISO 8601 in the person's timezone. */
    private static function dbToUser(string $dbDate, string $timezone): string
    {
        return CarbonImmutable::parse($dbDate, 'UTC')->setTimezone($timezone)->toIso8601String();
    }

    /** The day ('Y-m-d', person's timezone) of a UTC database date, or null when it has none. */
    private static function dueDay(mixed $dbDate, string $timezone): ?string
    {
        if (! is_string($dbDate) || $dbDate === '' || str_starts_with($dbDate, '0000-00-00') || str_starts_with($dbDate, '1969-12-31')) {
            return null;
        }

        try {
            return CarbonImmutable::parse($dbDate, 'UTC')->setTimezone($timezone)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    private static function name(?string $first, ?string $last): ?string
    {
        $name = trim(($first ?? '').' '.($last ?? ''));

        return $name === '' ? null : $name;
    }

    /** Plain text from stored HTML, cut to EXCERPT_LENGTH characters. */
    private static function excerpt(string $html): string
    {
        $text = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</li>'], "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace("/[ \t]+/", ' ', (string) preg_replace("/\n\s*\n+/", "\n", $text)));

        return mb_strlen($text) > self::EXCERPT_LENGTH ? rtrim(mb_substr($text, 0, self::EXCERPT_LENGTH - 1)).'…' : $text;
    }
}
