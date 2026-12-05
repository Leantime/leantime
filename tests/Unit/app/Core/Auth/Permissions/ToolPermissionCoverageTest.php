<?php

namespace Unit\app\Core\Auth\Permissions;

use Leantime\Core\Auth\Permissions\CallsService;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * MCP tools call services directly, so the MCP server checks permissions before the call, from
 * the service methods each tool declares with #[CallsService] (ToolPermissions::authorize()).
 * Every tool that calls a service method carrying #[RequiresPermission] must declare it, so an
 * assistant can't do what the same user is refused over JSON-RPC. Entity-scoped methods
 * authorize in their own body and are left out. Comments are ignored when reading the code.
 */
class ToolPermissionCoverageTest extends TestCase
{
    public function test_every_tool_declares_the_guarded_service_methods_it_calls(): void
    {
        $missing = [];

        foreach ($this->tools() as $file => $class) {
            $tool = new ReflectionClass($class);
            $code = $this->codeWithoutComments($file);
            $properties = $this->serviceProperties($tool);
            $declared = $this->declared($tool);

            preg_match_all('/\$this->(\w+)->(\w+)\(/', $code, $calls, PREG_SET_ORDER);

            foreach ($calls as [, $property, $method]) {
                $service = $properties[$property] ?? null;

                if ($service === null || ! $this->guarded($service, $method)) {
                    continue;
                }

                if (! isset($declared[$service.'::'.$method])) {
                    $missing[] = $tool->getShortName().' → '.class_basename($service).'::'.$method;
                }
            }
        }

        $this->assertSame([], array_values(array_unique($missing)), 'These tools call a permission-guarded service method without #[CallsService].');
    }

    public function test_every_declaration_names_a_real_method_and_checks_made_in_the_tool_exist(): void
    {
        $problems = [];

        foreach ($this->tools() as $file => $class) {
            $tool = new ReflectionClass($class);
            $code = $this->codeWithoutComments($file);
            $properties = array_flip($this->serviceProperties($tool));

            foreach ($this->declared($tool) as $key => $call) {
                if (! method_exists($call->service, $call->method)) {
                    $problems[] = $tool->getShortName().' declares a missing method '.$key;

                    continue;
                }

                if (! $call->checkedInTool) {
                    continue;
                }

                $property = $properties[$call->service] ?? null;
                $check = '/->allows\(\$this->'.preg_quote((string) $property, '/').',\''.preg_quote($call->method, '/').'\'/';

                if ($property === null || preg_match($check, $code) !== 1) {
                    $problems[] = $tool->getShortName().' says it checks '.$key.' itself but never calls ToolPermissions::allows() for it';
                }
            }
        }

        $this->assertSame([], $problems);
    }

    /**
     * Tool classes by file.
     *
     * @return array<string, class-string>
     */
    private function tools(): array
    {
        $tools = [];

        foreach (glob(dirname(__DIR__, 6).'/app/Domain/*/Tools/*.php') as $file) {
            $source = file_get_contents($file);

            if (! preg_match('/^namespace\s+([^;]+);/m', $source, $namespace) || ! preg_match('/^(?:final\s+)?class\s+(\w+)/m', $source, $name)) {
                continue;
            }

            $class = $namespace[1].'\\'.$name[1];

            if (class_exists($class)) {
                $tools[$file] = $class;
            }
        }

        return $tools;
    }

    /** The file's PHP code with comments and whitespace removed. */
    private function codeWithoutComments(string $file): string
    {
        $code = '';

        foreach (token_get_all(file_get_contents($file)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }

    /** Whether $service::$method declares a permission the MCP server has to check. */
    private function guarded(string $service, string $method): bool
    {
        if (! method_exists($service, $method)) {
            return false;
        }

        $attributes = (new ReflectionMethod($service, $method))->getAttributes(RequiresPermission::class);

        return $attributes !== [] && ! $attributes[0]->newInstance()->entityScoped;
    }

    /**
     * The tool's #[CallsService] declarations, by "Service::method".
     *
     * @return array<string, CallsService>
     */
    private function declared(ReflectionClass $tool): array
    {
        $declared = [];

        foreach ($tool->getAttributes(CallsService::class) as $attribute) {
            $call = $attribute->newInstance();
            $declared[$call->service.'::'.$call->method] = $call;
        }

        return $declared;
    }

    /**
     * Typed properties whose type is a Leantime service class, by property name.
     *
     * @return array<string, class-string>
     */
    private function serviceProperties(ReflectionClass $tool): array
    {
        $services = [];

        foreach ($tool->getProperties() as $property) {
            $type = $property->getType();

            if ($type instanceof ReflectionNamedType && ! $type->isBuiltin() && str_contains($type->getName(), '\\Services\\')) {
                $services[$property->getName()] = $type->getName();
            }
        }

        return $services;
    }
}
