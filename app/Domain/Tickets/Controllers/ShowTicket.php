<?php

namespace Leantime\Domain\Tickets\Controllers;

use Carbon\Carbon;
use Illuminate\Contracts\Container\BindingResolutionException;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Domain\Comments\Services\Comments as CommentService;
use Leantime\Domain\Comments\Support\SavesCommentEdits;
use Leantime\Domain\Files\Services\Files as FileService;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Sprints\Services\Sprints as SprintService;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Leantime\Domain\Timesheets\Services\Timesheets as TimesheetService;
use Leantime\Domain\Users\Services\Users as UserService;
use Symfony\Component\HttpFoundation\Response;

class ShowTicket extends Controller
{
    use SavesCommentEdits;

    private ProjectService $projectService;

    private TicketService $ticketService;

    private SprintService $sprintService;

    private FileService $fileService;

    private CommentService $commentService;

    private TimesheetService $timesheetService;

    private UserService $userService;

    public function init(
        ProjectService $projectService,
        TicketService $ticketService,
        SprintService $sprintService,
        FileService $fileService,
        CommentService $commentService,
        TimesheetService $timesheetService,
        UserService $userService
    ): void {
        $this->projectService = $projectService;
        $this->ticketService = $ticketService;
        $this->sprintService = $sprintService;
        $this->fileService = $fileService;
        $this->commentService = $commentService;
        $this->timesheetService = $timesheetService;
        $this->userService = $userService;

        if (session()->exists('lastPage') === false) {
            session(['lastPage' => BASE_URL.'/tickets/showKanban']);
        }
    }

    /**
     * @throws BindingResolutionException
     */
    public function get($params): Response
    {
        if (! isset($params['id'])) {
            return $this->tpl->display('errors.error400', responseCode: 400);
        }

        $id = (int) ($params['id']);
        $ticket = $this->ticketService->getTicket($id);

        if ($ticket === false) {
            return $this->noAccess();
        }

        // Opened as a page (a direct link), the to-do's project becomes the current project. Opened
        // in a window (the modal, or the board's preload, loads it in the background), the page behind keeps its project, so
        // closing the window leaves the person where they were. Everything below reads the to-do's
        // own project, never the session's.
        if (! $this->loadedInBackground() && (int) session('currentProject') !== (int) $ticket->projectId) {
            $this->projectService->changeCurrentSessionProject($ticket->projectId);

            return Frontcontroller::redirect(BASE_URL.'/tickets/showTicket/'.$id);
        }

        $ticketProjectId = (int) $ticket->projectId;

        // Delete Subtask
        if (isset($params['delSubtask'])) {

        }

        $this->tpl->assign('ticket', $ticket);
        $parents = $this->ticketService->getParentChoices($ticket, $ticketProjectId);
        $this->tpl->assign('ticketParents', $parents['choices']);
        $this->tpl->assign('moreTicketParents', $parents['more']);
        $this->tpl->assign('statusLabels', $this->ticketService->getStatusLabels($ticketProjectId));
        $this->tpl->assign('ticketTypes', $this->ticketService->getTicketTypes());
        $this->tpl->assign('ticketTypeIcons', $this->ticketService->getTypeIcons());
        $this->tpl->assign('efforts', $this->ticketService->getEffortLabels());
        $this->tpl->assign('priorities', $this->ticketService->getPriorityLabels());

        $allProjectMilestones = $this->ticketService->getAllMilestones([
            'sprint' => '',
            'type' => 'milestone',
            'currentProject' => $ticketProjectId,
        ]);
        $this->tpl->assign('milestones', $allProjectMilestones);
        $this->tpl->assign('sprints', $this->sprintService->getAllSprints($ticketProjectId));

        $this->tpl->assign('kind', $this->timesheetService->getLoggableHourTypes());
        $this->tpl->assign('ticketHours', $this->timesheetService->getLoggedHoursForTicketByDate($id));
        $this->tpl->assign('hoursPerDay', $this->timesheetService->getHoursPerDayForTicket($id));
        $this->tpl->assign('userHours', $this->timesheetService->getUsersTicketHours($id, session('userdata.id')));

        $this->tpl->assign('timesheetsAllHours', $this->timesheetService->getSumLoggedHoursForTicket($id));
        $this->tpl->assign('subtaskHours', $this->ticketService->getSubtaskHourTotals($id));
        $this->tpl->assign('remainingHours', $this->timesheetService->getRemainingHours($ticket));

        $this->tpl->assign('userInfo', $this->userService->getUser(session('userdata.id')));
        $this->tpl->assign('users', $this->projectService->getUsersWithAccessToProject($ticketProjectId));

        $projectData = $this->projectService->getProject($ticket->projectId);
        $this->tpl->assign('projectData', $projectData);

        $comments = $this->commentService->getComments('ticket', $id);

        $this->tpl->assign('numComments', count($comments));
        $this->tpl->assign('comments', $comments);

        $files = $this->fileService->getFilesByModule('ticket', $id);
        $this->tpl->assign('numFiles', count($files));
        $this->tpl->assign('files', $files);

        $this->tpl->assign('onTheClock', $this->timesheetService->isClocked(session('userdata.id')));

        // A time entry that was refused is filled in again, once.
        $this->tpl->assign('timesheetValues', array_merge([
            'kind' => '',
            'date' => Carbon::now(session('usersettings.timezone'))->setTimezone('UTC'),
            'hours' => '',
            'description' => '',
        ], session()->pull('refusedTimeEntry.'.$id, [])));

        // TODO: Refactor thumbnail generation in file manager
        $this->tpl->assign('imgExtensions', ['jpg', 'jpeg', 'png', 'gif', 'psd', 'bmp', 'tif', 'thm', 'yuv']);

        // Only projects hold to-dos (#4015); the to-do's own project stays so saving doesn't move it.
        $allAssignedprojects = $this->projectService->todoProjects(
            $this->projectService->getProjectsUserHasAccessTo(session('userdata.id')),
            (int) $ticket->projectId,
        );
        $this->tpl->assign('allAssignedprojects', $allAssignedprojects);
        $this->tpl->assign('projectHoldsTodos', $this->projectService->canHoldTodos((int) $ticket->projectId));

        return $this->tpl->displayPartial('tickets.showTicketModal');
    }

