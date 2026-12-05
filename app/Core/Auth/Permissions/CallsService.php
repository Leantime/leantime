<?php

namespace Leantime\Core\Auth\Permissions;

use Attribute;

/**
 * Declares a permission-guarded service method an MCP tool calls.
 *
 * A JSON-RPC request names the service method, so {@see PermissionEnforcer} can read its
 * {@see RequiresPermission} before the call. An MCP request names only the tool, so the tool
 * says which service methods it runs, and the MCP server runs the same check for each one
 * through {@see ToolPermissions::authorize()} before the tool is called. The permission itself
 * stays declared once, on the service method.
 *
 * Example: `#[CallsService(Projects::class, 'getProject', ['id' => 'projectId'])]`.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final class CallsService
{
    /**
     * @param  class-string  $service  The service class.
     * @param  string  $method  The service method the tool calls.
     * @param  array<string, string>  $arguments  Service parameter name => tool argument name, for
     *                                            parameters the tool names differently. Arguments
     *                                            with the same name are passed as they are.
     * @param  bool  $checkedInTool  The tool runs the check itself, per item, with
     *                               {@see ToolPermissions::allows()} (for example once per project
     *                               in a list). The check before the call skips it.
     */
    public function __construct(
        public readonly string $service,
        public readonly string $method,
        public readonly array $arguments = [],
        public readonly bool $checkedInTool = false,
    ) {}
}
