<?php

declare(strict_types=1);

namespace Leantime\Domain\Tickets\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Domains\BaseService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Support\Format;
use Leantime\Domain\Comments\Permissions\CommentsPermissions;
use Leantime\Domain\Projects\Permissions\ProjectsPermissions;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Sprints\Models\Sprints as SprintModel;
use Leantime\Domain\Sprints\Services\Sprints;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Leantime\Domain\Tickets\Repositories\TodoExport as TodoExportRepository;
use Leantime\Domain\Tickets\Support\DueDate;
use Leantime\Domain\Users\Permissions\UsersPermissions;

/**
 * The to-dos of one project, or of every project the person can open, as a CSV file, and the
 * comments on them as a second one.
 *
 * The files are a format other programs read: the headings are the same in every language, an
 * empty value is an empty cell, numbers are plain numbers, and dates are ISO 8601. Text that a
 * spreadsheet would run as a formula starts with a single quote ({@see Format::spreadsheetSafe()}).
 *
 * Only projects whose to-dos the person may view are read, and comments also need comments.view
 * there. Someone's email is filled in when the person can read it in Leantime already: with
 * users.view for everyone, else for people who have access to that project.
 */
class TodoExport extends BaseService
{
    public const TODO_HEADINGS = [
        'ID', 'Type', 'Parent ID', 'Milestone ID', 'Milestone', 'Project', 'Title', 'Description', 'Status',
        'Status type', 'Assigned to', 'Assigned to email', 'Effort', 'Priority', 'Tags', 'Sprint', 'Sprint start',
        'Sprint end', 'Start', 'End', 'Due date', 'Planned hours', 'Hours left', 'Logged hours', 'Created on', 'Color',
    ];

    public const COMMENT_HEADINGS = ['To-do ID', 'Comment ID', 'Reply to', 'Author', 'Author email', 'Date', 'Text'];

    /** Rows read from the database at once. */
    private const BATCH = 500;

    /** Statuses, projects and sprints come from the services that own them, with their access rules. */
    public function __construct(
        private readonly TodoExportRepository $export,
        private readonly Tickets $tickets,
        private readonly ProjectService $projects,
        private readonly Sprints $sprints,
    ) {}

    /**
     * Every to-do, subtask and milestone, archived ones too.
     *
     * @param  int|null  $projectId  The project; null for every project the person can open, closed ones too.
     * @return resource The CSV file, at its start. The caller closes it.
     *
     * @throws AuthorizationException When the person may not view the project's to-dos.
     */
    public function todos(?int $projectId)
    {
        $file = self::newFile(self::TODO_HEADINGS);

        foreach ($this->projectIds($projectId, [TicketsPermissions::VIEW]) as $id) {
            $statuses = $this->tickets->getStatusLabels($id);
            // Only sprints this project can use: a stored sprint id may belong to another one.
            $sprints = array_column($this->sprints->getAllSprints($id), null, 'id');
            $this->writeRows($file, $id, $this->export->getTodos(...), fn (array $row, callable $email): array => self::todo($row, $statuses, $sprints, $email));
        }

        rewind($file);

        return $file;
    }

    /**
     * Every comment and reply on the to-dos, subtasks and milestones.
     *
     * @param  int|null  $projectId  The project; null for every project the person can open, closed ones too.
     * @return resource The CSV file, at its start. The caller closes it.
     *
     * @throws AuthorizationException When the person may not view the project's to-dos or comments.
     */
    public function comments(?int $projectId)
    {
        $file = self::newFile(self::COMMENT_HEADINGS);

        foreach ($this->projectIds($projectId, [TicketsPermissions::VIEW, CommentsPermissions::VIEW]) as $id) {
            $this->writeRows($file, $id, $this->export->getComments(...), self::comment(...));
        }

        rewind($file);

        return $file;
    }

