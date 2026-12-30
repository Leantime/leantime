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
    #[RequiresPermission(GoalcanvasPermissions::EDIT)]
    public function get(array $params): Response
    {
        $board = $this->goalService->getSingleCanvas((int) ($params['id'] ?? 0));
        if ($board === false) {
            return $this->tpl->displayPartial('errors.error404', responseCode: 404);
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

        // Only a board the dialog offers: never the board itself, which would double its goals.
        if (! in_array($sourceId, array_map('intval', array_column($this->otherBoards($board), 'id')), true)) {
            $this->tpl->setNotification($this->language->__('notification.merge_error'), 'error');

            return Frontcontroller::redirect(BASE_URL.'/goalcanvas/showCanvas/'.$boardId);
        }

        // mergeGoalBoard authorizes EDIT on this board's project and VIEW on the other's.
        $this->goalService->mergeGoalBoard($boardId, $sourceId);
        $this->tpl->setNotification($this->language->__('notification.board_merged'), 'success');

        return Frontcontroller::redirect(BASE_URL.'/goalcanvas/showCanvas/'.$boardId);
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
