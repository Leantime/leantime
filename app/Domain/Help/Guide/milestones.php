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
        // These two happen on a to-do or a goal, not here: "Show me" starts the tour.
        ['title' => 'help.guide.milestones.group', 'text' => 'help.guide.milestones.group_text', 'check' => 'milestones.grouped'],
        ['title' => 'help.guide.milestones.goal', 'text' => 'help.guide.milestones.goal_text', 'check' => 'goals.linked'],
    ],
    'fits' => 'help.guide.milestones.fits',
    'tour' => [
        'stops' => [
            [
                'title' => 'help.guide.milestones.tour_views_title',
                'text' => 'help.guide.milestones.tour_views_text',
                'attach' => [['selector' => '.lt-tabs .lt-tabs-group', 'on' => 'bottom']],
            ],
            [
                'title' => 'help.guide.milestones.tour_new_title',
                'text' => 'help.guide.milestones.tour_new_text',
                'attach' => [['selector' => '.lt-tabs-actions .btn-group.pull-left', 'on' => 'bottom']],
            ],
            [
                'title' => 'help.guide.milestones.tour_timeline_title',
                'text' => 'help.guide.milestones.tour_timeline_text',
                'attach' => [
                    ['selector' => '.gantt-container', 'on' => 'top'],
                    ['selector' => '.maincontentinner', 'on' => 'top'],
                ],
            ],
        ],
    ],
];
