<?php

namespace Leantime\Domain\Tickets\Controllers;

use Illuminate\Container\EntryNotFoundException;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Comments\Services\Comments as CommentService;
use Leantime\Domain\Comments\Support\SavesCommentEdits;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;

class EditMilestone extends Controller
{
    use SavesCommentEdits;

    private TicketService $ticketService;

    private CommentService $commentsService;

    private ProjectService $projectService;

    /**
     * init - initialize private variables
     */
    public function init(
        TicketService $ticketService,
        CommentService $commentsService,
        ProjectService $projectService
    ): void {
        $this->ticketService = $ticketService;
        $this->commentsService = $commentsService;
        $this->projectService = $projectService;
    }

    /**
     * get - handle get requests
     */
    public function get($params)
    {
        if (isset($params['id'])) {
            $milestone = $this->ticketService->getMilestone((int) $params['id']);

            if ($milestone === false || ! isset($milestone->id)) {
                $this->tpl->setNotification($this->language->__('notifications.could_not_find_milestone'), 'error');

                return Frontcontroller::redirect(BASE_URL.'/tickets/roadmap/');
            }

            // Opened as a page (a direct link), the milestone's project becomes the current project.
            // Opened in a window, the page behind keeps its project (see ShowTicket).
            if (! $this->loadedInBackground() && (int) session('currentProject') !== (int) $milestone->projectId) {
                $this->projectService->changeCurrentSessionProject($milestone->projectId);

                return Frontcontroller::redirect(BASE_URL.'/tickets/editMilestone/'.$milestone->id);
            }

            $comments = $this->commentsService->getComments('ticket', $params['id']);
        } else {
            $milestone = $this->ticketService->getNewMilestone();
            $comments = [];
        }

        // Only projects hold milestones (#4015); the milestone's own project stays so saving doesn't move it.
        $allAssignedprojects = $this->projectService->todoProjects(
            // Everything the user can open, like the to-do form: a shared project the user isn't
            // assigned to must stay listed, or saving would move the milestone out of it.
            $this->projectService->getProjectsUserHasAccessTo(session('userdata.id')),
            isset($milestone->projectId) ? (int) $milestone->projectId : null,
        );
        $this->tpl->assign('allAssignedprojects', $allAssignedprojects);
        $this->tpl->assign('projectHoldsTodos', empty($milestone->projectId) || $this->projectService->canHoldTodos((int) $milestone->projectId));

        // The milestone's own project; a new milestone starts in the current project.
        $milestoneProjectId = ! empty($milestone->projectId) ? (int) $milestone->projectId : (int) session('currentProject');

        $this->tpl->assign('statusLabels', $this->ticketService->getStatusLabels($milestoneProjectId));
        $this->tpl->assign('comments', $comments);

        $allProjectMilestones = $this->ticketService->getAllMilestones(['sprint' => '', 'type' => 'milestone', 'currentProject' => $milestoneProjectId]);
        $this->tpl->assign('milestones', $allProjectMilestones);
        $this->tpl->assign('users', $this->projectService->getUsersWithAccessToProject($milestoneProjectId));
        $this->tpl->assign('milestone', $milestone);
        $this->tpl->assign('percentDone', $this->percentDone($milestone));

        return $this->tpl->displayPartial('tickets.milestoneDialog');
    }

    /**
     * post - handle post requests
     */
    public function post($params)
    {
        // If ID is set its an update
        if (isset($_GET['id']) && (int) $_GET['id'] > 0) {
            $params['id'] = (int) $_GET['id'];

            // Delete comment (POST only: it changes data)
            if (isset($_POST['delComment'])) {
                if ($this->commentsService->deleteComment((int) $_POST['delComment'])) {
                    $this->tpl->setNotification($this->language->__('notifications.comment_deleted'), 'success');
                }

                return Frontcontroller::redirect(BASE_URL.'/tickets/editMilestone/'.$params['id']);
            }

            if ($this->saveCommentEdit($params)) {
                return Frontcontroller::redirect(BASE_URL.'/tickets/editMilestone/'.$params['id']);
            }

            if (isset($params['comment'])) {
                $milestone = $this->ticketService->getMilestone($params['id']);

                if ($this->ticketService->addMilestoneComment($params, $milestone)) {
                    $this->tpl->setNotification($this->language->__('notifications.comment_added_successfully'), 'success');
                } else {
                    $this->tpl->setNotification($this->language->__('notifications.problem_saving_your_comment'), 'error');
                }

                return Frontcontroller::redirect(BASE_URL.'/tickets/editMilestone/'.$params['id']);
            }

            if (isset($params['headline'])) {
                if ($this->ticketService->updateMilestoneFromDialog($params)) {
                    $this->tpl->setNotification($this->language->__('notification.milestone_edited_successfully'), 'success');

                    return Frontcontroller::redirect(BASE_URL.'/tickets/editMilestone/'.$params['id'].'?closeModal=1');
                }

                $this->tpl->setNotification($this->language->__('notification.saving_milestone_error'), 'error');

                return Frontcontroller::redirect(BASE_URL.'/tickets/editMilestone/'.$params['id']);
            }

            return Frontcontroller::redirect(BASE_URL.'/tickets/editMilestone/'.$params['id']);
        }

        try {
            $result = $this->ticketService->createMilestoneFromDialog($params);
        } catch (ValidationException $e) {
            // E.g. a strategy or program as the project (#4015).
            $this->tpl->setNotification($e->getClientMessage(), 'error');

            return Frontcontroller::redirect(BASE_URL.'/tickets/editMilestone/');
        }

        if (is_numeric($result)) {
            $this->tpl->setNotification($this->language->__('notification.milestone_created_successfully'), 'success');

            return Frontcontroller::redirect(BASE_URL.'/tickets/editMilestone/'.$result.'?closeModal=1');
        }

        $this->tpl->setNotification($this->language->__('notification.saving_milestone_error'), 'error');

        return Frontcontroller::redirect(BASE_URL.'/tickets/editMilestone/');
    }

    /**
     * put - handle put requests
     */
    public function put($params) {}

    /**
     * delete - handle delete requests
     */
    public function delete($params) {}

    /**
     * Whole percents done, as on the timeline. 0 for a new milestone, and for a person who can see the
     * milestone but not count its to-dos: the window opens without a bar.
     */
    private function percentDone(object $milestone): int
    {
        if (empty($milestone->id)) {
            return 0;
        }

        try {
            return (int) round($this->ticketService->getMilestoneProgress((int) $milestone->id));
        } catch (EntryNotFoundException) {
            return 0;
        }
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
