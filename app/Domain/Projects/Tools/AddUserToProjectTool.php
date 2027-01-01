<?php

namespace Leantime\Domain\Projects\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Domain\Projects\Permissions\ProjectsPermissions;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Users\Repositories\Users as UserRepository;

/**
 * Adds one user to one project's team (and leaves their other projects alone).
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class AddUserToProjectTool extends Tool
{
    public function __construct(
        private readonly Projects $projectService,
        private readonly PermissionService $permissionService,
        private readonly ?UserRepository $users = null,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'userId' => $schema->integer()
                ->description('ID of the user.')
                ->required(),
            'projectId' => $schema->integer()
                ->description('ID of the project.')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'addUserToProject';
    }

    public function title(): string
    {
        return 'Add User To Project';
    }

    public function description(): string
    {
        return "Adds a user to a project's team. They are told in their inbox, by email and on their phone. Use getUsersAssignedToProject to check the team first.";
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $userId = (int) ($arguments['userId'] ?? 0);
        $projectId = (int) ($arguments['projectId'] ?? 0);

        // MCP tools call services directly, past the RPC permission gate: check the same
        // permission the service method declares (global projects.edit, manager and up).
        if (! $this->permissionService->currentUserCan(ProjectsPermissions::EDIT, forceGlobal: true)) {
            return Response::error('You do not have permission to change project teams.');
        }

        if ($userId <= 0 || $projectId <= 0 || ! $this->projectService->getProject($projectId)) {
            return Response::error("Project {$projectId} was not found or you do not have access to it.");
        }

        // The service answers false for a user that doesn't exist too, which would read as
        // "already on the team" / "not on the team". Say what's actually wrong instead.
        $user = ($this->users ?? app(UserRepository::class))->getUser($userId);
        if (empty($user)) {
            return Response::error("User {$userId} was not found. Use getUsersAssignedToProject or another user lookup to find the right ID.");
        }
        if (strtolower((string) ($user['status'] ?? '')) !== 'a') {
            return Response::error("User {$userId} is not active, so they can't be added to a project.");
        }

        if ($this->projectService->addUserToProject($userId, $projectId)) {
            return Response::text("User {$userId} was added to project {$projectId}.");
        }

        return Response::text("User {$userId} is already on the team of project {$projectId}.");
    }
}
