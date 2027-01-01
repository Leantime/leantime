<?php

declare(strict_types=1);

namespace Leantime\Domain\Connector\Support;

/**
 * What goes into the full export, table by table, and what every field is called in the file.
 *
 * Nothing is exported unless it is listed here, so a new column can't end up in a download by accident.
 * FullExportTest fails when a core table has a column that is in neither `fields` nor `leftOut`.
 *
 * A field is "name in the file" => "column", or "kind:column":
 *   date:    a date and time, stored in UTC, written as 2027-01-04T09:00:00Z
 *   person:  a person's id, written as the id ("...Id") and the name next to it
 *   project: the same for a project
 *   data:    a stored list, written as a list
 */
final class FullExportTables
{
    /** @var array<string, array{table: string, fields: array<string, string>, leftOut?: array<int, string>}> */
    public const TABLES = [
        'clients' => [
            'table' => 'zp_clients',
            'fields' => [
                'id' => 'id', 'name' => 'name', 'street' => 'street', 'zip' => 'zip', 'city' => 'city', 'state' => 'state',
                'country' => 'country', 'phone' => 'phone', 'website' => 'internet', 'email' => 'email', 'modified' => 'date:modified',
            ],
            'leftOut' => ['published', 'age'],
        ],
        // Before the people and project members, whose "role" is the key of one of these.
        'roles' => [
            'table' => 'zp_roles',
            'fields' => [
                'id' => 'id', 'key' => 'roleKey', 'name' => 'displayName', 'internalName' => 'name', 'baseRole' => 'baseRole', 'level' => 'level',
                'builtIn' => 'isSystem', 'description' => 'description', 'created' => 'date:createdOn', 'modified' => 'date:modified',
            ],
        ],
        'people' => [
            'table' => 'zp_user',
            'fields' => [
                'id' => 'id', 'email' => 'username', 'firstName' => 'firstname', 'lastName' => 'lastname', 'phone' => 'phone',
                'pictureFileId' => 'profileId', 'status' => 'status', 'role' => 'role', 'clientId' => 'clientId', 'jobTitle' => 'jobTitle',
                'jobLevel' => 'jobLevel', 'department' => 'department', 'hourlyRate' => 'wage', 'hours' => 'hours',
                'weeklyHours' => 'weekly_hours', 'employmentType' => 'employment_type', 'description' => 'description',
                'notifications' => 'notifications', 'accountType' => 'source', 'created' => 'date:createdOn', 'modified' => 'date:modified',
            ],
            'leftOut' => [
                'password', 'twoFAEnabled', 'twoFASecret', 'session', 'sessiontime', 'pwReset', 'pwResetExpiration', 'pwResetCount',
                'forcePwReset', 'lastpwd_change', 'lastlogin', 'expires', 'settings',
            ],
        ],
        // Strategies, programs and projects, told apart by their type.
        'projects' => [
            'table' => 'zp_projects',
            'fields' => [
                'id' => 'id', 'type' => 'type', 'name' => 'name', 'partOf' => 'project:parent', 'clientId' => 'clientId', 'description' => 'details',
                'state' => 'state', 'active' => 'active', 'hourBudget' => 'hourBudget', 'moneyBudget' => 'dollarBudget', 'access' => 'psettings',
                'options' => 'data:metadata', 'start' => 'date:start', 'end' => 'date:end', 'created' => 'date:created',
                'modified' => 'date:modified', 'pictureFileId' => 'avatar', 'cover' => 'cover', 'order' => 'sortIndex',
            ],
            'leftOut' => ['menuType'],
        ],
        'projectMembers' => [
            'table' => 'zp_relationuserproject',
            'fields' => ['id' => 'id', 'project' => 'project:projectId', 'person' => 'person:userId', 'role' => 'projectRole', 'hourlyRate' => 'wage'],
        ],
        'sprints' => [
            'table' => 'zp_sprints',
            'fields' => ['id' => 'id', 'project' => 'project:projectId', 'name' => 'name', 'start' => 'date:startDate', 'end' => 'date:endDate', 'modified' => 'date:modified'],
        ],
        // To-dos, subtasks and milestones, told apart by their type.
        'todos' => [
            'table' => 'zp_tickets',
            'fields' => [
                'id' => 'id', 'type' => 'type', 'project' => 'project:projectId', 'title' => 'headline', 'description' => 'description',
                'status' => 'status', 'priority' => 'priority', 'effort' => 'storypoints', 'assignedTo' => 'person:editorId',
                'createdBy' => 'person:userId', 'created' => 'date:date', 'dueDate' => 'date:dateToFinish', 'plannedStart' => 'date:editFrom',
                'plannedEnd' => 'date:editTo', 'plannedHours' => 'planHours', 'hoursLeft' => 'hourRemaining', 'tags' => 'tags',
                'milestoneId' => 'milestoneid', 'parentId' => 'dependingTicketId', 'sprintId' => 'sprint',
                'acceptanceCriteria' => 'acceptanceCriteria', 'outcome' => 'outcomeImpact', 'order' => 'sortindex',
                'boardOrder' => 'kanbanSortIndex', 'modified' => 'date:modified',
            ],
            'leftOut' => [
                'os', 'browser', 'resolution', 'component', 'version', 'url', 'production', 'staging', 'leancanvasitemid',
                'retrospectiveid', 'ideaid', 'zp_ticketscol',
            ],
        ],
        'todoHistory' => [
            'table' => 'zp_tickethistory',
            'fields' => ['id' => 'id', 'todoId' => 'ticketId', 'person' => 'person:userId', 'field' => 'changeType', 'value' => 'changeValue', 'date' => 'date:dateModified'],
        ],
        'recurringTodos' => [
            'table' => 'zp_recurring_patterns',
            'fields' => [
                'id' => 'id', 'itemId' => 'entityId', 'itemType' => 'module', 'type' => 'type', 'trigger' => 'trigger', 'interval' => 'interval',
                'weekDays' => 'weekDays', 'monthDay' => 'monthDay', 'months' => 'months', 'action' => 'action',
                'lastRun' => 'date:lastProcessed', 'nextRun' => 'date:nextProcessingDate', 'enabled' => 'enabled',
            ],
        ],
        'timeEntries' => [
            'table' => 'zp_timesheets',
            'fields' => [
                'id' => 'id', 'person' => 'person:userId', 'todoId' => 'ticketId', 'date' => 'date:workDate', 'hours' => 'hours',
                'description' => 'description', 'kind' => 'kind', 'rate' => 'rate', 'invoiced' => 'invoicedEmpl',
                'invoicedDate' => 'date:invoicedEmplDate', 'managerApproved' => 'invoicedComp', 'managerApprovedDate' => 'date:invoicedCompDate',
                'paid' => 'paid', 'paidDate' => 'date:paidDate', 'modified' => 'date:modified',
            ],
        ],
        // Goal boards, docs, idea boards, logic models, and people's private notebooks (boards without a project).
        'boards' => [
            'table' => 'zp_canvas',
            'fields' => [
                'id' => 'id', 'type' => 'type', 'project' => 'project:projectId', 'title' => 'title', 'description' => 'description',
                'color' => 'color', 'createdBy' => 'person:author', 'created' => 'date:created', 'modified' => 'date:modified',
            ],
        ],
        // What is on those boards: goals, docs, ideas and so on, told apart by their section.
        'boardItems' => [
            'table' => 'zp_canvas_items',
            'fields' => [
                'id' => 'id', 'boardId' => 'canvasId', 'section' => 'box', 'title' => 'title', 'description' => 'description',
                'assumptions' => 'assumptions', 'data' => 'data', 'conclusion' => 'conclusion', 'whyThisMatters' => 'why_this_matters',
                'startingPicture' => 'starting_picture', 'status' => 'status', 'relates' => 'relates', 'milestoneId' => 'milestoneId',
                'parentId' => 'parent', 'featured' => 'featured', 'tags' => 'tags', 'parentGoalId' => 'kpi', 'data1' => 'data1',
                'data2' => 'data2', 'data3' => 'data3', 'data4' => 'data4', 'data5' => 'data5', 'start' => 'date:startDate',
                'end' => 'date:endDate', 'setting' => 'setting', 'metricType' => 'metricType', 'startValue' => 'startValue',
                'currentValue' => 'currentValue', 'targetValue' => 'endValue', 'impact' => 'impact', 'effort' => 'effort',
                'probability' => 'probability', 'action' => 'action', 'assignedTo' => 'person:assignedTo', 'createdBy' => 'person:author',
                'created' => 'date:created', 'modified' => 'date:modified', 'order' => 'sortindex',
            ],
        ],
        // Personal notes of older versions. Newer ones are boards without a project.
        'notes' => [
            'table' => 'zp_note',
            'fields' => ['id' => 'id', 'person' => 'person:userId', 'title' => 'title', 'text' => 'description'],
        ],
        'goalHistory' => [
            'table' => 'zp_goal_history',
            'fields' => ['id' => 'id', 'goalId' => 'itemId', 'value' => 'value', 'person' => 'person:userId', 'date' => 'date:dateRecorded'],
        ],
        'comments' => [
            'table' => 'zp_comment',
            'fields' => [
                'id' => 'id', 'on' => 'module', 'onId' => 'moduleId', 'replyToId' => 'commentParent', 'author' => 'person:userId',
                'date' => 'date:date', 'text' => 'text', 'status' => 'status',
            ],
        ],
        'files' => [
            'table' => 'zp_file',
            'fields' => [
                'id' => 'id', 'on' => 'module', 'onId' => 'moduleId', 'name' => 'realName', 'extension' => 'extension',
                'storedName' => 'encName', 'uploadedBy' => 'person:userId', 'date' => 'date:date',
            ],
        ],
        'links' => [
            'table' => 'zp_entity_relationship',
            'fields' => [
                'id' => 'id', 'from' => 'entityA', 'fromType' => 'entityAType', 'to' => 'entityB', 'toType' => 'entityBType',
                'relationship' => 'relationship', 'created' => 'date:createdOn', 'createdBy' => 'person:createdBy',
            ],
            // Free-form, so it can hold anything.
            'leftOut' => ['meta'],
        ],
        'settings' => [
            'table' => 'zp_settings',
            'fields' => ['key' => 'key', 'value' => 'data:value'],
        ],
    ];

    /**
     * The settings that are exported. All others stay out: some hold webhook addresses, private
     * calendar links or what belongs to one server only. A project's to-do statuses are written with
     * the project.
     */
    public const SETTINGS = '/^(?:'
        .'companysettings\.(?:sitename|language|primarycolor|secondarycolor|mainColor|messageFrequency|defaultClientId|defaultNotificationEventTypes|defaultNotificationRelevance)'
        .'|projectsettings\.\d+\.(?:idealabels|stepsComplete)'
        .'|usersettings\.\d+\.(?:language|timezone|date_format|time_format|theme|themeFont|colorMode|colorScheme|daySchedule|messageFrequency|notificationEventTypes|projectNotificationLevels|projectMutedNotifications)'
        .')$/D';

    /** What the file never holds, in words, for the person who opens it. */
    public const NEVER_INCLUDED = [
        'Passwords, two-factor codes and sign-ins. Everyone sets a new password after a move.',
        'API keys, app connections, chat webhooks and plugin licenses.',
        'Personal calendar events and calendar links, and chats with an AI assistant.',
    ];
}
