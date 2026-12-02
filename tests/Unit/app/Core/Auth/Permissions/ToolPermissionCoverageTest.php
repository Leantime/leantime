<?php

namespace Unit\app\Core\Auth\Permissions;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * MCP tools call services directly, so JSON-RPC's permission gate doesn't run for them. Every
 * tool that calls a service method carrying #[RequiresPermission] must run the same check through
 * EnforcesServicePermissions::permissionDenied(), so an assistant can't do what the same user is
 * refused over JSON-RPC. Entity-scoped methods authorize in their own body and are left out.
 */
class ToolPermissionCoverageTest extends TestCase
{
    public function test_every_tool_checks_the_permission_of_the_service_methods_it_calls(): void
    {
        $missing = [];

        foreach (glob(dirname(__DIR__, 6).'/app/Domain/*/Tools/*.php') as $file) {
            $class = $this->classOf($file);

            if ($class === null || ! class_exists($class)) {
                continue;
            }

            $source = file_get_contents($file);
            $properties = $this->serviceProperties(new ReflectionClass($class));

            preg_match_all('/\$this->(\w+)->(\w+)\(/', $source, $calls, PREG_SET_ORDER);

            foreach ($calls as [, $property, $method]) {
                $service = $properties[$property] ?? null;

                if ($service === null || ! method_exists($service, $method)) {
                    continue;
                }

                $attributes = (new ReflectionMethod($service, $method))->getAttributes(RequiresPermission::class);

                if ($attributes === [] || $attributes[0]->newInstance()->entityScoped) {
                    continue;
                }

                $checked = '/permissionDenied\(\s*\$this->'.preg_quote($property, '/').'\s*,\s*\''.preg_quote($method, '/').'\'/';

                if (preg_match($checked, $source) !== 1) {
                    $missing[] = basename($file).' → '.class_basename($service).'::'.$method;
                }
            }
        }

        $this->assertSame([], array_values(array_unique($missing)), 'These tools call a permission-guarded service method without permissionDenied().');
    }

    /** The fully qualified class declared in $file, or null. */
    private function classOf(string $file): ?string
    {
        $source = file_get_contents($file);

        if (! preg_match('/^namespace\s+([^;]+);/m', $source, $namespace) || ! preg_match('/^(?:final\s+)?class\s+(\w+)/m', $source, $name)) {
            return null;
        }

        return $namespace[1].'\\'.$name[1];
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
