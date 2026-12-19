<?php

/**
 * Help guide entry for a project's Milestones (Timeline, Table and Calendar). See
 * Leantime\Domain\Help\Services\HelpGuide.
 */
return [
    'key' => 'milestones',
    'routes' => ['tickets.roadmap', 'tickets.showAllMilestones', 'tickets.showProjectCalendar', 'tickets.showAllMilestonesOverview'],
    'title' => 'help.guide.milestones.title',
    'lead' => 'help.guide.milestones.lead',
    'items' => [
        ['title' => 'help.guide.milestones.add', 'text' => 'help.guide.milestones.add_text', 'check' => 'milestones.exists',
            'target' => '.lt-tabs-actions .btn-group.pull-left', 'point' => 'help.guide.milestones.add_point'],
        // These two happen on a to-do or a goal, not here: "Show me" points at them in the menu.
        ['title' => 'help.guide.milestones.group', 'text' => 'help.guide.milestones.group_text', 'check' => 'milestones.grouped',
            'target' => '.leftmenu a[href$="/tickets/showKanban"]', 'point' => 'help.guide.milestones.group_point'],
        ['title' => 'help.guide.milestones.goal', 'text' => 'help.guide.milestones.goal_text', 'check' => 'goals.linked',
            'target' => '.leftmenu a[href$="/goalcanvas/dashboard"]', 'point' => 'help.guide.milestones.goal_point'],
    ],
    'fits' => 'help.guide.milestones.fits',
];
