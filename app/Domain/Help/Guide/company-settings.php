<?php

/**
 * Help guide entry for Company settings (admins and owners). See
 * Leantime\Domain\Help\Services\HelpGuide.
 */
return [
    'key' => 'company-settings',
    'routes' => ['setting.editCompanySettings'],
    'title' => 'help.guide.company.title',
    // For the whole workspace: its name, its logo and its people (PageChecklist::WORKSPACE).
    'items' => [
        ['title' => 'help.guide.company.name', 'text' => 'help.guide.company.name_text', 'check' => 'company.name',
            'target' => '#companyName', 'point' => 'help.guide.company.name_point'],
        ['title' => 'help.guide.company.logo', 'text' => 'help.guide.company.logo_text', 'check' => 'company.logo',
            // The "Select file" button (the crop area above it is empty until a file is picked).
            'target' => '.fileupload .btn-file', 'point' => 'help.guide.company.logo_point'],
        ['title' => 'help.guide.company.team', 'text' => 'help.guide.company.team_text', 'check' => 'company.team',
            'target' => '.leftmenu a[href$="/users/showAll"]', 'point' => 'help.guide.company.team_point'],
    ],
    'fits' => 'help.guide.company.fits',
];
