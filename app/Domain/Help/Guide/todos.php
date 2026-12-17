<?php

/**
 * Help guide entry for a project's To-Dos (Kanban, Table and List). See
 * Leantime\Domain\Help\Services\HelpGuide.
 */
return [
    'key' => 'todos',
    'routes' => ['tickets.showKanban', 'tickets.showAll', 'tickets.showList'],
    'title' => 'help.guide.todos.title',
    'lead' => 'help.guide.todos.lead',
    'items' => [
        ['title' => 'help.guide.todos.add', 'text' => 'help.guide.todos.add_where', 'href' => '#/tickets/newTicket', 'check' => 'todos.exists'],
        ['title' => 'help.guide.todos.move', 'text' => 'help.guide.todos.move_where', 'check' => 'todos.moved'],
        // Ticks on a visit to Table or List.
        ['title' => 'help.guide.todos.views', 'text' => 'help.guide.todos.views_where', 'check' => 'todos.views'],
    ],
    'fits' => 'help.guide.todos.fits',
    'tour' => [
        'stops' => [
            [
                'title' => 'help.guide.todos.tour_views_title',
                'text' => 'help.guide.todos.tour_views_text',
                'attach' => [['selector' => '.lt-tabs .lt-tabs-group', 'on' => 'bottom']],
            ],
            [
                'title' => 'help.guide.todos.tour_new_title',
                'text' => 'help.guide.todos.tour_new_text',
                'attach' => [['selector' => '.lt-tabs-actions .btn-group.pull-left', 'on' => 'bottom']],
            ],
            [
                'title' => 'help.guide.todos.tour_status_title',
                'text' => 'help.guide.todos.tour_status_text',
                'attach' => [
                    ['selector' => '.kanban-board-wrapper .column', 'on' => 'right'],
                    ['selector' => '.maincontentinner', 'on' => 'top'],
                ],
            ],
            [
                'title' => 'help.guide.todos.tour_filter_title',
                'text' => 'help.guide.todos.tour_filter_text',
                'attach' => [['selector' => '.lt-tabs .viewDropDown', 'on' => 'bottom']],
            ],
        ],
    ],
];
