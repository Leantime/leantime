<?php

declare(strict_types=1);

namespace Leantime\Domain\Tickets\Repositories;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\JoinClause;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Core\Db\Db as DbCore;

/**
 * Reads whole projects for the to-do and comment export, one batch at a time.
 *
 * Access-agnostic: callers must authorize the project first.
 */
class TodoExport
{
    private ConnectionInterface $connection;

    /**
     * @param  DbCore  $db  The database.
     * @param  DatabaseHelper  $dbHelper  SQL that differs between databases.
     */
    public function __construct(DbCore $db, private readonly DatabaseHelper $dbHelper)
    {
        $this->connection = $db->getConnection();
    }

    /**
     * The next to-dos, subtasks and milestones of a project by id, archived ones too.
     *
     * @param  int  $projectId  The project.
     * @param  int  $afterId  The last id of the batch before; 0 for the first batch.
     * @param  int  $limit  Rows per batch.
     * @return array<int, array<string, mixed>> Rows as stored (dates in UTC), with the names of the project, milestone, sprint and assignee and the logged hours.
     */
    public function getTodos(int $projectId, int $afterId, int $limit): array
    {
        $rows = $this->connection->table('zp_tickets as todo')
            ->leftJoin('zp_projects as project', 'todo.projectId', '=', 'project.id')
            ->leftJoin('zp_sprints as sprint', 'todo.sprint', '=', 'sprint.id')
            ->leftJoin('zp_tickets as milestone', function (JoinClause $join): void {
                $join->on('todo.milestoneid', '=', 'milestone.id')
                    ->on('todo.projectId', '=', 'milestone.projectId')
                    ->where('milestone.type', 'milestone');
            })
            ->leftJoin('zp_user as assignee', function (JoinClause $join): void {
                // editorId is text, the user's id a number.
                $join->on('todo.editorId', '=', $this->connection->raw($this->dbHelper->castAs($this->dbHelper->wrapColumn('assignee.id'), 'text')));
            })
            ->where('todo.projectId', $projectId)
            ->where('todo.id', '>', $afterId)
            ->orderBy('todo.id')
            ->limit($limit)
            ->get([
                'todo.id', 'todo.type', 'todo.dependingTicketId', 'todo.milestoneid', 'todo.headline', 'todo.description',
                'todo.status', 'todo.storypoints', 'todo.priority', 'todo.tags', 'todo.editFrom', 'todo.editTo',
                'todo.dateToFinish', 'todo.planHours', 'todo.hourRemaining', 'todo.date',
                'project.name as projectName', 'milestone.headline as milestoneHeadline',
                'sprint.name as sprintName', 'sprint.startDate as sprintStart', 'sprint.endDate as sprintEnd',
                'assignee.id as assigneeId', 'assignee.firstname as assigneeFirstname',
                'assignee.lastname as assigneeLastname', 'assignee.username as assigneeEmail',
            ]);

        $hours = $this->connection->table('zp_timesheets')
            ->whereIn('ticketId', $rows->pluck('id')->all())
            // As the to-do itself counts them: only entries with a day.
            ->whereNotNull('workDate')
            ->groupBy('ticketId')
            ->selectRaw($this->dbHelper->wrapColumn('ticketId').', SUM(hours) AS hours')
            ->pluck('hours', 'ticketId');

        return $rows->map(fn (object $row): array => (array) $row + ['loggedHours' => $hours[$row->id] ?? 0])->all();
    }

    /**
     * The next comments and replies on a project's to-dos, subtasks and milestones, by id.
     *
     * @param  int  $projectId  The project.
     * @param  int  $afterId  The last id of the batch before; 0 for the first batch.
     * @param  int  $limit  Rows per batch.
     * @return array<int, array<string, mixed>> Rows as stored (dates in UTC), with the author's name.
     */
    public function getComments(int $projectId, int $afterId, int $limit): array
    {
        return $this->connection->table('zp_comment as comment')
            ->join('zp_tickets as todo', 'comment.moduleId', '=', 'todo.id')
            ->leftJoin('zp_user as author', 'comment.userId', '=', 'author.id')
            ->where('comment.module', 'ticket')
            ->where('todo.projectId', $projectId)
            ->where('comment.id', '>', $afterId)
            ->orderBy('comment.id')
            ->limit($limit)
            ->get([
                'comment.id', 'comment.moduleId', 'comment.commentParent', 'comment.date', 'comment.text',
                'author.id as authorId', 'author.firstname as authorFirstname',
                'author.lastname as authorLastname', 'author.username as authorEmail',
            ])
            ->map(fn (object $row): array => (array) $row)
            ->all();
    }
}
