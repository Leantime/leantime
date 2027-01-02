<?php

declare(strict_types=1);

namespace Leantime\Domain\Blueprints\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Blueprints\Models\CanvasTemplate;
use Leantime\Domain\Blueprints\Permissions\BlueprintsPermissions;
use Leantime\Domain\Blueprints\Services\Blueprints as BlueprintsService;
use Leantime\Domain\Blueprints\Services\TemplateRegistry;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Comments\Services\Comments as CommentService;
use Leantime\Domain\Comments\Support\SavesCommentEdits;
use Leantime\Domain\Notifications\Models\Notification as NotificationModel;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Symfony\Component\HttpFoundation\Response;

/**
 * EditCanvasItem controller - handles viewing and editing a single canvas item.
 *
 * Native Laravel controller: route-bound actions, the {canvasSlug}/{id} path segments
 * arrive via the route (canvasSlug resolved in the constructor, id as a typed action arg),
 * and request input is read from the injected IncomingRequest instead of the legacy
 * merged-$params argument and superglobals.
 *
 * All by-id item access goes through the Blueprints service, which authorizes against the
 * item's real project — the controller never reads/writes canvas items via the repository.
 */
class EditCanvasItem
{
    use SavesCommentEdits;

    private readonly string $canvasSlug;

    private readonly ?CanvasTemplate $template;

    /**
     * __construct - resolve dependencies and the canvas template for the requested slug.
     *
     * @param  IncomingRequest  $request  Incoming HTTP request
     * @param  Template  $tpl  Template engine
     * @param  Language  $language  Language service
     * @param  TicketService  $ticketService  Ticket service
     * @param  ProjectService  $projectService  Project service
     * @param  CommentRepository  $commentsRepo  Comments repository
     * @param  BlueprintsService  $blueprintsService  Blueprints service (project-authorized item CRUD)
     * @param  TemplateRegistry  $templateRegistry  Canvas template registry
     */
    public function __construct(
        private readonly IncomingRequest $request,
        private Template $tpl,
        private Language $language,
        private readonly TicketService $ticketService,
        private ProjectService $projectService,
        private readonly CommentRepository $commentsRepo,
        private readonly BlueprintsService $blueprintsService,
        TemplateRegistry $templateRegistry,
    ) {
        $this->canvasSlug = strip_tags((string) ($request->route('canvasSlug') ?? ''));
        $this->template = $templateRegistry->get($this->canvasSlug);
    }

    /**
     * get - handle GET requests for viewing/editing a canvas item.
     *
     * @param  string|null  $canvasSlug  Canvas type slug from the route (resolved in the constructor)
     * @param  string|null  $id  Canvas item id
     */
    #[RequiresPermission(BlueprintsPermissions::VIEW, entityScoped: true)]
    public function get(?string $canvasSlug = null, ?string $id = null): Response
    {
        $data = $this->request->getRequestParams();
        if ($id !== null) {
            $data['id'] = $id;
        }

        if ($this->template === null) {
            return $this->tpl->displayPartial('errors.error404');
        }

        $canvasType = $this->template->getDatabaseType();
        $commentModule = $this->template->getCommentModule();
        $canvasTypes = $this->blueprintsService->getTranslatedBoxes($this->template);
        $statusLabels = $this->blueprintsService->getTranslatedStatusLabels($this->template);
        $relatesLabels = $this->blueprintsService->getTranslatedRelatesLabels($this->template);

        if (isset($data['id'])) {
            // Resolve + VIEW-authorize the item against its real project BEFORE any mutation.
            // false = missing / foreign project / unauthorized (indistinguishable -> no oracle).
            $canvasItem = $this->blueprintsService->getCanvasItem((int) $data['id'], $canvasType);
            if (! $canvasItem) {
                return $this->tpl->displayPartial('errors.error404');
            }

            $comments = $this->commentsRepo->getComments($commentModule, $canvasItem['id']);
            $this->tpl->assign(
                'numComments',
                $this->commentsRepo->countComments($commentModule, $canvasItem['id'])
            );
        } else {
            if (isset($data['type'])) {
                $type = strip_tags($data['type']);
            } else {
                $type = array_key_first($canvasTypes);
            }

            // Fall back to a known box when the requested type isn't part of this
            // canvas, otherwise the dialog renders $canvasTypes[$type] on null (500).
            if (! isset($canvasTypes[$type])) {
                $type = array_key_first($canvasTypes);
            }

            $canvasItem = [
                'id' => '',
                'box' => $type,
                'description' => '',
                'status' => array_key_first($statusLabels),
                'relates' => array_key_first($relatesLabels),
                'assumptions' => '',
                'data' => '',
                'conclusion' => '',
                'milestoneHeadline' => '',
                'milestoneId' => '',
            ];

            $comments = [];
        }

        $this->tpl->assign('comments', $comments);

        // Milestones are linked within the item's own project (new items: the session project).
        $allProjectMilestones = $this->ticketService->getAllMilestones([
            'sprint' => '',
            'type' => 'milestone',
            'currentProject' => $canvasItem['projectId'] ?? session('currentProject'),
        ]);
        $this->tpl->assign('milestones', $allProjectMilestones);
        $this->tpl->assign('canvasItem', $canvasItem);
        $this->tpl->assign('canvasSlug', $this->canvasSlug);
        $this->tpl->assign('canvasIcon', $this->template->icon);
        $this->tpl->assign('relatesLabels', $relatesLabels);
        $this->tpl->assign('canvasTypes', $canvasTypes);
        $this->tpl->assign('statusLabels', $statusLabels);
        $this->tpl->assign('dataLabels', $this->blueprintsService->getTranslatedDataLabels($this->template, (string) ($canvasItem['box'] ?? '')));
        $this->tpl->assign('currentCanvas', $this->boardFor($data));

        return $this->tpl->displayPartial('blueprints.canvasDialog');
    }

