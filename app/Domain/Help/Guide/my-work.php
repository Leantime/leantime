<?php

/**
 * Help guide entry for My Work (the dashboard home). See Leantime\Domain\Help\Services\HelpGuide.
 */

use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Leantime\Domain\Timesheets\Permissions\TimesheetsPermissions;

return [
    'key' => 'my-work',
    'routes' => ['dashboard.home'],
    'title' => 'help.guide.my_work.title',
    'items' => [
        // The Getting started steps: they tick themselves (OnboardingProgress).
        // 'target': what "Show me" points at on this page; 'point': the arrow's words.
        ['title' => 'help.guide.steps.todo', 'text' => 'help.guide.steps.todo_text', 'check' => 'mywork.todo',
            'permission' => TicketsPermissions::CREATE, 'anyProject' => true,
            // Invited people (who can't add users) start from what's assigned to them.
            'title_invited' => 'help.guide.steps.todo_invited', 'text_invited' => 'help.guide.steps.todo_text_invited',
            'target' => '#yourToDoContainer [data-lt-add-toggle]', 'point' => 'help.guide.coach.text'],
        // A drag step: "Show me" rings a to-do (source) and today in the calendar (target), with an
        // arrow between them. Targets are tried in order.
        ['title' => 'help.guide.steps.plan', 'text' => 'help.guide.steps.plan_text_calendar', 'check' => 'mywork.plan',
            'permission' => TicketsPermissions::EDIT, 'anyProject' => true,
            'text_planner' => 'help.guide.steps.plan_text_planner',
            // With one open to-do, the sentence asks for one more.
            'text_one' => 'help.guide.steps.plan_text_one',
            // A to-do, not the milestone it may be nested under: planning a milestone doesn't count.
            'source' => '#yourToDoContainer .draggable-todo:not([data-item-type="milestone"])',
            // Nothing to drag yet: "Show me" points at the + instead.
            'empty' => ['target' => '#yourToDoContainer [data-lt-add-toggle]', 'point' => 'help.guide.steps.plan_point_empty'],
            'target' => ['#calendar .fc-timegrid-col.fc-day-today', '#calendar .fc-daygrid-day.fc-day-today', '#calendar .fc-view-harness', '#widget_wrapper_calendar'],
            'point' => 'help.guide.steps.plan_point', 'point_planner' => 'help.guide.steps.plan_point_planner',
            // The calendar is off the screen (it's far below My To-Dos on a phone): open the to-do instead.
            'far' => ['target' => '#yourToDoContainer .draggable-todo:not([data-item-type="milestone"]) .ticket-title strong a', 'point' => 'help.guide.steps.plan_point_far']],
        ['title' => 'help.guide.steps.timer', 'text' => 'help.guide.steps.timer_text', 'check' => 'mywork.timer',
            'permission' => TimesheetsPermissions::CREATE,
            // Phones hide the play button on the card: it's in the to-do's menu there.
            'target' => [
                '#yourToDoContainer .timerContainer .fa-circle-play',
                ['selector' => '#yourToDoContainer .draggable-todo:not([data-item-type="milestone"]) .inlineDropDownContainer > a', 'point' => 'help.guide.steps.timer_point_menu'],
            ],
            'point' => 'help.guide.steps.timer_point'],
    ],
    'fits' => 'help.guide.my_work.fits',
];
