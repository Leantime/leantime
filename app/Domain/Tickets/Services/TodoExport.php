<?php

declare(strict_types=1);

namespace Leantime\Domain\Tickets\Services;

use Carbon\CarbonImmutable;
use League\Csv\Bom;
use League\Csv\Writer;
use Leantime\Core\Domains\BaseService;
use Leantime\Core\Support\Format;
use Leantime\Domain\Comments\Permissions\CommentsPermissions;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Sprints\Models\Sprints as SprintModel;
use Leantime\Domain\Sprints\Services\Sprints;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Leantime\Domain\Tickets\Repositories\TodoExport as TodoExportRepository;
use Leantime\Domain\Tickets\Support\DueDate;
use Leantime\Domain\Users\Permissions\UsersPermissions;

/**
 * The to-dos of every project the person can open as a CSV file, and the comments on them as a second.
 *
 * The files are a format other programs read: the headings are the same in every language, an
 * empty value is an empty cell, numbers are plain numbers, and dates are ISO 8601. Text that a
 * spreadsheet would run as a formula starts with a single quote ({@see Format::spreadsheetSafe()}).
 * They hold people's email addresses, so users.view is needed.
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
     * Every to-do, subtask and milestone, archived ones and those of closed projects too.
     *
     * @return resource The CSV file, at its start. It is removed when it is closed.
     */
    public function todos()
    {
        return $this->file(self::TODO_HEADINGS, [TicketsPermissions::VIEW], $this->export->getTodos(...), function (int $projectId): callable {
            $statuses = $this->tickets->getStatusLabels($projectId);
            // Only sprints this project can use: a stored sprint id may belong to another one.
            $sprints = array_column($this->sprints->getAllSprints($projectId), null, 'id');

            return fn (array $row): array => self::todo($row, $statuses, $sprints);
        });
    }

    /**
     * Every comment and reply on the to-dos, subtasks and milestones.
     *
     * @return resource The CSV file, at its start. It is removed when it is closed.
     */
    public function comments()
    {
        return $this->file(self::COMMENT_HEADINGS, [TicketsPermissions::VIEW, CommentsPermissions::VIEW], $this->export->getComments(...), fn (): callable => self::comment(...));
    }

    /**
     * Writes a file: its headings, then each project's rows, batch by batch.
     *
     * @param  array<int, string>  $headings
     * @param  array<int, string>  $permissions  What the person needs in a project to get its rows.
     * @param  callable(int, int, int): array<int, array<string, mixed>>  $read  Project id, last id read, batch size => rows with an id.
     * @param  callable(int): (callable(array<string, mixed>): array<int, string>)  $cellsOf  Project id => what turns a row into cells.
     * @return resource
     */
    private function file(array $headings, array $permissions, callable $read, callable $cellsOf)
    {
        $this->authorize(UsersPermissions::VIEW, forceGlobal: true);

        $file = tmpfile() ?: throw new \RuntimeException('Could not create the export file.');
        // The byte order mark tells Excel the file is UTF-8.
        self::write($file, [$headings], Bom::Utf8->value);

        foreach ($this->projects->getAccessibleProjectIds(projectStatus: 'all') as $projectId) {
            foreach ($permissions as $permission) {
                if (! $this->can($permission, $projectId)) {
                    continue 2;
                }
            }

            $cells = $cellsOf($projectId);
            $lastId = 0;
            do {
                $batch = $read($projectId, $lastId, self::BATCH);
                $lastId = (int) (end($batch)['id'] ?? 0);
                // Exact, as Comments::getComments(): MySQL matches other spellings of the module too.
                $rows = array_filter($batch, fn (array $row): bool => ($row['module'] ?? 'ticket') === 'ticket');
                self::write($file, array_map($cells, $rows));
            } while (count($batch) === self::BATCH);
        }

        rewind($file);

        return $file;
    }

    /**
     * One to-do, subtask or milestone as cells.
     *
     * @param  array<string, mixed>  $row
     * @param  array<int|string, array<string, mixed>>  $statuses  The project's statuses by id.
     * @param  array<int, SprintModel>  $sprints  The project's sprints by id.
     * @return array<int, string> Cells in the order of TODO_HEADINGS.
     */
    private static function todo(array $row, array $statuses, array $sprints): array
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
            self::email($row['assigneeEmail'], $row['assigneeSource']),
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
     * @return array<int, string> Cells in the order of COMMENT_HEADINGS.
     */
    private static function comment(array $row): array
    {
        return [
            (string) $row['moduleId'],
            (string) $row['id'],
            self::id($row['commentParent']),
            self::text(trim($row['authorFirstname'].' '.$row['authorLastname'])),
            self::email($row['authorEmail'], $row['authorSource']),
            self::moment($row['date'])?->toIso8601String() ?? '',
            self::text($row['text']),
        ];
    }

    /** Text a person wrote, safe to open in a spreadsheet. */
    private static function text(mixed $value): string
    {
        return Format::spreadsheetSafe((string) $value);
    }

    /** The email address of a person. An API key has none: what is stored there is a part of the key. */
    private static function email(mixed $address, mixed $source): string
    {
        return $source === 'api' ? '' : self::text($address);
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

    /** A due day is stored as its last second where it was set (offsets are whole hours, :30 or :45); other times are kept. */
    private static function dueDate(mixed $stored): string
    {
        $due = self::moment($stored);

        return match (true) {
            $due === null => '',
            in_array($due->utc()->format('i:s'), ['59:59', '29:59', '14:59'], true) => $due->format('Y-m-d'),
            default => $due->toIso8601String(),
        };
    }

    /**
     * Adds rows; a full disk that takes only part of them is an error. Backslashes stay as they are.
     *
     * @param  resource  $file
     * @param  array<int, array<int, string>>  $rows
     * @param  string  $before  Written in front of the rows.
     */
    private static function write($file, array $rows, string $before = ''): void
    {
        $csv = Writer::createFromString()->setEscape('');
        $csv->insertAll($rows);
        $text = $before.$csv->toString();

        if (fwrite($file, $text) !== strlen($text)) {
            throw new \RuntimeException('Could not write the export file.');
        }
    }
}
