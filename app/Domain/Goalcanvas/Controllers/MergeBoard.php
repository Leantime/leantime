<?php

namespace Leantime\Domain\Goalcanvas\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Domain\Goalcanvas\Permissions\GoalcanvasPermissions;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas as GoalcanvasService;
use Symfony\Component\HttpFoundation\Response;

/**
 * The dialog that adds another board's goals to a goal board of the same project.
 */
class MergeBoard extends Controller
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
     * Displays the dialog that asks which board to add.
     *
     * @param  array<string, mixed>  $params  Request parameters, `id` is the board
     */
    #[RequiresPermission(GoalcanvasPermissions::EDIT, entityScoped: true)]
    public function get(array $params): Response
    {
        $board = $this->goalService->getSingleCanvas((int) ($params['id'] ?? 0));
        if ($board === false) {
            return $this->tpl->displayPartial('errors.error404', responseCode: 404);
        }

        // The board's own project: another tab may have switched the session to a different one.
        if (! can(GoalcanvasPermissions::EDIT, (int) $board['projectId'])) {
            return $this->tpl->displayPartial('errors.error403', responseCode: 403);
        }

        $this->tpl->assign('board', $board);
        $this->tpl->assign('otherBoards', $this->otherBoards($board));

        return $this->tpl->displayPartial('goalcanvas.mergeBoardDialog');
    }

    /**
     * Adds the chosen board's goals to this board.
     *
     * @param  array<string, mixed>  $params  Request parameters, `id` is the board
     */
    #[RequiresPermission(GoalcanvasPermissions::EDIT, entityScoped: true)]
    public function post(array $params): Response
    {
        $board = $this->goalService->getSingleCanvas((int) ($params['id'] ?? 0));
        if ($board === false) {
            return $this->tpl->display('errors.error404', responseCode: 404);
        }

        $boardId = (int) $board['id'];
        $sourceId = (int) ($params['sourceBoard'] ?? 0);

        // Only a board the dialog offers. mergeGoalBoard authorizes EDIT on this board's project and
        // VIEW on the other's.
        $offered = array_map(intval(...), array_column($this->otherBoards($board), 'id'));
        $merged = in_array($sourceId, $offered, true) && $this->goalService->mergeGoalBoard($boardId, $sourceId);

        $this->tpl->setNotification(
            $this->language->__($merged ? 'notification.board_merged' : 'notification.merge_error'),
            $merged ? 'success' : 'error'
        );

        // The project goes along: another tab may have switched to a different one.
        return Frontcontroller::redirect(BASE_URL.'/goalcanvas/showCanvas/'.$boardId.'?projectId='.(int) $board['projectId']);
    }

    /**
     * The other goal boards of the board's project.
     *
     * @param  array<string, mixed>  $board  The board to merge into
     * @return list<array<string, mixed>>
     */
    private function otherBoards(array $board): array
    {
        return array_values(array_filter(
            $this->goalService->getGoalBoards((int) $board['projectId']),
            static fn (array $other): bool => (int) $other['id'] !== (int) $board['id']
        ));
    }
}
