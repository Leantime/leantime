<?php

/**
 * Help guide entry for the Project Hub. See Leantime\Domain\Help\Services\HelpGuide.
 */
return [
    'key' => 'projects',
    'routes' => ['projects.showMy'],
    'title' => 'help.guide.projects.title',
    'lead' => 'help.guide.projects.lead',
    'items' => [
        ['title' => 'help.guide.projects.open', 'text' => 'help.guide.projects.open_text', 'check' => 'projects.opened',
            'target' => '.projectBox', 'point' => 'help.guide.projects.open_point'],
        ['title' => 'help.guide.projects.star', 'text' => 'help.guide.projects.star_text', 'check' => 'projects.starred',
            'target' => '.projectBox .favoriteStar', 'point' => 'help.guide.projects.star_point'],
        ['title' => 'help.guide.projects.new', 'text' => 'help.guide.projects.new_text', 'check' => 'projects.second',
            'target' => '.bigProjectSelector', 'point' => 'help.guide.projects.new_point'],
    ],
    'fits' => 'help.guide.projects.fits',
    'tour' => [
        'stops' => [
            [
                'title' => 'help.guide.projects.tour_card_title',
                'text' => 'help.guide.projects.tour_card_text',
                'attach' => [['selector' => '.projectBox', 'on' => 'bottom']],
            ],
            [
                'title' => 'help.guide.projects.tour_star_title',
                'text' => 'help.guide.projects.tour_star_text',
                'attach' => [['selector' => '.projectBox .favoriteStar', 'on' => 'left']],
            ],
            [
                'title' => 'help.guide.projects.tour_menu_title',
                'text' => 'help.guide.projects.tour_menu_text',
                'attach' => [['selector' => '.bigProjectSelector', 'on' => 'bottom']],
            ],
        ],
    ],
];
