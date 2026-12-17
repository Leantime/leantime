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
    'items' => [
        ['title' => 'help.guide.overview.todo', 'text' => 'help.guide.overview.todo_where'],
        ['title' => 'help.guide.overview.update', 'text' => 'help.guide.overview.update_where'],
        ['title' => 'help.guide.overview.invite', 'text' => 'help.guide.overview.invite_where'],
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
