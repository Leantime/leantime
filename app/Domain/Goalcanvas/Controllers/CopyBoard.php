<?php

namespace Leantime\Domain\Goalcanvas\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Domain\Goalcanvas\Permissions\GoalcanvasPermissions;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas as GoalcanvasService;
use Symfony\Component\HttpFoundation\Response;

/**
 * The dialog that copies a goal board, with its goals, within its project.
 */
class CopyBoard extends Controller
{
    private GoalcanvasService $goalService;

    /**
     * Initializes dependencies.
     */
    public function init(GoalcanvasService $goalService): void
    {
        $this->goalService = $goalService;
    }

    /**
     * Displays the dialog that asks for the name of the copy.
     *
     * @param  array<string, mixed>  $params  Request parameters, `id` is the board
     */
    #[RequiresPermission(GoalcanvasPermissions::CREATE, entityScoped: true)]
    public function get(array $params): Response
    {
        $board = $this->goalService->getSingleCanvas((int) ($params['id'] ?? 0));
        if ($board === false) {
            return $this->tpl->displayPartial('errors.error404', responseCode: 404);
        }

        // The board's own project: another tab may have switched the session to a different one.
        if (! can(GoalcanvasPermissions::CREATE, (int) $board['projectId'])) {
            return $this->tpl->displayPartial('errors.error403', responseCode: 403);
        }

        $this->tpl->assign('board', $board);

        return $this->tpl->displayPartial('goalcanvas.copyBoardDialog');
    }

    /**
     * Copies the board and opens the copy.
     *
     * @param  array<string, mixed>  $params  Request parameters, `id` is the board
     */
    #[RequiresPermission(GoalcanvasPermissions::CREATE, entityScoped: true)]
    public function post(array $params): Response
    {
        $board = $this->goalService->getSingleCanvas((int) ($params['id'] ?? 0));
        if ($board === false) {
            return $this->tpl->display('errors.error404', responseCode: 404);
        }

        $boardId = (int) $board['id'];
        $projectId = (int) $board['projectId'];
        $title = trim((string) ($params['title'] ?? ''));

        $error = match (true) {
            $title === '' => 'notification.please_enter_title',
            $this->goalService->hasGoalBoardNamed($projectId, $title) => 'notification.board_exists',
            default => null,
        };

        if ($error !== null) {
            $this->tpl->setNotification($this->language->__($error), 'error');

            return Frontcontroller::redirect(BASE_URL.'/goalcanvas/showCanvas/'.$boardId.'?projectId='.$projectId);
        }

        // The project goes along in the address: another tab may have switched to a different one.
        // copyGoalBoard authorizes VIEW and CREATE against the board's real project.
        $newBoardId = $this->goalService->copyGoalBoard($boardId, $projectId, (int) session('userdata.id'), $title);
        $this->tpl->setNotification($this->language->__('notification.board_copied'), 'success');

        return Frontcontroller::redirect(BASE_URL.'/goalcanvas/showCanvas/'.$newBoardId.'?projectId='.$projectId);
    }
}
