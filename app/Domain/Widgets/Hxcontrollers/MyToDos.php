<?php

namespace Leantime\Domain\Widgets\Hxcontrollers;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Controller\HtmxController;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\NotFoundException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Leantime\Domain\Widgets\Services\Dashboard as DashboardService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Class MyToDos
 *
 * This class extends the HtmxController class and represents a controller for managing to-do items.
 */
class MyToDos extends HtmxController
{
    protected static string $view = 'widgets::partials.myToDos';

    private TicketService $ticketsService;

    private DashboardService $dashboardService;

    private PermissionService $permissionService;

    private int $limit = 50;

    /**
     * Initializes dependencies.
     *
     * @param  TicketService  $ticketsService  The tickets service.
     * @param  DashboardService  $dashboardService  The dashboard orchestration service.
     * @param  PermissionService  $permissionService  Decides who may quick-add to-dos.
     */
    public function init(
        TicketService $ticketsService,
        DashboardService $dashboardService,
        PermissionService $permissionService,
    ): void {
        $this->ticketsService = $ticketsService;
        $this->dashboardService = $dashboardService;
        $this->permissionService = $permissionService;
    }

    /**
     * Retrieves the todo widget assignments.
     *
     * @return void
     */
    public function get()
    {
        $params = $this->incomingRequest->query->all();

        $params['limit'] = $this->pageLimit($params);

        $tplVars = $this->dashboardService->getToDoWidgetData((int) session('userdata.id'), $params);

        array_map([$this->tpl, 'assign'], array_keys($tplVars), array_values($tplVars));
    }

    /**
     * Save the user's personal task sorting preferences.
     *
     * @param  mixed  $params  The sort items posted by the request.
     */
    public function saveSorting($params)
    {
        $post = $this->incomingRequest->request->all();

        if (is_array($params)) {
            unset($params['act']);
        }

        $result = $this->dashboardService->saveTodoSorting(
            (int) session('userdata.id'),
            $params,
            $post['groupChanges'] ?? [],
            $post['groupBy'] ?? ''
        );

        if ($result['successCount'] > 0 && $result['errorCount'] === 0) {
            $this->tpl->setNotification($this->language->__('short_notifications.group_changes_applied'), 'success');
        } elseif ($result['successCount'] > 0 && $result['errorCount'] > 0) {
            $this->tpl->setNotification($this->language->__('short_notifications.group_changes_partial'), 'warning');
        } elseif ($result['errorCount'] > 0) {
            $this->tpl->setNotification($this->language->__('short_notifications.group_changes_failed'), 'error');
        }

        if (! $result['sorted']) {
            $this->tpl->setNotification($this->language->__('short_notifications.sorting_error'), 'error');
        }
    }

    /**
     * Clear the user's own order and show the same list again, sorted by due date (or priority).
     *
     * @return Response|null 405 for any other method than POST; null renders the widget view
     */
    public function clearSorting(): ?Response
    {
        if (! $this->incomingRequest->isMethod('POST')) {
            return $this->tpl->emptyResponse(405);
        }

        $this->dashboardService->clearTodoSorting();
        $this->assignWidgetPage($this->incomingRequest->request->all());

        return null;
    }

    /**
     * Toggle the collapse state of a task.
     *
     * @param  array  $params  Request parameters containing the taskId.
     * @return string|void The new collapse state when a taskId is provided.
     */
    public function toggleTaskCollapse($params)
    {
        if (isset($params['taskId'])) {
            return $this->dashboardService->toggleTaskCollapse((int) session('userdata.id'), $params['taskId']);
        }
    }

    /**
     * Update task due date via HTMX.
     *
     * Answers with an empty body: the widget reloads itself on the ticket event (or shows the
     * notification), and without a body nothing is swapped into the field or button that sent
     * the request. Returning nothing rendered the whole widget into that element.
     *
     * @return Response Empty, with the queued notification and ticket events.
     */
    public function updateDueDate(): Response
    {
        $params = $this->incomingRequest->request->all();

        // The reset button posts an empty date, which arrives as null (ConvertEmptyStringsToNull):
        // that clears the date, so check that the field was sent rather than isset().
        if (isset($params['id']) && array_key_exists('date', $params)) {
            $result = $this->patchTask($params['id'], ['dateToFinish' => $params['date']]);

            if ($result) {
                $this->tpl->setNotification($this->language->__('short_notifications.date_updated'), 'success');
            } else {
                $this->tpl->setNotification($this->language->__('short_notifications.date_update_error'), 'error');
            }
        }

        return $this->tpl->emptyResponse();
    }

