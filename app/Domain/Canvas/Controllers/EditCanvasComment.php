<?php

/**
 * editCanvasComment class - Generic canvas controller / Edit Comments
 */

namespace Leantime\Domain\Canvas\Controllers;

use Illuminate\Support\Str;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Domain\Blueprints\Permissions\BlueprintsPermissions;
use Leantime\Domain\Blueprints\Services\Blueprints as BlueprintsService;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Comments\Services\Comments as CommentService;
use Leantime\Domain\Comments\Support\SavesCommentEdits;
use Leantime\Domain\Notifications\Models\Notification as NotificationModel;
use Leantime\Domain\Projects\Services\Projects as ProjectService;

class EditCanvasComment extends Controller
{
    use SavesCommentEdits;

    /**
     * Constant that must be redefined
     */
    protected const CANVAS_NAME = '??';

    private CommentRepository $commentsRepo;

    private ProjectService $projectService;

    private BlueprintsService $blueprintsService;

    private object $canvasRepo;

    /**
     * init - initialize private variables
     */
    public function init(
        CommentRepository $commentsRepo,
        ProjectService $projectService
    ) {
        $this->commentsRepo = $commentsRepo;
        $this->projectService = $projectService;
        $this->blueprintsService = app()->make(BlueprintsService::class);

        $canvasName = Str::studly(static::CANVAS_NAME).'canvas';
        $repoName = app()->getNamespace()."Domain\\$canvasName\\Repositories\\$canvasName";
        $this->canvasRepo = app()->make($repoName);
    }

    /**
     * get - handle get requests
     */
    #[RequiresPermission(BlueprintsPermissions::VIEW, entityScoped: true)]
    public function get($params)
    {
        $canvasType = static::CANVAS_NAME.'canvas';

        $canvasTypes = $this->canvasRepo->getCanvasTypes();
        if (isset($params['id'])) {
            // Resolve + VIEW-authorize the item against its real project first.
            $canvasItem = $this->blueprintsService->getCanvasItem((int) $params['id'], $canvasType);
            if (! $canvasItem) {
                return $this->tpl->displayPartial('errors.error404');
            }

            $comments = $this->commentsRepo->getComments(static::CANVAS_NAME.'canvasitem', $canvasItem['id']);
            $this->tpl->assign('numComments', $this->commentsRepo->countComments(static::CANVAS_NAME.'canvasitem', $canvasItem['id']));
        } else {
            if (isset($params['type'])) {
                $type = strip_tags($params['type']);
            } else {
                $type = array_key_first($canvasTypes);
            }

            $canvasItem = [
                'id' => '',
                'box' => $type,
                'description' => '',
                'status' => array_key_first($this->canvasRepo->getStatusLabels()),
                'relates' => array_key_first($this->canvasRepo->getRelatesLabels()),
                'assumptions' => '',
                'data' => '',
                'conclusion' => '',
                'milestoneHeadline' => '',
                'milestoneId' => '',
            ];

            $comments = [];
        }

        $this->tpl->assign('comments', $comments);

        $this->tpl->assign('canvasTypes', $canvasTypes);
        $this->tpl->assign('canvasItem', $canvasItem);

        return $this->tpl->displayPartial(static::CANVAS_NAME.'canvas.canvasComment');
    }

