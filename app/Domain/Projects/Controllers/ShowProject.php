<?php

namespace Leantime\Domain\Projects\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Domain\Clients\Services\Clients as ClientService;
use Leantime\Domain\Projects\Permissions\ProjectsPermissions;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Projects\Support\TypedBudget;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Symfony\Component\HttpFoundation\Response;

class ShowProject extends Controller
{
    private ProjectService $projectService;

    private TicketService $ticketService;

    private ClientService $clientService;

    /**
     * Initializes dependencies.
     */
    public function init(
        ProjectService $projectService,
        TicketService $ticketService,
        ClientService $clientService
    ): void {
        $this->projectService = $projectService;
        $this->ticketService = $ticketService;
        $this->clientService = $clientService;

        if (! session()->exists('lastPage')) {
            session(['lastPage' => CURRENT_URL]);
        }
    }

    /**
     * Displays the project settings page.
     *
     * @param  array  $params  Request parameters
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function get(array $params): Response
    {
        if (! isset($params['id'])) {
            return $this->tpl->display('errors.error404', responseCode: 404);
        }

        $id = (int) $params['id'];

        $userSeesAllProjects = Roles::seesAllProjects(session('userdata.role'));
        if (! $userSeesAllProjects && ! $this->projectService->isUserAssignedToProject(session('userdata.id'), $id)) {
            return Frontcontroller::redirect(BASE_URL.'/errors/error403');
        }

        $project = $this->projectService->getProject($id);

        if (! isset($project['id'])) {
            return Frontcontroller::redirect(BASE_URL.'/errors/error404');
        }

        if (session('currentProject') != $project['id']) {
            $this->projectService->changeCurrentSessionProject($project['id']);
        }

        session(['lastPage' => BASE_URL.'/projects/showProject/'.$id]);

        $project['assignedUsers'] = $this->projectService->getUsersAssignedToProject($id, true);

        $this->assignIntegrationSettings($id);
        $this->assignTemplateVars($id, $project);

        return $this->tpl->display('projects.showProject');
    }

    /**
     * Handles project settings form submissions.
     *
     * @param  array  $params  Request parameters
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function post(array $params): Response
    {
        if (! isset($params['id'])) {
            return $this->tpl->display('errors.error404', responseCode: 404);
        }

        $id = (int) $params['id'];

        $userSeesAllProjects = Roles::seesAllProjects(session('userdata.role'));
        if (! $userSeesAllProjects && ! $this->projectService->isUserAssignedToProject(session('userdata.id'), $id)) {
            return Frontcontroller::redirect(BASE_URL.'/errors/error403');
        }

        $project = $this->projectService->getProject($id);

        if (! isset($project['id'])) {
            return Frontcontroller::redirect(BASE_URL.'/errors/error404');
        }

        if (session('currentProject') != $project['id']) {
            $this->projectService->changeCurrentSessionProject($project['id']);
        }

        // Handle Mattermost integration. An emptied field arrives as null and removes the address.
        if (isset($_POST['mattermostSave'])) {
            $this->projectService->saveMattermostWebhook($id, (string) ($_POST['mattermostWebhookURL'] ?? ''));
            $this->tpl->setNotification($this->language->__('notification.saved_mattermost_webhook'), 'success');
        }

        // Handle Slack integration
        if (isset($_POST['slackSave'])) {
            $this->projectService->saveSlackWebhook($id, (string) ($_POST['slackWebhookURL'] ?? ''));
            $this->tpl->setNotification($this->language->__('notification.saved_slack_webhook'), 'success');
        }

        // Handle Zulip integration
        if (isset($_POST['zulipSave'])) {
            $zulipResult = $this->projectService->saveZulipWebhook($id, $_POST);

            if ($zulipResult['removed']) {
                $this->tpl->setNotification($this->language->__('notification.removed_zulip_webhook'), 'success');
            } elseif ($zulipResult['saved']) {
                $this->tpl->setNotification($this->language->__('notification.saved_zulip_webhook'), 'success');
            } else {
                $this->tpl->setNotification($this->language->__('notification.error_zulip_webhook_fill_out_fields'), 'error');
            }

            $this->tpl->assign('zulipHook', $zulipResult['hook']);
        }

        // Handle Telegram integration
        if (isset($_POST['telegramSave'])) {
            $telegramResult = $this->projectService->saveTelegramWebhook($id, $_POST);

            if ($telegramResult['removed']) {
                $this->tpl->setNotification($this->language->__('notification.removed_telegram_webhook'), 'success');
            } elseif ($telegramResult['saved']) {
                $this->tpl->setNotification($this->language->__('notification.saved_telegram_webhook'), 'success');
            } else {
                $errorKey = $telegramResult['error'] === 'missing_token'
                    ? 'notification.error_telegram_missing_token'
                    : 'notification.error_telegram_chat_not_found';
                $this->tpl->setNotification($this->language->__($errorKey), 'error');
            }

            $this->tpl->assign('telegramHook', $telegramResult['hook']);
        }

        // Handle Discord integration
        if (isset($_POST['discordSave'])) {
            $this->projectService->saveDiscordWebhooks($id, $_POST);
            $this->tpl->setNotification($this->language->__('notification.saved_discord_webhook'), 'success');
        }

        // Handle status label settings
        if (isset($_POST['submitSettings'])) {
            if (isset($_POST['labelKeys']) && is_array($_POST['labelKeys']) && count($_POST['labelKeys']) > 0) {
                try {
                    if ($this->ticketService->saveStatusLabels($_POST)) {
                        $this->tpl->setNotification($this->language->__('notification.new_status_saved'), 'success');
                    } else {
                        $this->tpl->setNotification($this->language->__('notification.error_saving_status'), 'error');
                    }
                } catch (ValidationException $e) {
                    $this->tpl->setNotification($e->getClientMessage(), 'error');
                }
            } else {
                $this->tpl->setNotification($this->language->__('notification.at_least_one_status'), 'error');
            }
        }

        // Handle user assignment
        if (isset($_POST['saveUsers'])) {
            $assignedUsers = (isset($_POST['editorId']) && count($_POST['editorId']))
                ? $_POST['editorId']
                : [];

            $this->projectService->updateProjectUsers($id, $assignedUsers, $_POST);
            $this->tpl->setNotification($this->language->__('notifications.user_was_added_to_project'), 'success');
        }

        // Handle project save
        if (isset($_POST['save'])) {
            $values = [
                // An empty title arrives as null.
                'name' => trim((string) ($_POST['name'] ?? '')),
                'details' => $_POST['details'],
                'clientId' => $_POST['clientId'],
                'state' => $_POST['projectState'],
                'hourBudget' => TypedBudget::hours($_POST['hourBudget'], $project['hourBudget'] ?? null),
                'dollarBudget' => TypedBudget::cost($_POST['dollarBudget']),
                'psettings' => $_POST['globalProjectUserAccess'],
                'type' => $_POST['type'] ?? $project['type'],
                // An empty choice arrives as null. Without the field on the page, the project stays where it is.
                'parent' => array_key_exists('parent', $_POST) ? (string) $_POST['parent'] : ($project['parent'] ?? ''),
                'start' => self::dayForDb($_POST['start'] ?? null, $project['start'] ?? null),
                'end' => self::dayForDb($_POST['end'] ?? null, $project['end'] ?? null),
            ];

            // An amount that can't be read is asked for again. The page comes back with everything that was typed.
            $unreadable = array_filter(
                ['hourBudget' => 'label.hourly_budget', 'dollarBudget' => 'label.budget_cost'],
                fn (string $field): bool => $values[$field] === null,
                ARRAY_FILTER_USE_KEY
            );

            // When the save is refused, the page shows what was typed, and the stored title instead of an empty one.
            $typed = [...$project, ...$values, 'name' => $values['name'] !== '' ? $values['name'] : $project['name']];

            if ($unreadable !== []) {
                $labels = array_map(fn (string $label): string => $this->language->__($label), $unreadable);
                $this->tpl->setNotification(implode(', ', $labels).': '.$this->language->__('notification.import_cell_not_a_number'), 'error');
                $project = [...$typed, 'hourBudget' => $_POST['hourBudget'], 'dollarBudget' => $_POST['dollarBudget']];
            } elseif ($values['name'] !== '') {
                if ($this->projectService->hasTickets($id) && $values['state'] == 1) {
                    $this->tpl->setNotification($this->language->__('notification.project_has_tickets'), 'error');
                } else {
                    try {
                        $this->projectService->editProjectAndNotify(
                            $values,
                            $id,
                            $project,
                            CURRENT_URL,
                            session('userdata.id'),
                            session('userdata.name')
                        );
                        $this->tpl->setNotification($this->language->__('notification.project_saved'), 'success');

                        return Frontcontroller::redirect(BASE_URL.'/projects/showProject/'.$id);
                    } catch (ValidationException $e) {
                        // The page comes back with what was typed. An emptied title arrives as null: show the stored one.
                        $this->tpl->setNotification($e->getClientMessage(), 'error');
                        $project = [...$project, ...$values, 'name' => $values['name'] ?? $project['name']];
                    }
                }
            } else {
                $this->tpl->setNotification($this->language->__('notification.no_project_name'), 'error');
                $project = $typed;
            }
        }

        session(['lastPage' => BASE_URL.'/projects/showProject/'.$id]);

        $project['assignedUsers'] = $this->projectService->getUsersAssignedToProject($id, true);

        $this->assignIntegrationSettings($id);
        $this->assignTemplateVars($id, $project);

        return $this->tpl->display('projects.showProject');
    }

    /**
     * Loads and assigns integration settings to the template.
     */
    private function assignIntegrationSettings(int $projectId): void
    {
        $settings = $this->projectService->getProjectIntegrationSettings($projectId);

        array_map([$this->tpl, 'assign'], array_keys($settings), array_values($settings));
    }