    /**
     * Update task title via HTMX.
     *
     * @param  array  $params  Request parameters containing id and headline.
     * @return mixed The raw rendered headline when an id and headline are provided.
     */
    public function updateTitle($params)
    {
        if (isset($params['id']) && isset($params['headline']) && is_scalar($params['headline'])) {
            $headline = (string) $params['headline'];

            $result = $this->patchTask($params['id'], ['headline' => $headline]);

            if ($result) {
                $this->tpl->setNotification($this->language->__('short_notifications.title_updated'), 'success');
            } else {
                $this->tpl->setNotification($this->language->__('short_notifications.title_update_error'), 'error');
            }

            // The response is swapped into the page as HTML, so the echoed headline must be escaped.
            return $this->tpl->displayRaw(e($headline));
        }
    }

    /**
     * Patch a task through the authorized service entry point.
     *
     * patchTicket() resolves the ticket's real project and requires tickets.edit there, so a
     * read-only member (or a caller with a foreign ticket id) gets a failed update instead of
     * a write. Denials and invalid input are mapped to false so the widget shows its normal error notification.
     *
     * @param  mixed  $ticketId  The ticket id from the request.
     * @param  array<string, mixed>  $values  The fields to update.
     * @return bool True when the ticket was updated.
     */
    private function patchTask(mixed $ticketId, array $values): bool
    {
        if (! is_numeric($ticketId) || (int) $ticketId <= 0) {
            return false;
        }

        try {
            return $this->ticketsService->patchTicket((int) $ticketId, $values);
        } catch (AuthorizationException|NotFoundException|ValidationException) {
            return false;
        }
    }

    /**
     * Handle subtask creation.
     */
    public function addSubtask()
    {
        $params = $this->incomingRequest->request->all();
        $getParams = $this->incomingRequest->query->all();

        try {
            if ($this->dashboardService->addSubtask($params, (int) $getParams['ticketId'])) {
                $this->tpl->setNotification($this->language->__('notifications.subtask_saved'), 'success');
            } else {
                $this->tpl->setNotification($this->language->__('notifications.subtask_save_error'), 'error');
            }
        } catch (ValidationException $e) {
            // E.g. the to-do is still in a strategy or program (#4015).
            $this->tpl->setNotification($e->getClientMessage(), 'error');
        }

        // Refresh the todo widget
        $this->assignWidgetPage($params);
    }

    /**
     * Quick-add a to-do and refresh the widget.
     */
    public function addTodo()
    {
        $params = $this->incomingRequest->request->all();

        // The form picks a project; check that one, with quickAddTicket()'s fallback to the session project.
        $targetProjectId = $params['projectId'] ?? session('currentProject');

        if ($this->permissionService->currentUserCan(TicketsPermissions::CREATE, is_numeric($targetProjectId) ? (int) $targetProjectId : null)) {
            if (isset($params['quickadd']) == true) {
                try {
                    $result = $this->dashboardService->addTodo($params);
                } catch (ValidationException $e) {
                    // E.g. a strategy or program as the project (#4015).
                    $result = ['status' => 'error', 'message' => $e->getClientMessage()];
                }

                if (isset($result['status'])) {
                    $this->tpl->setNotification($result['message'], $result['status']);
                } else {
                    $this->tpl->setNotification($this->language->__('notifications.ticket_saved'), 'success');
                }

                $this->tpl->setHTMXEvent('HTMX.ShowNotification');
            }
        } else {
            $this->tpl->setNotification($this->language->__('notification.no_permission'), 'error');
        }

        $this->assignWidgetPage($params);
    }

    /**
     * Render the widget's first page (or as many to-dos as were already loaded) after a change.
     *
     * @param  array  $params  The request parameters (filters, and the rows each group shows).
     */
    private function assignWidgetPage(array $params): void
    {
        $params['limit'] = $this->pageLimit($params);
        // The forms are sent as JSON, which keeps a field name like "rows[later]" as it is.
        foreach ($params as $name => $value) {
            if (preg_match('/^rows\[(.+)\]$/', (string) $name, $group) === 1) {
                $params['rows'][$group[1]] = $value;
            }
        }
        $tplVars = $this->dashboardService->getToDoWidgetData((int) session('userdata.id'), $params);
        array_map([$this->tpl, 'assign'], array_keys($tplVars), array_values($tplVars));
    }

    /**
     * How many to-dos to render: at least one page, or more when the list already showed more.
     *
     * @param  array  $params  The request parameters.
     */
    private function pageLimit(array $params): int
    {
        return max($this->limit, (int) filter_var($params['limit'] ?? 0, FILTER_VALIDATE_INT));
    }

    /**
     * Load more todos for infinite scroll.
     */
    public function loadMore()
    {
        $params = $this->incomingRequest->query->all();

        $tplVars = $this->dashboardService->getToDoWidgetLoadMoreData((int) session('userdata.id'), $params, $this->limit);

        $this->tpl->assign('limit', $tplVars['limit']);
        array_map([$this->tpl, 'assign'], array_keys($tplVars), array_values($tplVars));
    }
}