    /**
     * post - handle post requests
     */
    #[RequiresPermission(BlueprintsPermissions::EDIT, entityScoped: true)]
    public function post($params)
    {
        $canvasType = static::CANVAS_NAME.'canvas';

        // Delete comment (POST only: it changes data) — only when it belongs to THIS gated
        // item (module + moduleId).
        if (isset($_POST['delComment']) && isset($params['id'])) {
            $canvasItem = $this->blueprintsService->getCanvasItem((int) $params['id'], $canvasType);
            if (! $canvasItem) {
                return $this->tpl->displayPartial('errors.error404');
            }

            $commentId = (int) ($_POST['delComment']);
            $comment = $this->commentsRepo->getComment($commentId);
            if ($comment !== false
                && (string) $comment['module'] === static::CANVAS_NAME.'canvasitem'
                && (int) $comment['moduleId'] === (int) $canvasItem['id']) {
                // Through the service: author-or-moderator check on top of the item binding.
                if (app()->make(CommentService::class)->deleteComment($commentId)) {
                    $this->tpl->setNotification($this->language->__('notifications.comment_deleted'), 'success', strtoupper(static::CANVAS_NAME).'canvascomment_deleted');
                }
            }

            return Frontcontroller::redirect(BASE_URL.'/'.static::CANVAS_NAME.'canvas/editCanvasComment/'.(int) $canvasItem['id']);
        }

        if (isset($params['changeItem'])) {
            if (isset($params['itemId']) && $params['itemId'] != '') {
                if (isset($params['description']) && ! empty($params['description'])) {
                    $currentCanvasId = (int) session('current'.strtoupper(static::CANVAS_NAME).'Canvas');

                    $canvasItem = [
                        'box' => $params['box'],
                        'author' => session('userdata.id'),
                        'description' => $params['description'],
                        'status' => $params['status'],
                        'relates' => $params['relates'],
                        'assumptions' => $params['assumptions'],
                        'data' => $params['data'],
                        'conclusion' => $params['conclusion'],
                        'itemId' => $params['itemId'],
                        'id' => $params['itemId'],
                        'canvasId' => $currentCanvasId,
                        'milestoneId' => $params['milestoneId'],
                        'dependentMilstone' => '',
                    ];

                    // Resolves the item's real project from itemId and authorizes EDIT there.
                    $this->blueprintsService->updateCanvasItem($canvasItem, $canvasType);

                    // The dialog opens for any item the user can see, so the item can sit outside
                    // the session's project: notify the item's own project.
                    $savedItem = $this->blueprintsService->getCanvasItem((int) $params['itemId'], $canvasType);

                    $comments = $this->commentsRepo->getComments(static::CANVAS_NAME.'canvasitem', $params['itemId']);
                    $this->tpl->assign('numComments', $this->commentsRepo->countComments(
                        static::CANVAS_NAME.'canvasitem',
                        $params['itemId']
                    ));
                    $this->tpl->assign('comments', $comments);

                    $this->tpl->setNotification($this->language->__('notifications.canvas_item_updates'), 'success', strtoupper(static::CANVAS_NAME).'canvasitem_updated');

                    $notification = app()->make(NotificationModel::class);
                    $notification->url = [
                        'url' => BASE_URL.'/'.static::CANVAS_NAME.'canvas'.'/editCanvasComment/'.(int) $params['itemId'],
                        'text' => $this->language->__('email_notifications.canvas_item_update_cta'),
                    ];
                    $notification->entity = $canvasItem;
                    $notification->module = static::CANVAS_NAME.'canvas';
                    $notification->action = 'updated';
                    $notification->projectId = (int) ($savedItem['projectId'] ?? 0);
                    $notification->subject = $this->language->__('email_notifications.canvas_board_edited');
                    $notification->authorId = session('userdata.id');
                    $notification->message = sprintf(
                        $this->language->__('email_notifications.canvas_item_update_message'),
                        session('userdata.name'),
                        $canvasItem['description']
                    );

                    if ($notification->projectId > 0) {
                        $this->projectService->notifyProjectUsers($notification);
                    }

                    return Frontcontroller::redirect(BASE_URL.'/'.static::CANVAS_NAME.'canvas'.'/editCanvasComment/'.$params['itemId']);
                } else {
                    $this->tpl->setNotification($this->language->__('notification.please_enter_title'), 'error');
                }
            } else {
                if (isset($_POST['description']) && ! empty($_POST['description'])) {
                    $currentCanvasId = (int) session('current'.strtoupper(static::CANVAS_NAME).'Canvas');

                    $canvasItem = [
                        'box' => $params['box'],
                        'author' => session('userdata.id'),
                        'description' => $params['description'],
                        'status' => $params['status'],
                        'relates' => $params['relates'],
                        'assumptions' => $params['assumptions'],
                        'data' => $params['data'],
                        'conclusion' => $params['conclusion'],
                        'canvasId' => $currentCanvasId,
                    ];

                    // Resolves the target board's real project from canvasId and authorizes CREATE.
                    $id = $this->blueprintsService->createCanvasItem($canvasItem, $canvasType);

                    $canvasItem['id'] = $id;

                    // The board comes from the session, not the current project: notify the
                    // project the new item actually landed in.
                    $savedItem = $this->blueprintsService->getCanvasItem((int) $id, $canvasType);

                    $canvasTypes = $this->canvasRepo->getCanvasTypes();

                    $this->tpl->setNotification(sprintf($this->language->__('notification.canvas_item_created'), $this->language->__($canvasTypes[$params['box']]['title'] ?? $params['box'])), 'success', strtoupper(static::CANVAS_NAME).'canvasitem_created');

                    $notification = app()->make(NotificationModel::class);
                    $notification->url = [
                        'url' => BASE_URL.'/'.static::CANVAS_NAME.'canvas'.'/editCanvasComment/'.(int) ($params['itemId'] ?? $id),
                        'text' => $this->language->__('email_notifications.canvas_item_update_cta'),
                    ];
                    // With the new id, so the digest can group the item's later changes and comments with it.
                    $notification->entity = $canvasItem + ['id' => (int) $id];
                    $notification->module = static::CANVAS_NAME.'canvas';
                    $notification->action = 'created';
                    $notification->projectId = (int) ($savedItem['projectId'] ?? 0);
                    $notification->subject = $this->language->__('email_notifications.canvas_board_item_created');
                    $notification->authorId = session('userdata.id');
                    $notification->message = sprintf(
                        $this->language->__('email_notifications.canvas_item_created_message'),
                        session('userdata.name'),
                        $canvasItem['description']
                    );

                    if ($notification->projectId > 0) {
                        $this->projectService->notifyProjectUsers($notification);
                    }

                    $this->tpl->setNotification($this->language->__('notification.element_created'), 'success', strtoupper(static::CANVAS_NAME).'canvasitem_created');

                    return Frontcontroller::redirect(BASE_URL.'/'.static::CANVAS_NAME.'canvas'.'/editCanvasComment/'.$id);
                } else {
                    $this->tpl->setNotification($this->language->__('notification.please_enter_title'), 'error');
                }
            }
        }

        if ($this->saveCommentEdit($params)) {
            return Frontcontroller::redirect(BASE_URL.'/'.static::CANVAS_NAME.'canvas/editCanvasComment/'.(int) ($_GET['id'] ?? 0));
        }

        if (isset($params['comment'])) {
            $itemId = (int) ($_GET['id'] ?? 0);

            // Only allow commenting on an item the user can view; it carries its own project.
            $commentedItem = $this->blueprintsService->getCanvasItem($itemId, $canvasType);
            if (! $commentedItem) {
                return $this->tpl->displayPartial('errors.error404');
            }

            $values = [
                'text' => $params['text'],
                'date' => dtHelper()->dbNow()->formatDateTimeForDb(),
                'userId' => (session('userdata.id')),
                'moduleId' => $itemId,
                'commentParent' => ($params['father']),
            ];

            // false = the parent vanished underneath this reply: nothing was stored, so don't
            // claim success or notify the project.
            if ($this->commentsRepo->addComment($values, static::CANVAS_NAME.'canvasitem') === false) {
                $this->tpl->setNotification($this->language->__('notifications.comment_create_error'), 'error');

                return Frontcontroller::redirect(BASE_URL.'/'.static::CANVAS_NAME.'canvas'.'/editCanvasComment/'.$itemId);
            }

            $this->tpl->setNotification($this->language->__('notifications.comment_create_success'), 'success', strtoupper(static::CANVAS_NAME).'canvasitemcomment_created');

            $notification = app()->make(NotificationModel::class);
            $notification->url = [
                'url' => BASE_URL.'/'.static::CANVAS_NAME.'canvas'.'/editCanvasComment/'.$itemId,
                'text' => $this->language->__('email_notifications.canvas_item_update_cta'),
            ];
            $notification->entity = $values;
            $notification->module = static::CANVAS_NAME.'canvas';
            $notification->action = 'commented';
            // The item's project, not the session's: the dialog opens for items in other projects.
            $notification->projectId = (int) $commentedItem['projectId'];
            $notification->subject = $this->language->__('email_notifications.canvas_board_comment_created');
            $notification->authorId = session('userdata.id');
            $notification->message = sprintf(
                $this->language->__('email_notifications.canvas_item__comment_created_message'),
                session('userdata.name')
            );

            $this->projectService->notifyProjectUsers($notification);

            return Frontcontroller::redirect(BASE_URL.'/'.static::CANVAS_NAME.'canvas'.'/editCanvasComment/'.$itemId);
        }

        // Fallback re-display: VIEW-authorize the item; false = missing/foreign/unauthorized -> 404.
        $itemId = (int) ($_GET['id'] ?? 0);
        $canvasItem = $this->blueprintsService->getCanvasItem($itemId, $canvasType);
        if ($itemId > 0 && ! $canvasItem) {
            return $this->tpl->displayPartial('errors.error404');
        }

        $this->tpl->assign('id', $itemId);
        $this->tpl->assign('canvasTypes', $this->canvasRepo->getCanvasTypes());
        $this->tpl->assign('canvasItem', $canvasItem ?: []);

        return $this->tpl->displayPartial(static::CANVAS_NAME.'canvas.canvasComment');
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
