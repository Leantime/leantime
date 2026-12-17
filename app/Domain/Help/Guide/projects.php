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
        ['title' => 'help.guide.projects.open', 'text' => 'help.guide.projects.open_where'],
        ['title' => 'help.guide.projects.star', 'text' => 'help.guide.projects.star_where'],
        ['title' => 'help.guide.projects.new', 'text' => 'help.guide.projects.new_where'],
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
