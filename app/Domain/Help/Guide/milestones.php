<?php

/**
 * Help guide entry for a project's Milestones (Timeline, Table and Calendar). See
 * Leantime\Domain\Help\Services\HelpGuide.
 */

use Leantime\Domain\Goalcanvas\Permissions\GoalcanvasPermissions;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;

return [
    'key' => 'milestones',
    'routes' => ['tickets.roadmap', 'tickets.showAllMilestones', 'tickets.showProjectCalendar', 'tickets.showAllMilestonesOverview'],
    'title' => 'help.guide.milestones.title',
    'items' => [
        ['title' => 'help.guide.milestones.add', 'text' => 'help.guide.milestones.add_text', 'check' => 'milestones.exists', 'permission' => TicketsPermissions::CREATE,
            'target' => '.lt-tabs-actions .btn-group.pull-left', 'point' => 'help.guide.milestones.add_point'],
        // These two happen on a to-do or a goal, not here: "Show me" points at them in the menu.
        // The To-Dos menu link opens the view the person used last (Kanban, Table or List), with or
        // without its filters in the query string.
        ['title' => 'help.guide.milestones.group', 'text' => 'help.guide.milestones.group_text', 'check' => 'milestones.grouped', 'permission' => TicketsPermissions::EDIT,
            'target' => '.leftmenu a[href$="/tickets/showKanban"], .leftmenu a[href*="/tickets/showKanban?"], '
                .'.leftmenu a[href$="/tickets/showAll"], .leftmenu a[href*="/tickets/showAll?"], '
                .'.leftmenu a[href$="/tickets/showList"], .leftmenu a[href*="/tickets/showList?"]',
            'point' => 'help.guide.milestones.group_point'],
        // Left out while Goals is switched off for the project.
        ['title' => 'help.guide.milestones.goal', 'text' => 'help.guide.milestones.goal_text', 'check' => 'goals.linked', 'module' => 'goalcanvas', 'permission' => GoalcanvasPermissions::EDIT,
            'target' => '.leftmenu a[href$="/goalcanvas/dashboard"]', 'point' => 'help.guide.milestones.goal_point'],
    ],
    'fits' => 'help.guide.milestones.fits',
];
