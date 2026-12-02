<?php

namespace Leantime\Core\Auth\Permissions;

use Laravel\Mcp\Response;
use Leantime\Core\Exceptions\AuthorizationException;

/**
 * For MCP tools: runs the permission a service method declares with {@see RequiresPermission}.
 *
 * JSON-RPC runs that check before it calls a service ({@see PermissionEnforcer}). MCP tools call
 * services directly, so without this a tool could do what the same user is refused over JSON-RPC.
 * Call it before each guarded service method the tool uses; `ToolPermissionCoverageTest` fails
 * for a tool that skips it.
 */
trait EnforcesServicePermissions
{
    /**
     * Checks the permission declared on $service::$method for the signed-in user.
     *
     * @param  object|class-string  $service  The service instance or class name.
     * @param  string  $method  The service method the tool is about to call.
     * @param  array<string, mixed>  $params  The method's arguments by name, so a declared
     *                                        `projectIdParam` resolves to the right project.
     * @return Response|null An error the tool can return when the user isn't allowed, or null.
     */
    protected function permissionDenied(object|string $service, string $method, array $params = []): ?Response
    {
        try {
            app(PermissionEnforcer::class)->enforce($service, $method, $params);
        } catch (AuthorizationException) {
            return Response::error("You don't have permission to do this. Ask an administrator if you need it.");
        }

        return null;
    }
}
