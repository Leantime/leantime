<?php

/**
 * Help guide entry for a project's Goals. See Leantime\Domain\Help\Services\HelpGuide.
 */

use Leantime\Domain\Goalcanvas\Permissions\GoalcanvasPermissions;

return [
    'key' => 'goals',
    'routes' => ['goalcanvas.dashboard', 'goalcanvas.showCanvas'],
    'title' => 'help.guide.goals.title',
    'items' => [
        ['title' => 'help.guide.goals.add', 'text' => 'help.guide.goals.add_text', 'check' => 'goals.exists', 'permission' => GoalcanvasPermissions::CREATE,
            // The dashboard's "Create new goal", the board's "Add new goal", or a new board when there's none.
            'target' => ['.lt-section-hd-actions .btn-primary', '.lt-tabs-actions #goal', '.addCanvasLink'],
            'point' => 'help.guide.goals.add_point'],
        ['title' => 'help.guide.goals.track', 'text' => 'help.guide.goals.track_text', 'check' => 'goals.tracked', 'permission' => GoalcanvasPermissions::EDIT,
            'target' => '.ticketBox', 'point' => 'help.guide.goals.track_point'],
        ['title' => 'help.guide.goals.link', 'text' => 'help.guide.goals.link_text', 'check' => 'goals.linked', 'permission' => GoalcanvasPermissions::EDIT,
            'target' => '.ticketBox', 'point' => 'help.guide.goals.link_point'],
    ],
    'fits' => 'help.guide.goals.fits',
];
