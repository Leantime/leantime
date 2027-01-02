<?php

use Leantime\Core\Events\EventDispatcher;

EventDispatcher::addEventListener('leantime.domain.auth.*.userSignUpSuccess', function ($params): void {

    $userId = session('userdata.id');
    $userRole = session('userdata.role');

    $helperService = app()->make(\Leantime\Domain\Help\Services\Helper::class);
    $helperService->createDefaultProject($userId, $userRole);

});

// The help link in error messages (installer, updates, backups, email, plugins). See HelpLinks.
EventDispatcher::add_filter_listener('leantime.*.problemHelp', fn ($help, $params): string => $help.\Leantime\Core\Support\HelpLinks::forMessage(
    (string) ($params['problem'] ?? ''),
    ($params['format'] ?? '') === 'text'
));
