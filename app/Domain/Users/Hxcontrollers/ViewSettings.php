<?php

declare(strict_types=1);

namespace Leantime\Domain\Users\Hxcontrollers;

use Leantime\Core\Controller\HtmxController;
use Leantime\Domain\Users\Services\Users;
use Symfony\Component\HttpFoundation\Response;

/**
 * Remembers how a person left a chart: the timeframe of the project timelines and of the project list's.
 *
 * Not over JSON-RPC: API requests never write to the session (Core\Middleware\StartSession), so the page
 * went on using the old timeframe until the next sign-in. Only accepts POST, like Background.
 */
class ViewSettings extends HtmxController
{
    protected static string $view = 'users::partials.background';

    private const TIMEFRAME_VIEWS = ['roadmap', 'projectGantt'];

    private const TIMEFRAMES = ['Day', 'Week', 'Month'];

    private Users $userService;

    public function init(Users $userService): void
    {
        $this->userService = $userService;
    }

    public function save(): Response
    {
        if (! $this->incomingRequest->isMethod('POST')) {
            return $this->tpl->emptyResponse(405);
        }

        $view = $this->incomingRequest->request->get('view');
        $value = $this->incomingRequest->request->get('value');

        if (! in_array($view, self::TIMEFRAME_VIEWS, true) || ! in_array($value, self::TIMEFRAMES, true)) {
            return $this->tpl->emptyResponse(422);
        }

        $this->userService->updateUserSettings('views', $view, $value);

        return $this->tpl->emptyResponse();
    }
}
