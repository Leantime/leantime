<?php

/**
 * Help guide entry for a project's Goals. See Leantime\Domain\Help\Services\HelpGuide.
 */
return [
    'key' => 'goals',
    'routes' => ['goalcanvas.dashboard', 'goalcanvas.showCanvas'],
    'title' => 'help.guide.goals.title',
    'lead' => 'help.guide.goals.lead',
    'items' => [
        ['title' => 'help.guide.goals.add', 'text' => 'help.guide.goals.add_text', 'check' => 'goals.exists',
            'target' => '.lt-section-hd-actions .btn-primary', 'point' => 'help.guide.goals.add_point'],
        ['title' => 'help.guide.goals.track', 'text' => 'help.guide.goals.track_text', 'check' => 'goals.tracked',
            'target' => '.ticketBox', 'point' => 'help.guide.goals.track_point'],
        ['title' => 'help.guide.goals.link', 'text' => 'help.guide.goals.link_text', 'check' => 'goals.linked',
            'target' => '.ticketBox', 'point' => 'help.guide.goals.link_point'],
    ],
    'fits' => 'help.guide.goals.fits',
    'tour' => [
        'stops' => [
            [
                'title' => 'help.guide.goals.tour_progress_title',
                'text' => 'help.guide.goals.tour_progress_text',
                'attach' => [['selector' => '.bigNumberBox', 'on' => 'bottom']],
            ],
            [
                'title' => 'help.guide.goals.tour_new_title',
                'text' => 'help.guide.goals.tour_new_text',
                'attach' => [['selector' => '.lt-section-hd-actions .btn-primary', 'on' => 'left']],
            ],
            [
                'title' => 'help.guide.goals.tour_card_title',
                'text' => 'help.guide.goals.tour_card_text',
                'attach' => [['selector' => '.ticketBox', 'on' => 'top']],
            ],
        ],
    ],
];
