<?php

namespace Leantime\Core\Auth\Permissions;

use Leantime\Core\Exceptions\AuthorizationException;
use ReflectionClass;

/**
 * Runs the permission checks of the service methods an MCP tool declares with {@see CallsService}.
 *
 * The MCP server calls {@see authorize()} before it calls a tool, the same way JSON-RPC runs
 * {@see PermissionEnforcer} before it calls a service method. Tools contain no permission code.
 */
class ToolPermissions
{
    /** @var array<class-string, list<CallsService>> */
    private array $declarations = [];

    public function __construct(private PermissionEnforcer $enforcer) {}

    /**
     * Checks every service method the tool declares, for the signed-in user.
     *
     * @param  object|class-string  $tool  The MCP tool.
     * @param  array<string, mixed>  $arguments  The tool call's arguments.
     *
     * @throws AuthorizationException When the user may not run one of the declared methods.
     */
    public function authorize(object|string $tool, array $arguments): void
    {
        foreach ($this->declarations($tool) as $call) {
            if ($call->checkedInTool) {
                continue;
            }

            $this->enforcer->enforce($call->service, $call->method, $this->parameters($call, $arguments));
        }
    }

    /**
     * Whether the signed-in user may run $service::$method with these parameters. For checks a
     * tool runs itself, such as once per project in a list ({@see CallsService::$checkedInTool}).
     *
     * @param  object|class-string  $service
     * @param  array<string, mixed>  $params  The method's arguments by name.
     */
    public function allows(object|string $service, string $method, array $params = []): bool
    {
        try {
            $this->enforcer->enforce($service, $method, $params);
        } catch (AuthorizationException) {
            return false;
        }

        return true;
    }

    /**
     * The service methods a tool declares.
     *
     * @param  object|class-string  $tool
     * @return list<CallsService>
     */
    public function declarations(object|string $tool): array
    {
        $class = is_object($tool) ? $tool::class : $tool;

        return $this->declarations[$class] ??= array_map(
            fn ($attribute): CallsService => $attribute->newInstance(),
            (new ReflectionClass($class))->getAttributes(CallsService::class)
        );
    }

    /**
     * The tool's arguments under the service method's parameter names.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function parameters(CallsService $call, array $arguments): array
    {
        $params = $arguments;

        foreach ($call->arguments as $param => $argument) {
            $params[$param] = $arguments[$argument] ?? null;
        }

        return $params;
    }
}
