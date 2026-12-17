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
        ['title' => 'help.guide.steps.todo', 'text' => 'help.guide.my_work.add_where', 'href' => '#/tickets/newTicket', 'check' => 'mywork.todo'],
        ['title' => 'help.guide.steps.plan', 'text' => 'help.guide.steps.plan_hint_calendar', 'check' => 'mywork.plan',
            'text_planner' => 'help.guide.steps.plan_hint_planner', 'href_planner' => '/my-week/show'],
        ['title' => 'help.guide.steps.timer', 'text' => 'help.guide.steps.timer_hint', 'check' => 'mywork.timer'],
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