    /**
     * @throws BindingResolutionException
     */
    public function post($params): Response
    {
        if (! isset($_GET['id'])) {
            return $this->tpl->display('errors.error400', responseCode: 400);
        }

        $tab = '';
        $id = (int) ($_GET['id']);
        $ticket = $this->ticketService->getTicket($id);

        if ($ticket === false) {
            return $this->noAccess();
        }

        // Delete file
        if (isset($_POST['delFile'])) {
            if ($this->fileService->deleteFile($_POST['delFile'])) {
                $this->tpl->setNotification($this->language->__('notifications.file_deleted'), 'success');
            } else {
                $this->tpl->setNotification($this->language->__('notifications.file_deleted_error'), 'error');
            }

            return Frontcontroller::redirect(BASE_URL.'/tickets/showTicket/'.$id.'#files');
        }

        // Delete comment
        if (isset($_POST['delComment'])) {
            if ($this->commentService->deleteComment((int) $_POST['delComment'])) {
                $this->tpl->setNotification($this->language->__('notifications.comment_deleted'), 'success');
            } else {
                $this->tpl->setNotification($this->language->__('notifications.comment_deleted_error'), 'error');
            }

            return Frontcontroller::redirect(BASE_URL.'/tickets/showTicket/'.$id);
        }

        // Upload File
        if (isset($params['upload'])) {
            if ($this->fileService->upload($_FILES, 'ticket', $id, $ticket)) {
                $this->tpl->setNotification($this->language->__('notifications.file_upload_success'), 'success');
            } else {
                $this->tpl->setNotification($this->language->__('notifications.file_upload_error'), 'error');
            }

            $tab = '#files';
        }

        // Add or edit a comment
        if ($this->saveCommentEdit($params)) {
            $tab = '#comment';
        } elseif (isset($params['comment']) && isset($params['text']) && $params['text'] != '') {
            if ($this->commentService->addComment($_POST, 'ticket', $id, $ticket)) {
                $this->tpl->setNotification($this->language->__('notifications.comment_create_success'), 'success');
            } else {
                $this->tpl->setNotification($this->language->__('notifications.comment_create_error'), 'error');
            }

            $tab = '#comment';
        }

        if ($tab === '#comment') {
            // Comment forms are nested in the ticket form, so saveTicket is also
            // present on comment requests. Do not save unchanged ticket fields.
            return Frontcontroller::redirect(BASE_URL.'/tickets/showTicket/'.$id.$tab);
        }

        // Log time
        if (isset($params['saveTimes'])) {
            $hours = TimesheetService::typedHours($params['hours'] ?? '');

            if ($hours === '') {
                $typed = array_intersect_key($params, array_flip(['kind', 'date', 'hours', 'description']));
                session(['refusedTimeEntry.'.$id => array_filter($typed, 'is_string')]);
                $this->tpl->setNotification($this->language->__('notifications.time_logged_error_no_hours'), 'error');
                $tab = '#timesheet';
            } else {
                try {
                    $this->timesheetService->logTime($id, ['hours' => $hours] + $params);
                    $this->tpl->setNotification($this->language->__('notifications.time_logged_success'), 'success');
                } catch (\Exception $e) {
                    $this->tpl->setNotification($e->getMessage(), 'error');
                }
            }
        }

        // Save Ticket
        if (isset($params['saveTicket']) || isset($params['saveAndCloseTicket'])) {
            //            $params['projectId'] = $ticket->projectId;
            $params['id'] = $id;

            $result = $this->ticketService->updateTicket($params);

            if ($result === true) {
                $this->tpl->setNotification($this->language->__('notifications.ticket_saved'), 'success');
            } else {
                $this->tpl->setNotification($this->language->__($result['msg']), 'error');
            }

            if (isset($params['saveAndCloseTicket']) && $params['saveAndCloseTicket'] == 1) {
                return Frontcontroller::redirect(BASE_URL.'/tickets/showTicket/'.$id.'?closeModal=1');
            }
        }

        return Frontcontroller::redirect(BASE_URL.'/tickets/showTicket/'.$id.''.$tab);
    }

    /**
     * getTicket() gives the same answer for a to-do that doesn't exist and one the person may not
     * see, so this page does too: it doesn't tell which ids exist.
     */
    private function noAccess(): Response
    {
        return $this->loadedInBackground()
            ? $this->tpl->displayPartial('errors.error403', responseCode: 403)
            : $this->tpl->display('errors.error403', responseCode: 403);
    }

    /**
     * Whether the request loads in the background (the modal's jQuery request, or an htmx request
     * such as the board's hover preload) rather than as a page.
     */
    private function loadedInBackground(): bool
    {
        return $this->incomingRequest->ajax() || $this->incomingRequest->isHtmxRequest();
    }
}