    /**
     * The board a new item goes to: the one its window was opened from. The session only knows the
     * board opened last, which can be another one when boards are open in several tabs.
     *
     * @param  array<string, mixed>  $data  Request parameters
     */
    private function boardFor(array $data): int
    {
        return (int) ($data['canvasId'] ?? 0) ?: (int) session((string) $this->template?->getSessionKey());
    }

    /**
     * What was typed in the window, to show it again when the item could not be saved without a title.
     *
     * @param  array<string, mixed>  $data  Request parameters
     * @return array<string, string>
     */
    private function typedValues(array $data): array
    {
        if (! isset($data['changeItem'])) {
            return [];
        }

        $fields = array_intersect_key($data, array_flip(['box', 'status', 'relates', 'assumptions', 'data', 'conclusion']));

        return array_map(fn ($value): string => (string) $value, array_filter($fields, fn ($value): bool => ! is_array($value)));
    }

    /**
     * post - handle POST requests for creating/updating canvas items and comments.
     *
     * @param  string|null  $canvasSlug  Canvas type slug from the route (resolved in the constructor)
     * @param  string|null  $id  Canvas item id
     */
    #[RequiresPermission(BlueprintsPermissions::EDIT, entityScoped: true)]
    public function post(?string $canvasSlug = null, ?string $id = null): Response
    {
        $data = $this->request->getRequestParams();
        if ($id !== null) {
            $data['id'] = $id;
        }

        if ($this->template === null) {
            return $this->tpl->displayPartial('errors.error404');
        }

        $canvasType = $this->template->getDatabaseType();
        $commentModule = $this->template->getCommentModule();
        $sessionKey = $this->template->getSessionKey();
        $basePath = '/blueprints/'.$this->canvasSlug;

        // Comment delete / milestone detach (POST only: both change data).
        if (isset($data['id']) && (isset($_POST['delComment']) || isset($_POST['removeMilestone']))) {
            // Resolve + authorize the item against its real project BEFORE any mutation.
            $canvasItem = $this->blueprintsService->getCanvasItem((int) $data['id'], $canvasType);
            if (! $canvasItem) {
                return $this->tpl->displayPartial('errors.error404');
            }

            // Delete comment — ONLY when it actually belongs to THIS gated item (same module +
            // moduleId). The item being viewable is not enough: deleteComment() filters on the
            // comment id alone, so without this bind any global comment id (a comment on another
            // item, canvas type, or project — one shared id sequence) could be deleted.
            if (isset($_POST['delComment'])) {
                $commentId = (int) ($_POST['delComment']);
                $comment = $this->commentsRepo->getComment($commentId);
                if ($comment !== false
                    && (string) $comment['module'] === $commentModule
                    && (int) $comment['moduleId'] === (int) $canvasItem['id']) {
                    // Through the service: author-or-moderator check on top of the item binding.
                    if (app()->make(CommentService::class)->deleteComment($commentId)) {
                        $this->tpl->setNotification($this->language->__('notifications.comment_deleted'), 'success');
                    }
                }
            }

            // Delete milestone relationship — authorized by the service against the item's project.
            if (isset($_POST['removeMilestone'])) {
                $this->blueprintsService->patchCanvasItem((int) $data['id'], ['milestoneId' => ''], $canvasType);
                $this->tpl->setNotification($this->language->__('notifications.milestone_detached'), 'success');
            }

            return Frontcontroller::redirect(BASE_URL.$basePath.'/editCanvasItem/'.(int) $data['id']);
        }

        if (isset($data['changeItem'])) {
            if (isset($data['itemId']) && ! empty($data['itemId'])) {
                if (isset($data['description']) && ! empty($data['description'])) {
                    // A form value is text, and this file is strict about types.
                    $itemId = (int) $data['itemId'];

                    // An existing item stays on its own board and project, whatever board the
                    // session has open (the dialog can be reached from another project's link).
                    $existingItem = $this->blueprintsService->getCanvasItem($itemId, $canvasType);
                    if (! $existingItem) {
                        return $this->tpl->displayPartial('errors.error404');
                    }
                    $currentCanvasId = (int) $existingItem['canvasId'];

                    $canvasItem = [
                        'box' => $data['box'],
                        'author' => session('userdata.id'),
                        'description' => $data['description'],
                        'status' => $data['status'] ?? '',
                        'relates' => $data['relates'] ?? '',
                        'assumptions' => $data['assumptions'] ?? '',
                        'data' => $data['data'] ?? '',
                        'conclusion' => $data['conclusion'] ?? '',
                        'itemId' => $data['itemId'],
                        'canvasId' => $currentCanvasId,
                        'milestoneId' => $data['milestoneId'] ?? '',
                        'dependentMilstone' => '',
                        'id' => $data['itemId'],
                    ];

                    $milestoneError = null;
                    if (isset($data['newMilestone']) && $data['newMilestone'] != '') {
                        $data['headline'] = $data['newMilestone'];
                        $data['tags'] = '#ccc';
                        $data['editFrom'] = dtHelper()->userNow()->formatDateForUser();
                        $data['editTo'] = dtHelper()->userNow()->addDays(7)->formatDateForUser();
                        $data['dependentMilestone'] = '';
                        $data['projectId'] = (int) $existingItem['projectId'];
                        // Refused in a strategy or program (#4015): the item still saves, and the error is shown.
                        try {
                            $id = $this->ticketService->quickAddMilestone($data);
                        } catch (ValidationException $e) {
                            $id = false;
                            $milestoneError = $e->getMessage();
                        }

                        if ($id !== false) {
                            $canvasItem['milestoneId'] = $id;
                        }
                    }
                    if (isset($data['existingMilestone']) && $data['existingMilestone'] != '') {
                        $canvasItem['milestoneId'] = $data['existingMilestone'];
                    }

                    // Resolves the item's real project from itemId and authorizes EDIT there;
                    // the payload's canvasId can't relocate the item across projects.
                    $this->blueprintsService->updateCanvasItem($canvasItem, $canvasType);

                    $comments = $this->commentsRepo->getComments($commentModule, $itemId);
                    $this->tpl->assign('numComments', $this->commentsRepo->countComments(
                        $commentModule,
                        $itemId
                    ));
                    $this->tpl->assign('comments', $comments);

                    $this->tpl->setNotification($milestoneError ?? $this->language->__('notifications.canvas_item_updates'), $milestoneError === null ? 'success' : 'error');

                    $subject = $this->language->__('email_notifications.canvas_board_edited');
                    $actualLink = BASE_URL.'/dashboard/home#'.$basePath.'/editCanvasItem/'.(int) $data['itemId'];
                    $message = sprintf(
                        $this->language->__('email_notifications.canvas_item_update_message'),
                        session('userdata.name'),
                        strip_tags($canvasItem['description'])
                    );

                    $notification = app()->make(NotificationModel::class);
                    $notification->url = [
                        'url' => $actualLink,
                        'text' => $this->language->__('email_notifications.canvas_item_update_cta'),
                    ];
                    $notification->entity = $canvasItem;
                    $notification->module = $this->canvasSlug.'canvas';
                    $notification->action = 'updated';
                    // The item's own project: an item opened from another project must not notify this one.
                    $notification->projectId = (int) $existingItem['projectId'];
                    $notification->subject = $subject;
                    $notification->authorId = session('userdata.id');
                    $notification->message = $message;

                    $this->projectService->notifyProjectUsers($notification);

                    $closeModal = '';
                    if (isset($data['submitAction']) && $data['submitAction'] == 'closeModal') {
                        $closeModal = '?closeModal=true';
                    }

                    return Frontcontroller::redirect(BASE_URL.$basePath.'/editCanvasItem/'.$data['itemId'].$closeModal);
                } else {
                    $this->tpl->setNotification($this->language->__('notification.please_enter_title'), 'error');
                }
            } else {
                if (isset($data['description']) && ! empty($data['description'])) {
                    $currentCanvasId = $this->boardFor($data);

                    $canvasItem = [
                        'box' => $data['box'],
                        'author' => session('userdata.id'),
                        'description' => $data['description'],
                        'status' => $data['status'] ?? '',
                        'relates' => $data['relates'] ?? '',
                        'assumptions' => $data['assumptions'] ?? '',
                        'data' => $data['data'] ?? '',
                        'conclusion' => $data['conclusion'] ?? '',
                        'canvasId' => $currentCanvasId,
                    ];

                    // Resolves the TARGET board's real project from canvasId and authorizes
                    // CREATE there (the board must exist and belong to a project the user can
                    // create in) before inserting.
                    $id = $this->blueprintsService->createCanvasItem($canvasItem, $canvasType);

                    // The board need not be in the session's project: notify the project the new
                    // item actually landed in.
                    $savedItem = $this->blueprintsService->getCanvasItem((int) $id, $canvasType);

                    // The page loads again when the window closes: show the board with the new item.
                    session([$sessionKey => $currentCanvasId]);

                    $canvasTypes = $this->blueprintsService->getTranslatedBoxes($this->template);

                    $this->tpl->setNotification(
                        sprintf($this->language->__('notification.canvas_item_created'), $canvasTypes[$data['box']]['title']),
                        'success',
                        ''.$data['box'].'_item_created'
                    );

                    $subject = $this->language->__('email_notifications.canvas_board_item_created');
                    $actualLink = BASE_URL.'/dashboard/home#'.$basePath.'/editCanvasItem/'.(int) ($data['itemId'] ?? $id);
                    $message = sprintf(
                        $this->language->__('email_notifications.canvas_item_created_message'),
                        session('userdata.name'),
                        strip_tags($canvasItem['description'])
                    );

                    $notification = app()->make(NotificationModel::class);
                    $notification->url = [
                        'url' => $actualLink,
                        'text' => $this->language->__('email_notifications.canvas_item_update_cta'),
                    ];
                    // With the new id, so the digest can group the item's later changes and comments with it.
                    $notification->entity = $canvasItem + ['id' => (int) $id];
                    $notification->module = $this->canvasSlug.'canvas';
                    $notification->action = 'created';
                    $notification->projectId = (int) ($savedItem['projectId'] ?? 0);
                    $notification->subject = $subject;
                    $notification->authorId = session('userdata.id');
                    $notification->message = $message;

                    if ($notification->projectId > 0) {
                        $this->projectService->notifyProjectUsers($notification);
                    }

                    $this->tpl->setNotification($this->language->__('notification.element_created'), 'success');

                    $closeModal = '';
                    if (isset($data['submitAction']) && $data['submitAction'] == 'closeModal') {
                        $closeModal = '?closeModal=true';
                    }

                    return Frontcontroller::redirect(BASE_URL.$basePath.'/editCanvasItem/'.$id.$closeModal);
                } else {
                    $this->tpl->setNotification($this->language->__('notification.please_enter_title'), 'error');
                }
            }
        }

        if ($this->saveCommentEdit($data)) {
            return Frontcontroller::redirect(BASE_URL.$basePath.'/editCanvasItem/'.(int) ($data['id'] ?? 0));
        }

        if (isset($data['comment']) && isset($data['id'])) {
            $itemId = (int) $data['id'];

            // Only allow commenting on an item the user can view in its project.
            $commentedItem = $this->blueprintsService->getCanvasItem($itemId, $canvasType);
            if (! $commentedItem) {
                return $this->tpl->displayPartial('errors.error404');
            }

            $values = [
                'text' => $data['text'],
                'date' => dtHelper()->dbNow()->formatDateTimeForDb(),
                'userId' => (session('userdata.id')),
                'moduleId' => $itemId,
                'commentParent' => ($data['father']),
            ];

            $commentId = $this->commentsRepo->addComment($values, $commentModule);
            // false = the parent vanished underneath this reply: nothing was stored.
            if ($commentId === false) {
                $this->tpl->setNotification($this->language->__('notifications.comment_create_error'), 'error');

                return Frontcontroller::redirect(BASE_URL.$basePath.'/editCanvasItem/'.$itemId);
            }

            $this->tpl->setNotification($this->language->__('notifications.comment_create_success'), 'success');
            $values['id'] = $commentId;

            $subject = $this->language->__('email_notifications.canvas_board_comment_created');
            $actualLink = BASE_URL.'/dashboard/home#'.$basePath.'/editCanvasItem/'.$itemId;
            $message = sprintf(
                $this->language->__('email_notifications.canvas_item__comment_created_message'),
                session('userdata.name')
            );

            $notification = app()->make(NotificationModel::class);
            $notification->url = [
                'url' => $actualLink,
                'text' => $this->language->__('email_notifications.canvas_item_update_cta'),
            ];
            $notification->entity = $values;
            $notification->module = $this->canvasSlug.'canvas';
            $notification->action = 'commented';
            $notification->projectId = (int) $commentedItem['projectId'];
            $notification->subject = $subject;
            $notification->authorId = session('userdata.id');
            $notification->message = $message;

            $this->projectService->notifyProjectUsers($notification);

            return Frontcontroller::redirect(BASE_URL.$basePath.'/editCanvasItem/'.$itemId);
        }

        $statusLabels = $this->blueprintsService->getTranslatedStatusLabels($this->template);
        $relatesLabels = $this->blueprintsService->getTranslatedRelatesLabels($this->template);

        $this->tpl->assign('canvasTypes', $this->blueprintsService->getTranslatedBoxes($this->template));
        $this->tpl->assign('statusLabels', $statusLabels);
        $this->tpl->assign('relatesLabels', $relatesLabels);
        if (isset($data['id'])) {
            $canvasItemId = (int) $data['id'];
            $comments = $this->commentsRepo->getComments($commentModule, $canvasItemId);
            $value = $this->blueprintsService->getCanvasItem($canvasItemId, $canvasType);
            if (is_array($value)) {
                $value = array_merge($value, $this->typedValues($data));
            }
            $this->tpl->assign('canvasItem', $value);
        } else {
            $value = array_merge([
                'id' => '',
                'box' => $data['box'],
                'author' => session('userdata.id'),
                'description' => '',
                'status' => array_key_first($statusLabels),
                'relates' => array_key_first($relatesLabels),
                'assumptions' => '',
                'data' => '',
                'conclusion' => '',
                'milestoneHeadline' => '',
                'milestoneId' => '',
            ], $this->typedValues($data));
            $comments = [];
            $this->tpl->assign('canvasItem', $value);
        }
        $this->tpl->assign('dataLabels', $this->blueprintsService->getTranslatedDataLabels(
            $this->template,
            is_array($value) ? (string) ($value['box'] ?? '') : ''
        ));
        $this->tpl->assign('comments', $comments);
        $this->tpl->assign('milestones', $this->ticketService->getAllMilestones([
            'sprint' => '',
            'type' => 'milestone',
            'currentProject' => is_array($value) ? ($value['projectId'] ?? session('currentProject')) : session('currentProject'),
        ]));
        $this->tpl->assign('canvasSlug', $this->canvasSlug);
        $this->tpl->assign('currentCanvas', $this->boardFor($data));

        return $this->tpl->displayPartial('blueprints.canvasDialog');
    }
}
