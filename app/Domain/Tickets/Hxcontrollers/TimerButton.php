<?php

namespace Leantime\Domain\Tickets\Hxcontrollers;

use Leantime\Core\Controller\HtmxController;
use Leantime\Domain\Timesheets\Services\Timesheets;
use Symfony\Component\HttpFoundation\Response;

class TimerButton extends HtmxController
{
    protected static string $view = 'tickets::partials.timerButton';

    private Timesheets $timesheetService;

    /**
     * Controller constructor
     */
    public function init(Timesheets $timesheetService): void
    {
        $this->timesheetService = $timesheetService;
    }

    public function getStatus(): void
    {

        $params = $this->incomingRequest->query->all();

        $onTheClock = session()->exists('userdata') ? $this->timesheetService->isClocked(session('userdata.id')) : false;
        $this->tpl->assign('onTheClock', $onTheClock);
        $this->tpl->assign('parentTicketId', $params['request_parts'] ?? false);
    }

    public function getStatusButton(): void
    {
        $this->getStatus();
        $this->tpl->displayPartial('tickets::partials.timerButton');
    }

    /** The start / stop button in the title band of the to-do window. */
    public function getStatusWindow(): Response
    {
        $this->getStatus();

        // Returned, because without a response the controller answers with $view, the small button of the lists.
        return $this->tpl->displayPartial('tickets::partials.todoWindowTimer');
    }
}
