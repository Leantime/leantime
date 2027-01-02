<?php

namespace Leantime\Domain\Ideas\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Comments\Support\SavesCommentEdits;
use Leantime\Domain\Ideas\Permissions\IdeasPermissions;
use Leantime\Domain\Ideas\Services\Ideas as IdeaService;

class IdeaDialog extends Controller
{
    use SavesCommentEdits;

    private IdeaService $ideaService;

    /**
     * init - initialize private variables
     */
    public function init(IdeaService $ideaService): void
    {
        $this->ideaService = $ideaService;
    }

    /**
     * get - handle get requests.
     */
    #[RequiresPermission(IdeasPermissions::VIEW)]
    public function get($params)
    {
        if (isset($params['id'])) {
            $canvasItem = $this->ideaService->getIdeaItem((int) $params['id']);
            $comments = $this->ideaService->getIdeaComments('idea', $canvasItem['id']);
            $this->tpl->assign('numComments', $this->ideaService->countIdeaComments('ideas', $canvasItem['id']));

        } else {

            $type = $params['type'] ?? 'idea';

            $canvasItem = $this->ideaService->getIdeaItem(null, $type);

            $comments = [];
        }

        $this->tpl->assign('comments', $comments);

        // Milestones are linked within the idea's own project (new ideas: the session project).
        $this->tpl->assign('milestones', $this->ideaService->getProjectMilestones((int) ($canvasItem['projectId'] ?? session('currentProject'))));
        $this->tpl->assign('canvasTypes', $this->ideaService->getCanvasTypes());
        $this->tpl->assign('canvasItem', $canvasItem);
        $this->tpl->assign('currentCanvas', (int) session('currentIdeaCanvas'));

        return $this->tpl->displayPartial('ideas.ideaDialog');
    }

    /**
     * post - handle post requests. Create/update/comment all defer to the service methods, which
     * authorize the correct verb (ideas.create / ideas.edit / comments.create) against the entity's
     * real project. Comment delete / milestone detach are fenced by the service
     * (removeIdeaComment = author-or-moderate; removeMilestone = edit).
     */
    #[RequiresPermission(IdeasPermissions::VIEW)]
    public function post($params)
    {
        if (isset($params['id']) && (isset($_POST['delComment']) || isset($_POST['removeMilestone']))) {
            // Delete comment
            if (isset($_POST['delComment'])) {
                $this->ideaService->removeIdeaComment((int) $_POST['delComment']);
                $this->tpl->setNotification($this->language->__('notifications.comment_deleted'), 'success', 'ideacomment_deleted');
            }

            // Delete milestone relationship
            if (isset($_POST['removeMilestone'])) {
                $this->ideaService->removeMilestone((int) $params['id']);
                $this->tpl->setNotification($this->language->__('notifications.milestone_detached'), 'success');
            }

            return Frontcontroller::redirect(BASE_URL.'/ideas/ideaDialog/'.(int) $params['id']);
        }

        if ($this->saveCommentEdit($params)) {
            return Frontcontroller::redirect(BASE_URL.'/ideas/ideaDialog/'.(int) $_GET['id']);
        }

        if (isset($params['comment'])) {
            if ($params['text'] != '') {
                $this->ideaService->addIdeaComment(
                    $params['text'],
                    (int) $_GET['id'],
                    $params['father'],
                    (int) session('currentProject'),
                    (int) session('userdata.id')
                );

                $this->tpl->setNotification($this->language->__('notifications.comment_create_success'), 'success');

                return Frontcontroller::redirect(BASE_URL.'/ideas/ideaDialog/'.(int) $_GET['id']);
            }
        }

        $id = $_GET['id'] ?? null;

        // changeItem is set for new or edited item changes.
        if (isset($params['changeItem'])) {
            if (isset($params['itemId']) && $params['itemId'] != '') {
                if (isset($params['description'])) {
                    $currentCanvasId = (int) ($params['canvasId'] ?? session('currentIdeaCanvas'));

                    $input = [
                        'box' => $params['box'],
                        'description' => $params['description'],
                        'status' => $params['status'],
                        'data' => $params['data'],
                        'tags' => $params['tags'],
                        'itemId' => $params['itemId'],
                        'canvasId' => $currentCanvasId,
                        'milestoneId' => $params['milestoneId'],
                        'newMilestone' => $params['newMilestone'] ?? '',
                        'existingMilestone' => $params['existingMilestone'] ?? '',
                    ];

                    // A new milestone is refused in a strategy or program (#4015); the idea is saved anyway.
                    try {
                        $this->ideaService->updateIdeaItem(
                            $input,
                            (int) session('currentProject'),
                            (int) session('userdata.id')
                        );
                    } catch (ValidationException $e) {
                        $this->tpl->setNotification($e->getMessage(), 'error');

                        return Frontcontroller::redirect(BASE_URL.'/ideas/ideaDialog/'.(int) $params['itemId']);
                    }

                    $comments = $this->ideaService->getIdeaComments('leancanvasitem', (int) $params['itemId']);
                    $this->tpl->assign(
                        'numComments',
                        $this->ideaService->countIdeaComments('leancanvasitem', (int) $params['itemId'])
                    );
                    $this->tpl->assign('comments', $comments);

                    $this->tpl->setNotification($this->language->__('notification.idea_edited'), 'success');

                    return Frontcontroller::redirect(BASE_URL.'/ideas/ideaDialog/'.(int) $params['itemId']);
                } else {
                    $this->tpl->setNotification($this->language->__('notification.please_enter_title'), 'error');

                    return Frontcontroller::redirect(BASE_URL.'/ideas/ideaDialog/');
                }
            } else {
                if (isset($_POST['description'])) {
                    $currentCanvasId = (int) ($params['canvasId'] ?? session('currentIdeaCanvas'));

                    $input = [
                        'box' => $params['box'],
                        'description' => $params['description'],
                        'status' => $params['status'],
                        'data' => $params['data'],
                        'canvasId' => $currentCanvasId,
                    ];

                    $id = $this->ideaService->createIdeaItem(
                        $input,
                        (int) session('currentProject'),
                        (int) session('userdata.id')
                    );

                    $this->tpl->setNotification($this->language->__('notification.idea_created'), 'success', 'idea_created');

                    return Frontcontroller::redirect(BASE_URL.'/ideas/ideaDialog/'.(int) $id);
                } else {
                    $this->tpl->setNotification($this->language->__('notification.please_enter_title'), 'error');

                    return Frontcontroller::redirect(BASE_URL.'/ideas/ideaDialog/');
                }
            }

        }

        $canvasItem = $this->ideaService->getRawIdeaItem($id !== null ? (int) $id : null);

        $this->tpl->assign('canvasTypes', $this->ideaService->getCanvasTypes());
        $this->tpl->assign('canvasItem', $canvasItem);

        return $this->tpl->displayPartial('ideas.ideaDialog');
    }

    /**
     * put - handle put requests
     */
    public function put($params) {}

    /**
     * delete - handle delete requests
     */
    public function delete($params) {}
}
