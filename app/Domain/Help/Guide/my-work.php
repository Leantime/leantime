<?php

/**
 * Help guide entry for My Work (the dashboard home). See Leantime\Domain\Help\Services\HelpGuide.
 *
 * The tour is the old menu tour: what each part of the navigation is for.
 */
return [
    'key' => 'my-work',
    'routes' => ['dashboard.home'],
    'title' => 'help.guide.my_work.title',
    'lead' => 'help.guide.my_work.lead',
    'items' => [
        // The Getting started steps: they tick themselves (OnboardingProgress).
        // 'target': what "Show me" points at on this page; 'point': the arrow's words.
        ['title' => 'help.guide.steps.todo', 'text' => 'help.guide.steps.todo_text', 'check' => 'mywork.todo',
            'target' => '#yourToDoContainer [data-lt-add-toggle]', 'point' => 'help.guide.coach.text'],
        // A drag step: "Show me" rings a to-do (source) and today in the calendar (target), with an
        // arrow between them. Targets are tried in order.
        ['title' => 'help.guide.steps.plan', 'text' => 'help.guide.steps.plan_text_calendar', 'check' => 'mywork.plan',
            'text_planner' => 'help.guide.steps.plan_text_planner',
            // With one open to-do, the sentence asks for one more.
            'text_one' => 'help.guide.steps.plan_text_one',
            'source' => '#yourToDoContainer .draggable-todo',
            // Nothing to drag yet: "Show me" points at the + instead.
            'empty' => ['target' => '#yourToDoContainer [data-lt-add-toggle]', 'point' => 'help.guide.steps.plan_point_empty'],
            'target' => ['#calendar .fc-timegrid-col.fc-day-today', '#calendar .fc-daygrid-day.fc-day-today', '#calendar .fc-view-harness', '#widget_wrapper_calendar'],
            'point' => 'help.guide.steps.plan_point', 'point_planner' => 'help.guide.steps.plan_point_planner'],
        ['title' => 'help.guide.steps.timer', 'text' => 'help.guide.steps.timer_text', 'check' => 'mywork.timer',
            'target' => '#yourToDoContainer .timerContainer .fa-circle-play', 'point' => 'help.guide.steps.timer_point'],
    ],
    'fits' => 'help.guide.my_work.fits',
    'tour' => [
        'closing' => 'tour.menu.closing',
        'stops' => [
            [
                'title' => 'tour.menu.own_work_title',
                'text' => 'tour.menu.own_work_text',
                // The left menu holds the personal pages only while no project is open.
                'attach' => [
                    ['selector' => '.leftmenu .scrollableMenu', 'on' => 'right', 'when' => '.leftmenu a[href*="/timesheets/showMy"]'],
                    ['selector' => '.leftmenu', 'on' => 'right', 'when' => '.leftmenu a[href*="/timesheets/showMy"]'],
                    ['selector' => '.work-modes a[href*="/dashboard/home"]', 'on' => 'bottom'],
                ],
            ],
            [
                'title' => 'tour.menu.projects_title',
                'text' => 'tour.menu.projects_text',
                'attach' => [['selector' => '.bigProjectSelector', 'on' => 'bottom']],
            ],
            [
                'title' => 'tour.menu.strategy_title',
                'text' => 'tour.menu.strategy_text',
                'attach' => [
                    ['selector' => '.leftmenu a[href*="/goalcanvas/dashboard"]', 'on' => 'right'],
                    ['selector' => '.leftmenu a[href*="/blueprints/showBoards"]', 'on' => 'right'],
                ],
            ],
            [
                'title' => 'tour.menu.docs_ideas_title',
                'text' => 'tour.menu.docs_ideas_text',
                'attach' => [
                    ['selector' => '.leftmenu a[href*="/wiki/show"]', 'on' => 'right'],
                    ['selector' => '.leftmenu a[href*="/ideas/"]', 'on' => 'right'],
                ],
            ],
        ],
    ],
];