    /**
     * The projects to read: the given one, or all the person can open and holds the permissions in.
     *
     * @param  array<int, string>  $permissions  What the person needs in each project.
     * @return array<int, int>
     *
     * @throws AuthorizationException When one is missing in the given project.
     */
    private function projectIds(?int $projectId, array $permissions): array
    {
        if ($projectId !== null) {
            foreach ($permissions as $permission) {
                $this->authorize($permission, $projectId);
            }

            return [$projectId];
        }

        $projectIds = $this->projects->getAccessibleProjectIds(projectStatus: 'all');
        foreach ($permissions as $permission) {
            $projectIds = array_filter($projectIds, fn (int $id): bool => $this->can($permission, $id));
        }

        return array_values($projectIds);
    }

    /**
     * Writes one project's rows, batch by batch, so a large project never sits in memory whole.
     *
     * @param  resource  $file
     * @param  callable(int, int, int): array<int, array<string, mixed>>  $read  Project id, last id read, batch size => rows with an id.
     * @param  callable(array<string, mixed>, callable(mixed, mixed): string): array<int, string>  $cells  A row => its cells; the second argument gives a person's email, or nothing.
     */
    private function writeRows($file, int $projectId, callable $read, callable $cells): void
    {
        $visibleTo = null;
        $email = function (mixed $userId, mixed $address) use ($projectId, &$visibleTo): string {
            $visibleTo ??= $this->peopleWithVisibleEmail($projectId);

            return $visibleTo === true || isset($visibleTo[(int) $userId]) ? (string) $address : '';
        };

        $lastId = 0;
        do {
            $rows = $read($projectId, $lastId, self::BATCH);
            foreach ($rows as $row) {
                self::writeLine($file, $cells($row, $email));
                $lastId = (int) $row['id'];
            }
        } while (count($rows) === self::BATCH);
    }

    /**
     * Whose email the person can read in Leantime: everyone's with users.view, else that of the
     * people with access to the project, as {@see ProjectService::getUsersWithAccessToProject()}
     * gives them with projects.view.
     *
     * @return true|array<int, true> True for everyone, else by user id.
     */
    private function peopleWithVisibleEmail(int $projectId): true|array
    {
        if ($this->can(UsersPermissions::VIEW, forceGlobal: true)) {
            return true;
        }

        return $this->can(ProjectsPermissions::VIEW, $projectId)
            ? array_fill_keys(array_map(intval(...), array_column($this->projects->getUsersWithAccessToProject($projectId), 'id')), true)
            : [];
    }

    /**
     * One to-do, subtask or milestone as cells.
     *
     * @param  array<string, mixed>  $row
     * @param  array<int|string, array<string, mixed>>  $statuses  The project's statuses by id.
     * @param  array<int, SprintModel>  $sprints  The project's sprints by id.
     * @param  callable(mixed, mixed): string  $email
     * @return array<int, string> Cells in the order of TODO_HEADINGS.
     */
    private static function todo(array $row, array $statuses, array $sprints, callable $email): array
    {
        $isMilestone = $row['type'] === 'milestone';
        $status = $statuses[$row['status'] ?? ''] ?? [];
        $sprint = $sprints[(int) $row['sprint']] ?? null;

        return [
            (string) $row['id'],
            // A to-do without a type is a task, as everywhere in Leantime.
            self::text($row['type'] ?: 'task'),
            self::id($row['dependingTicketId']),
            self::id($row['milestoneid']),
            self::text($row['milestoneHeadline']),
            self::text($row['projectName']),
            self::text($row['headline']),
            self::text($row['description']),
            // Archived keeps its language key when a project's own statuses leave it out.
            self::text(__($status['name'] ?? '')),
            self::text($status['statusType'] ?? ''),
            self::text(trim($row['assigneeFirstname'].' '.$row['assigneeLastname'])),
            self::text($email($row['assigneeId'], $row['assigneeEmail'])),
            (float) $row['storypoints'] > 0 ? self::number($row['storypoints']) : '',
            self::id($row['priority']),
            // A milestone keeps its colour in its tags.
            $isMilestone ? '' : self::text($row['tags']),
            self::text($sprint?->name),
            self::moment($sprint?->startDate)?->format('Y-m-d') ?? '',
            self::moment($sprint?->endDate)?->format('Y-m-d') ?? '',
            self::moment($row['editFrom'])?->toIso8601String() ?? '',
            self::moment($row['editTo'])?->toIso8601String() ?? '',
            self::dueDate($row['dateToFinish']),
            self::number($row['planHours']),
            self::number($row['hourRemaining']),
            self::number(round((float) $row['loggedHours'], 4)),
            self::moment($row['date'])?->toIso8601String() ?? '',
            $isMilestone ? self::text($row['tags']) : '',
        ];
    }

