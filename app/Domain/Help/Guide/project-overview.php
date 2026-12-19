<?php

/**
 * Help guide entry for a project's overview, the first page of a project. See
 * Leantime\Domain\Help\Services\HelpGuide.
 */
return [
    'key' => 'project-overview',
    'routes' => ['dashboard.show'],
    'title' => 'help.guide.overview.title',
    'lead' => 'help.guide.overview.lead',
    // The three things that get a project going, in the order it fits together: what you want to
    // reach, a step toward it, the work. Done once the project has each, or once its old Project
    // Checklist was finished (PageChecklist::OVERVIEW).
    'items' => [
        ['title' => 'help.guide.overview.goal', 'text' => 'help.guide.goals.add_text', 'check' => 'overview.goal',
            'target' => '.leftmenu a[href$="/goalcanvas/dashboard"]', 'point' => 'help.guide.overview.goal_point'],
        ['title' => 'help.guide.milestones.add', 'text' => 'help.guide.milestones.add_text', 'check' => 'overview.milestone',
            // The empty Milestones box links to the roadmap; with milestones, the menu.
            'target' => ['.sortableTicketList a[href$="/tickets/roadmap"]', '.leftmenu a[href$="/tickets/roadmap"]'],
            'point' => 'help.guide.overview.milestone_point'],
        ['title' => 'help.guide.todos.add', 'text' => 'help.guide.todos.add_text', 'check' => 'overview.todo',
            'target' => '.maincontentinner a.btn-link[href="#/tickets/newTicket"]', 'point' => 'help.guide.todos.add_point'],
    ],
    'fits' => 'help.guide.overview.fits',
    // Other parts of the project, shown as tiles under How it fits.
    'also' => [
        ['title' => 'help.guide.also.ideas', 'text' => 'help.guide.also.ideas_what', 'icon' => 'fa-lightbulb', 'href' => '/ideas/showBoards'],
        ['title' => 'help.guide.also.docs', 'text' => 'help.guide.also.docs_what', 'icon' => 'fa-book', 'href' => '/wiki/show'],
        ['title' => 'help.guide.also.files', 'text' => 'help.guide.also.files_what', 'icon' => 'fa-file', 'href' => '/files/browse'],
        ['title' => 'help.guide.also.blueprints', 'text' => 'help.guide.also.blueprints_what', 'icon' => 'fa-compass-drafting', 'href' => '/blueprints/showBoards'],
    ],
    'tour' => [
        'stops' => [
            [
                'title' => 'help.guide.overview.tour_progress_title',
                'text' => 'help.guide.overview.tour_progress_text',
                'attach' => [['selector' => '#projectProgressContainer', 'on' => 'left']],
            ],
            [
                'title' => 'help.guide.overview.tour_updates_title',
                'text' => 'help.guide.overview.tour_updates_text',
                'attach' => [['selector' => '#comments', 'on' => 'top']],
            ],
            [
                'title' => 'help.guide.overview.tour_menu_title',
                'text' => 'help.guide.overview.tour_menu_text',
                'attach' => [['selector' => '.leftmenu', 'on' => 'right']],
            ],
        ],
    ],
];
