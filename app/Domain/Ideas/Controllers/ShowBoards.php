<?php

namespace Leantime\Domain\Ideas\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Domain\Ideas\Permissions\IdeasPermissions;
use Leantime\Domain\Ideas\Services\Ideas as IdeaService;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Symfony\Component\HttpFoundation\Response;

class ShowBoards extends Controller
{
    private IdeaService $ideaService;

    private ProjectService $projectService;

    /**
     * Initializes dependencies.
     */
    public function init(IdeaService $ideaService, ProjectService $projectService): void
    {
        $this->ideaService = $ideaService;
        $this->projectService = $projectService;

        session(['lastPage' => CURRENT_URL]);
        session(['lastIdeaView' => 'board']);
    }

    /**
     * Displays the idea boards view.
     *
     * @param  array  $params  Request parameters
     */
    #[RequiresPermission(IdeasPermissions::VIEW)]
    public function get(array $params): Response
    {
        $allCanvas = $this->ideaService->getAllBoards(session('currentProject'));
        $currentCanvasId = $this->resolveCurrentCanvasId($allCanvas, $params);

        $this->assignTemplateVars($currentCanvasId, $allCanvas);

        if (! isset($_GET['raw'])) {
            return $this->tpl->display('ideas.showBoards');
        }

        return new Response;
    }

    /**
     * Resolves the current canvas ID from session or request parameters.
     *
     * Auto-creates a default board (via the service) when the project has none.
     */
    private function resolveCurrentCanvasId(array &$allCanvas, array $params): int
    {
        if (! $allCanvas) {
            $currentCanvasId = $this->ideaService->ensureBoardExists(
                (int) session('currentProject'),
                (int) session('userdata.id'),
                $allCanvas
            );
            $allCanvas = $this->ideaService->getAllBoards(session('currentProject'));

            return $currentCanvasId;
        }

        if (session()->exists('currentIdeaCanvas')) {
            $currentCanvasId = session('currentIdeaCanvas');
        } else {
            $currentCanvasId = -1;
            session(['currentIdeaCanvas' => '']);
        }

        if (session('currentIdeaCanvas') == '') {
            $currentCanvasId = $allCanvas[0]['id'];
            session(['currentIdeaCanvas' => $currentCanvasId]);
        }

        if (isset($params['id'])) {
            $currentCanvasId = (int) $params['id'];
            session(['currentIdeaCanvas' => $currentCanvasId]);
        }

        return $currentCanvasId;
    }

    /**
     * Assigns common template variables.
     */
    private function assignTemplateVars(int $currentCanvasId, array $allCanvas): void
    {
        $this->tpl->assign('currentCanvas', $currentCanvasId);
        $this->tpl->assign('canvasLabels', $this->ideaService->getBoardLabels());
        $this->tpl->assign('allCanvas', $allCanvas);
        $this->tpl->assign('canvasItems', $this->ideaService->getBoardItems($currentCanvasId));
        $this->tpl->assign('users', $this->projectService->getUsersAssignedToProject(session('currentProject')));
    }
}