    /**
     * Assigns common template variables.
     */
    private function assignTemplateVars(int $projectId, array $project): void
    {
        $this->tpl->assign('availableUsers', $this->projectService->getAllUsers());
        $this->tpl->assign('clients', $this->clientService->getAll());
        $todoStatus = $this->ticketService->getStatusLabels();
        $this->tpl->assign('todoStatus', $todoStatus);
        $this->tpl->assign('todoStatusRevision', TicketService::statusLabelsRevision($todoStatus));
        $this->tpl->assign('employees', $this->projectService->getEmployees());
        $this->tpl->assign('project', $project);
        $this->tpl->assign('projectTypes', $this->projectService->getProjectTypes());
        $this->tpl->assign('state', ['open', 'closed']);
        $this->tpl->assign('role', session('userdata.role'));
        $this->tpl->assign('projectMuteCount', $this->projectService->getMuteCountForProject($projectId));
    }

    /**
     * A day from the form as stored, in UTC. The day the page showed keeps its stored time: read again in
     * the timezone of whoever saves, it would move by a day for teammates in other timezones.
     */
    private static function dayForDb(?string $typed, ?string $stored): string
    {
        if (! dtHelper()->isValidDateString($typed)) {
            return '';
        }

        $unchanged = dtHelper()->isValidDateString($stored) && format($stored)->date() === trim($typed);

        return ($unchanged ? dtHelper()->parseDbDateTime($stored) : dtHelper()->parseUserDateTime($typed))->formatDateTimeForDb();
    }
}