    /**
     * One comment or reply as cells.
     *
     * @param  array<string, mixed>  $row
     * @param  callable(mixed, mixed): string  $email
     * @return array<int, string> Cells in the order of COMMENT_HEADINGS.
     */
    private static function comment(array $row, callable $email): array
    {
        return [
            (string) $row['moduleId'],
            (string) $row['id'],
            self::id($row['commentParent']),
            self::text(trim($row['authorFirstname'].' '.$row['authorLastname'])),
            self::text($email($row['authorId'], $row['authorEmail'])),
            self::moment($row['date'])?->toIso8601String() ?? '',
            self::text($row['text']),
        ];
    }

    /** Text a person wrote, safe to open in a spreadsheet. */
    private static function text(mixed $value): string
    {
        return Format::spreadsheetSafe((string) $value);
    }

    /** An id or priority; 0 and -1 are stored for "none". */
    private static function id(mixed $value): string
    {
        return (int) $value > 0 ? (string) (int) $value : '';
    }

    /** A number as stored; empty when there is none. (Logged hours are a sum, rounded to hide float noise.) */
    private static function number(mixed $value): string
    {
        return is_numeric($value) ? (string) (float) $value : '';
    }

    /** A stored date in the person's timezone; null when there is none. */
    private static function moment(mixed $stored): ?CarbonImmutable
    {
        $timezone = dtHelper()->userNow()->getTimezone();

        return DueDate::day($stored, $timezone) === null ? null : CarbonImmutable::parse($stored, 'UTC')->setTimezone($timezone);
    }

    /** A due date is a day (YYYY-MM-DD), stored as its first or last moment; one with a time keeps it. */
    private static function dueDate(mixed $stored): string
    {
        $due = self::moment($stored);

        return match (true) {
            $due === null => '',
            in_array($due->format('H:i:s'), ['00:00:00', '23:59:59'], true) => $due->format('Y-m-d'),
            default => $due->toIso8601String(),
        };
    }

    /**
     * A new file with its headings, in memory until it grows past 2 MB and then on disk. It is
     * written whole before anything is sent, so an error never ends in a file with rows missing.
     *
     * @param  array<int, string>  $headings
     * @return resource
     */
    private static function newFile(array $headings)
    {
        $file = fopen('php://temp', 'w+b');
        if ($file === false) {
            throw new \RuntimeException('Could not create the export file.');
        }

        // The byte order mark tells Excel the file is UTF-8.
        self::writeLine($file, $headings, "\xEF\xBB\xBF");

        return $file;
    }

    /**
     * Adds one row, complete or with an error: a full disk can take part of it without an error. The
     * empty escape character writes backslashes as they are, as the importer reads them.
     *
     * @param  resource  $file
     * @param  array<int, string>  $cells
     * @param  string  $before  Written in front of the row.
     */
    private static function writeLine($file, array $cells, string $before = ''): void
    {
        $line = fopen('php://memory', 'w+b');
        fputcsv($line, $cells, escape: '');
        $text = $before.stream_get_contents($line, offset: 0);
        fclose($line);

        if (fwrite($file, $text) !== strlen($text)) {
            throw new \RuntimeException('Could not write the export file.');
        }
    }
}
