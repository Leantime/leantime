<?php

/**
 * Help guide entry for a project's overview, the first page of a project. See
 * Leantime\Domain\Help\Services\HelpGuide.
 */
return [
    'key' => 'project-overview',
    'routes' => ['dashboard.show'],
    'title' => 'help.guide.overview.title',
    // The three things that get a project going, in the order it fits together: what you want to
    // reach, a step toward it, the work. Done once the project has each, or once its old Project
    // Checklist was finished (PageChecklist::OVERVIEW).
    'items' => [
        // Left out while Goals is switched off for the project: the other two steps carry the page.
        ['title' => 'help.guide.overview.goal', 'text' => 'help.guide.goals.add_text', 'check' => 'overview.goal', 'module' => 'goalcanvas',
            'target' => '.leftmenu a[href$="/goalcanvas/dashboard"]', 'point' => 'help.guide.overview.goal_point'],
        ['title' => 'help.guide.milestones.add', 'text' => 'help.guide.milestones.add_text', 'check' => 'overview.milestone',
            // The empty Milestones box links to the roadmap; with milestones, the menu.
            'target' => ['.sortableTicketList a[href$="/tickets/roadmap"]', '.leftmenu a[href$="/tickets/roadmap"]'],
            'point' => 'help.guide.overview.milestone_point'],
        ['title' => 'help.guide.todos.add', 'text' => 'help.guide.todos.add_text', 'check' => 'overview.todo',
            'target' => '.maincontentinner a.btn-link[href="#/tickets/newTicket"]', 'point' => 'help.guide.todos.add_point'],
    ],
    'fits' => 'help.guide.overview.fits',
];
