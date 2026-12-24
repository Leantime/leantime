<?php

/**
 * Help guide entry for a project's To-Dos (Kanban, Table and List). See
 * Leantime\Domain\Help\Services\HelpGuide.
 */

use Leantime\Domain\Tickets\Permissions\TicketsPermissions;

return [
    'key' => 'todos',
    'routes' => ['tickets.showKanban', 'tickets.showAll', 'tickets.showList'],
    'title' => 'help.guide.todos.title',
    'items' => [
        ['title' => 'help.guide.todos.add', 'text' => 'help.guide.todos.add_text', 'check' => 'todos.exists', 'permission' => TicketsPermissions::CREATE,
            'target' => '.lt-tabs-actions .btn-group.pull-left', 'point' => 'help.guide.todos.add_point'],
        ['title' => 'help.guide.todos.move', 'text' => 'help.guide.todos.move_text', 'check' => 'todos.moved', 'permission' => TicketsPermissions::EDIT,
            // A drag step: from the first card to In Progress ({inProgressStatus}: the project's
            // first in-progress status that isn't Blocked). Without it: the first column that isn't
            // New, Blocked or Done, then the column after the first card.
            'source' => '.kanban-board-wrapper .contentInner .ticketBox',
            // No card to drag. Table and List have to-dos but no board: "Show me" points at the first
            // to-do's status there. Without any to-do, it points at New.
            'empty' => ['target' => [
                ['selector' => '.ticketTable .statusDropdown > a, .listStyleTable .statusDropdown > a', 'point' => 'help.guide.todos.move_point_status'],
                '.lt-tabs-actions .btn-group.pull-left',
            ], 'point' => 'help.guide.todos.move_point_empty'],
            'target' => [
                ['selector' => '.kanban-board-wrapper .row-fluid > .column:has(> .contentInner.status_{inProgressStatus})', 'point' => 'help.guide.todos.move_point_inprogress'],
                '.kanban-board-wrapper .row-fluid > .column:has(> .contentInner:not(.status_3):not(.status_1):not(.status_0):not(.status_-1))',
                '.kanban-board-wrapper .row-fluid > .column:has(.ticketBox) + .column',
            ],
            'point' => 'help.guide.todos.move_point',
            // The next column is off the screen (phones show one column): open the card instead.
            'far' => ['target' => '.kanban-board-wrapper .contentInner .ticketBox .kanbanCardContent h4 a', 'point' => 'help.guide.todos.move_point_far']],
        // Ticks on a visit to Table or List.
        ['title' => 'help.guide.todos.views', 'text' => 'help.guide.todos.views_text', 'check' => 'todos.views',
            'target' => '.lt-tabs .lt-tabs-group', 'point' => 'help.guide.todos.views_point'],
    ],
    'fits' => 'help.guide.todos.fits',
];
