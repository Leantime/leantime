<?php

namespace Leantime\Domain\Projects\Controllers;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Domain\Clients\Services\Clients as ClientService;
use Leantime\Domain\Projects\Permissions\ProjectsPermissions;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Symfony\Component\HttpFoundation\Response;

class NewProject extends Controller
{
    private ClientService $clientService;

    private ProjectService $projectService;

    private PermissionService $permissionService;

    /**
     * Initializes dependencies.
     */
    public function init(
        ClientService $clientService,
        ProjectService $projectService,
        PermissionService $permissionService
    ): void {
        $this->clientService = $clientService;
        $this->projectService = $projectService;
        $this->permissionService = $permissionService;
    }

    /**
     * Displays the new project form.
     *
     * @param  array  $params  Request parameters
     */
    #[RequiresPermission(ProjectsPermissions::CREATE, global: true)]
    public function get(array $params): Response
    {
        if (! session()->exists('lastPage')) {
            session(['lastPage' => BASE_URL.'/projects/showAll']);
        }

        $defaultParent = $this->containerTheyCameFrom();

        $values = $this->projectService->getNewProjectDefaults($defaultParent);

        $this->tpl->assign('cameFrom', $defaultParent);
        $this->tpl->assign('project', $values);
        $this->tpl->assign('availableUsers', $this->projectService->getAllUsers());
        $this->tpl->assign('clients', $this->clientService->getAll());
        $this->tpl->assign('projectTypes', $this->projectService->getProjectTypes());
        $this->tpl->assign('info', '');

        return $this->tpl->display('projects.newProject');
    }

    /**
     * Handles new project form submission.
     *
     * @param  array  $params  Request parameters
     */
    #[RequiresPermission(ProjectsPermissions::CREATE, global: true)]
    public function post(array $params): Response
    {
        if (! session()->exists('lastPage')) {
            session(['lastPage' => BASE_URL.'/projects/showAll']);
        }

        $hourBudget = (! isset($_POST['hourBudget']) || $_POST['hourBudget'] == '' || $_POST['hourBudget'] == null)
            ? '0'
            : $_POST['hourBudget'];

        $assignedUsers = (isset($_POST['editorId']) && count($_POST['editorId']))
            ? $_POST['editorId']
            : [];

        // A project may only be nested under a CONTAINER (a program or a strategy) — never under
        // another regular project. Only keep the parent if the candidate is actually a
        // program/strategy; anything else (incl. a regular project) leaves it un-nested. (The
        // service validates this too, since addProject is JSON-RPC reachable.)
        //
        // If the parent field was on the form, respect the user's explicit choice — including an
        // intentional "none" (empty) selection, so they can clear the parent. Only when the field
        // was NOT submitted does the project go where the form was opened.
        // An empty choice can arrive as null, so isset() would take it for a missing field.
        if (array_key_exists('parent', $_POST)) {
            $parentCandidate = (string) $_POST['parent'];

            // The list has only the person's own programs and strategies. When the one they came
            // from wasn't in it, the empty choice isn't theirs: keep the project where they made it.
            $cameFrom = $this->containerTheFormWasOpenedIn();
            if ($parentCandidate === '' && $cameFrom !== '' && ! $this->isOfferedAsParent((int) $cameFrom)) {
                $parentCandidate = $cameFrom;
            }
        } else {
            $parentCandidate = $this->containerTheFormWasOpenedIn();
        }

        $parent = '';
        if ($parentCandidate !== '' && $parentCandidate !== '0') {
            $parentProject = $this->projectService->getProject((int) $parentCandidate);
            if (is_array($parentProject) && in_array($parentProject['type'] ?? '', ['program', 'strategy'], true)) {
                $parent = (string) $parentCandidate;
            }
        }

        $values = [
            'name' => $_POST['name'] ?? '',
            'details' => $_POST['details'] ?? '',
            'clientId' => $_POST['clientId'] ?? 0,
            'hourBudget' => $hourBudget,
            'assignedUsers' => $assignedUsers,
            'dollarBudget' => $_POST['dollarBudget'] ?? 0,
            'state' => $_POST['projectState'],
            'psettings' => $_POST['globalProjectUserAccess'],
            'type' => $_POST['type'] ?? 'project',
            'parent' => $parent,
            // Raw user-format dates: addProject() converts them to UTC (and the form re-renders them on error).
            'start' => $_POST['start'] ?? '',
            'end' => $_POST['end'] ?? '',
        ];

        if ($values['name'] === '') {
            $this->tpl->setNotification($this->language->__('notification.no_project_name'), 'error');
        } elseif ($values['clientId'] === '') {
            $this->tpl->setNotification($this->language->__('notification.no_client'), 'error');
        } else {
            $id = $this->projectService->addProject($values);
            $this->projectService->changeCurrentSessionProject($id);

            $this->projectService->notifyProjectCreated($id, $values['name'], session('userdata.name'));

            $this->tpl->sendConfetti();
            $this->tpl->setNotification(
                sprintf($this->language->__('notifications.project_created_successfully'), BASE_URL.'/leancanvas/simpleCanvas/'),
                'success',
                'project_created'
            );

            // Project settings need projects.edit; create-only callers go to their own projects.
            if (! $this->permissionService->currentUserCan(ProjectsPermissions::EDIT)) {
                return Frontcontroller::redirect(BASE_URL.'/projects/showMy');
            }

            return Frontcontroller::redirect(BASE_URL.'/projects/showProject/'.$id);
        }

        $this->tpl->assign('cameFrom', $this->containerTheFormWasOpenedIn());
        $this->tpl->assign('project', $values);
        $this->tpl->assign('availableUsers', $this->projectService->getAllUsers());
        $this->tpl->assign('clients', $this->clientService->getAll());
        $this->tpl->assign('projectTypes', $this->projectService->getProjectTypes());
        $this->tpl->assign('info', '');

        return $this->tpl->display('projects.newProject');
    }

    /**
     * The program or strategy the form was opened from: the one in the address ("Add Project"), or the
     * current project when that is one. The new project goes there unless the person picks another.
     */
    private function containerTheyCameFrom(): string
    {
        $fromAddress = (string) ($_GET['parent'] ?? '');
        if ($fromAddress !== '') {
            return $fromAddress;
        }

        $current = $this->projectService->getProject((int) session('currentProject'));

        return is_array($current) && in_array($current['type'] ?? '', ['program', 'strategy'], true)
            ? (string) session('currentProject')
            : '';
    }

    /**
     * The same for a form that was sent: it carries where it was opened, also when that was nowhere,
     * because the current project can change in another tab. An empty value can arrive as null.
     */
    private function containerTheFormWasOpenedIn(): string
    {
        return array_key_exists('cameFrom', $_POST)
            ? (string) $_POST['cameFrom']
            : $this->containerTheyCameFrom();
    }

    /**
     * Whether the form's list of programs and strategies has this one: it lists the containers the
     * signed-in person is on the team of.
     */
    private function isOfferedAsParent(int $projectId): bool
    {
        $hierarchy = $this->projectService->getProjectHierarchyAssignedToUser((int) session('userdata.id'));

        return in_array($projectId, array_map(intval(...), array_column($hierarchy['allAssignedProjects'] ?? [], 'id')), true);
    }
}
