<?php

namespace Leantime\Domain\Tickets\Controllers;

use Illuminate\Contracts\Container\BindingResolutionException;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Sprints\Services\Sprints as SprintService;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Leantime\Domain\Timesheets\Services\Timesheets as TimesheetService;
use Leantime\Domain\Users\Services\Users as UserService;
use Symfony\Component\HttpFoundation\Response;

class NewTicket extends Controller
{
    private ProjectService $projectService;

    private TicketService $ticketService;

    private SprintService $sprintService;

    private TimesheetService $timesheetService;

    private UserService $userService;

    public function init(
        ProjectService $projectService,
        TicketService $ticketService,
        SprintService $sprintService,
        TimesheetService $timesheetService,
        UserService $userService
    ): void {
        $this->projectService = $projectService;
        $this->ticketService = $ticketService;
        $this->sprintService = $sprintService;
        $this->timesheetService = $timesheetService;
        $this->userService = $userService;

        if (! session()->exists('lastPage')) {
            session(['lastPage' => BASE_URL.'/tickets/showKanban/']);
        }
    }

    /**
     * The window for a new to-do. `milestone` preselects one of the project's milestones: a board that
     * shows one milestone sends it, so the new to-do appears there.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws BindingResolutionException
     */
    #[RequiresPermission(TicketsPermissions::CREATE)]
    public function get(array $params): Response
    {
        $allProjectMilestones = $this->ticketService->getAllMilestones(['sprint' => '', 'type' => 'milestone', 'currentProject' => session('currentProject')]);
        $milestoneId = (int) ($params['milestone'] ?? 0);

        $ticket = app()->make(TicketModel::class, [
            'values' => [
                'userLastname' => session('userdata.name'),
                'status' => 3,
                'projectId' => session('currentProject'),
                'sprint' => session('currentSprint') ?? '',
                'editorId' => session('userdata.id'),
                'milestoneid' => collect($allProjectMilestones)->contains('id', $milestoneId) ? $milestoneId : '',
            ],
        ]);

        $ticket->date = dtHelper()->userNow();

        $this->tpl->assign('ticket', $ticket);
        $parents = $this->ticketService->getParentChoices($ticket, (int) session('currentProject'));
        $this->tpl->assign('ticketParents', $parents['choices']);
        $this->tpl->assign('moreTicketParents', $parents['more']);
        $this->tpl->assign('statusLabels', $this->ticketService->getStatusLabels());
        $this->tpl->assign('ticketTypes', $this->ticketService->getTicketTypes());
        $this->tpl->assign('efforts', $this->ticketService->getEffortLabels());
        $this->tpl->assign('priorities', $this->ticketService->getPriorityLabels());

        $this->tpl->assign('milestones', $allProjectMilestones);
        $this->tpl->assign('sprints', $this->sprintService->getAllSprints(session('currentProject')));

        $this->tpl->assign('kind', $this->timesheetService->getLoggableHourTypes());
        $this->tpl->assign('ticketHours', 0);
        $this->tpl->assign('userHours', 0);

        $this->tpl->assign('timesheetsAllHours', 0);
        $this->tpl->assign('remainingHours', 0);

        $this->tpl->assign('userInfo', $this->userService->getUser(session('userdata.id')));
        $this->tpl->assign('users', $this->projectService->getUsersWithAccessToProject((int) session('currentProject')));

        $allAssignedprojects = $this->projectService->todoProjects($this->projectService->getProjectsUserHasAccessTo(session('userdata.id')));
        $this->tpl->assign('allAssignedprojects', $allAssignedprojects);

        return $this->tpl->displayPartial('tickets.newTicketModal');
    }

    /**
     * @throws BindingResolutionException
     */
    #[RequiresPermission(TicketsPermissions::CREATE)]
    public function post($params): Response
    {
        if (isset($params['saveTicket']) || isset($params['saveAndCloseTicket'])) {

            // With no project picked, addTicket() falls back to the open project; a strategy or
            // program is refused there (#4015) and the form comes back with the message.
            $errorMessage = null;
            try {
                $result = $this->ticketService->addTicket($params);
            } catch (ValidationException $e) {
                $errorMessage = $e->getClientMessage();
                $result = [];
            }

            if (is_array($result) === false) {
                $this->tpl->setNotification($this->language->__('notifications.ticket_saved'), 'success');

                if (isset($params['saveAndCloseTicket']) && $params['saveAndCloseTicket'] == 1) {
                    return Frontcontroller::redirect(BASE_URL.'/tickets/showTicket/'.$result.'?closeModal=1');
                } else {
                    return Frontcontroller::redirect(BASE_URL.'/tickets/showTicket/'.$result);
                }
            } else {
                $this->tpl->setNotification($errorMessage ?? $this->language->__($result['msg']), 'error');

                $ticket = app()->makeWith(TicketModel::class, ['values' => $params]);
                $ticket->userLastname = session('userdata.name');

                $this->tpl->assign('ticket', $ticket);
                $parents = $this->ticketService->getParentChoices($ticket, (int) session('currentProject'));
                $this->tpl->assign('ticketParents', $parents['choices']);
                $this->tpl->assign('moreTicketParents', $parents['more']);
                $this->tpl->assign('statusLabels', $this->ticketService->getStatusLabels());
                $this->tpl->assign('ticketTypes', $this->ticketService->getTicketTypes());
                $this->tpl->assign('efforts', $this->ticketService->getEffortLabels());
                $this->tpl->assign('priorities', $this->ticketService->getPriorityLabels());
                $this->tpl->assign('milestones', $this->ticketService->getAllMilestones(['sprint' => '', 'type' => 'milestone', 'currentProject' => session('currentProject')]));
                $this->tpl->assign('sprints', $this->sprintService->getAllSprints(session('currentProject')));

                $this->tpl->assign('kind', $this->timesheetService->getLoggableHourTypes());
                $this->tpl->assign('ticketHours', 0);
                $this->tpl->assign('userHours', 0);

                $this->tpl->assign('timesheetsAllHours', 0);
                $this->tpl->assign('remainingHours', 0);

                $this->tpl->assign('userInfo', $this->userService->getUser(session('userdata.id')));
                $this->tpl->assign('users', $this->projectService->getUsersWithAccessToProject((int) session('currentProject')));

                $allAssignedprojects = $this->projectService->todoProjects($this->projectService->getProjectsUserHasAccessTo(session('userdata.id')));
                $this->tpl->assign('allAssignedprojects', $allAssignedprojects);

                return $this->tpl->displayPartial('tickets.newTicketModal');
            }
        }

        return Frontcontroller::redirect(BASE_URL.'/tickets/newTicket');
    }
}
