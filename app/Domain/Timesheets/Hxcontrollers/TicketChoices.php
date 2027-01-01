<?php

declare(strict_types=1);

namespace Leantime\Domain\Timesheets\Hxcontrollers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\HtmxController;
use Leantime\Domain\Timesheets\Permissions\TimesheetsPermissions;
use Leantime\Domain\Timesheets\Services\Timesheets;

/**
 * Searches the to-do lists of My Timesheet and of a time entry, for people with more to-dos than
 * the lists start with. "projectId" narrows them to one project,
 * "clientId" (time entry) to the projects of one client.
 */
class TicketChoices extends HtmxController
{
    protected static string $view = 'timesheets::partials.ticketChoices';

    private Timesheets $timesheetService;

    public function init(Timesheets $timesheetService): void
    {
        $this->timesheetService = $timesheetService;
    }

    /**
     * To-dos for the new row in My Timesheet, leaving out the ones that have a row ("without").
     */
    #[RequiresPermission(TimesheetsPermissions::VIEW, global: true)]
    public function week(): void
    {
        $query = $this->incomingRequest->query;
        $without = array_values(array_filter(array_map(intval(...), explode(',', $query->getString('without')))));

        $this->show($this->timesheetService->getWeekTicketChoices($query->getInt('projectId'), $query->getString('term'), $without));
        $this->tpl->assign('withId', true);
    }

    /**
     * To-dos an existing time entry can move to.
     */
    #[RequiresPermission(TimesheetsPermissions::EDIT, global: true)]
    public function entry(): void
    {
        $query = $this->incomingRequest->query;

        $this->show($this->timesheetService->getEntryTicketChoices($query->getInt('projectId'), $query->getString('term'), clientId: $query->getInt('clientId')));
    }

    /**
     * @param  array{choices: object[], more: bool}  $found
     */
    private function show(array $found): void
    {
        $this->tpl->assign('choices', $found['choices']);
        $this->tpl->assign('more', $found['more']);
    }
}
