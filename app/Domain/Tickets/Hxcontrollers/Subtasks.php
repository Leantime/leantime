<?php

namespace Leantime\Domain\Tickets\Hxcontrollers;

use Leantime\Core\Controller\HxComponent;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Tickets\Events\SubtasksUpdated;
use Leantime\Domain\Tickets\Services\Tickets;

/**
 * Subtasks list component for a ticket.
 *
 * Mounted with <x-global::hx :for="self::class" :id="$ticketId" />. It listens for
 * {@see SubtasksUpdated}, which the Tickets service dispatches whenever a subtask is added, edited
 * or deleted, so a subtask change made elsewhere (e.g. the dashboard to-do widget) refreshes this
 * list and a change made here refreshes the others — both sides reference the same event class.
 */
class Subtasks extends HxComponent
{
    protected static string $view = 'tickets::partials.subtasks';

    /** Refresh swaps the inner content so the mount wrapper keeps its id + event triggers. */
    public static string $swap = 'innerHTML';

    private Tickets $ticketService;

    public function init(Tickets $ticketService): void
    {
        $this->ticketService = $ticketService;
    }

    public static function route(): string
    {
        return 'tickets/subtasks';
    }

    /**
     * @return array<int, class-string<SubtasksUpdated>>
     */
    public static function listensTo(): array
    {
        return [SubtasksUpdated::class];
    }

    /**
     * @return array<int, class-string<SubtasksUpdated>>
     */
    public static function emits(): array
    {
        return [SubtasksUpdated::class];
    }

    public function save(): void
    {
        $getParams = $_GET;
        $params = $_POST;

        $ticket = $this->ticketService->getTicket($getParams['ticketId']);

        try {
            if ($this->ticketService->upsertSubtask($params, $ticket)) {
                $this->tpl->setNotification($this->language->__('notifications.subtask_saved'), 'success');
            } else {
                $this->tpl->setNotification($this->language->__('notifications.subtask_save_error'), 'error');
            }
        } catch (ValidationException $e) {
            // E.g. the to-do is still in a strategy or program (#4015).
            $this->tpl->setNotification($e->getClientMessage(), 'error');
        }

        $ticketSubtasks = $this->ticketService->getAllSubtasks($ticket->id);
        $statusLabels = $this->statusLabelsFor($ticket);
        $efforts = $this->ticketService->getEffortLabels();

        $this->tpl->assign('ticket', $ticket);
        $this->tpl->assign('ticketSubtasks', $ticketSubtasks);
        $this->tpl->assign('statusLabels', $statusLabels);
        $this->tpl->assign('efforts', $efforts);
    }

    public function get(): void
    {
        if (! $this->incomingRequest->getMethod() == 'GET') {
            throw new \Exception('This endpoint only supports GET requests');
        }

        $getVars = $_GET;
        // Accept the ticket id from the path (contract-driven mount → query['id']) or the legacy
        // ?ticketId= query used by the in-partial forms.
        $id = $getVars['ticketId'] ?? $getVars['id'] ?? null;

        $ticket = $this->ticketService->getTicket($id);
        $ticketSubtasks = $this->ticketService->getAllSubtasks((int) $id);
        $statusLabels = $this->statusLabelsFor($ticket);
        $efforts = $this->ticketService->getEffortLabels();

        $this->tpl->assign('ticket', $ticket);
        $this->tpl->assign('ticketSubtasks', $ticketSubtasks);
        $this->tpl->assign('statusLabels', $statusLabels);
        $this->tpl->assign('efforts', $efforts);
    }

    public function delete()
    {
        $getVars = $_GET;
        $id = $getVars['ticketId'];
        $parentId = $getVars['parentTicket'];

        // delete() reports a refusal as ['msg' => key]: an array is not a success.
        $result = $this->ticketService->delete($id);
        if ($result === true) {
            $this->tpl->setNotification($this->language->__('notifications.subtask_deleted'), 'success');
        } else {
            $this->tpl->setNotification($this->language->__(is_array($result) ? ($result['msg'] ?? 'notifications.subtask_delete_error') : 'notifications.subtask_delete_error'), 'error');
        }

        $ticket = $this->ticketService->getTicket($parentId);
        $ticketSubtasks = $this->ticketService->getAllSubtasks($parentId);
        $statusLabels = $this->statusLabelsFor($ticket);
        $efforts = $this->ticketService->getEffortLabels();

        $this->tpl->assign('ticket', $ticket);
        $this->tpl->assign('ticketSubtasks', $ticketSubtasks);
        $this->tpl->assign('statusLabels', $statusLabels);
        $this->tpl->assign('efforts', $efforts);
    }

    /**
     * The status labels of the parent to-do's project (subtasks live in it), not the session's:
     * the to-do can be open in a window on top of another project's page.
     *
     * @return array<int|string, mixed>
     */
    private function statusLabelsFor(mixed $ticket): array
    {
        $projectId = is_object($ticket) && ! empty($ticket->projectId)
            ? (int) $ticket->projectId
            : session('currentProject');

        return $this->ticketService->getStatusLabels($projectId);
    }
}
