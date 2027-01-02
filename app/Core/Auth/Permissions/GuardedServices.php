<?php

namespace Leantime\Core\Auth\Permissions;

use Illuminate\Container\Container;
use Illuminate\Contracts\Container\Container as ContainerContract;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Exceptions\AuthorizationException;

/**
 * Service methods check their own #[RequiresPermission] when called from outside the service
 * layer: the one place that check happens for every entry point (JSON-RPC, MCP tools, ...).
 *
 * An entry point runs its work in {@see self::scope()}. While a scope is open, the container hands
 * out each Leantime service that has #[RequiresPermission] methods as a guarded subclass. The
 * first service method called from outside (the outermost call) runs {@see PermissionEnforcer}
 * with the arguments it was given, by parameter name, then the real method. Calls a service makes
 * inside it (to itself or other services) aren't checked again, so a service keeps working the
 * way it does for its own callers.
 *
 * Outside a scope (pages, cron, queue jobs, CLI) services are built and run as before.
 *
 * The guarded subclasses are generated from the service's signatures into
 * storage/framework/cache/guarded-services and loaded from there. A changed service file gets a
 * new class; clearing the cache removes the old ones.
 */
final class GuardedServices
{
    /** Part of every generated class name: bump it when the generated code changes. */
    private const GENERATOR_VERSION = 3;

    private const NAMESPACE = 'Leantime\\Core\\Auth\\Permissions\\Guarded';

    /** @var list<string> Namespaces whose classes are guarded (tests add their own). */
    public static array $namespaces = ['Leantime\\'];

    /** @var list<\Closure(AuthorizationException): \Throwable|null> Open scopes, innermost last. */
    private static array $scopes = [];

    /** Service calls in progress inside the current scope. */
    private static int $depth = 0;

    /** @var array<class-string, class-string|false> Service class => guarded subclass, or false. */
    private static array $guarded = [];

    /**
     * Runs $work as an outside request: the service methods it calls are checked.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @param  (\Closure(AuthorizationException): \Throwable)|null  $denied  Turns a refusal into the
     *                                                                       exception the entry point answers with.
     * @return T
     */
    public static function scope(callable $work, ?\Closure $denied = null): mixed
    {
        self::$scopes[] = $denied;
        $depth = self::$depth;
        self::$depth = 0;

        try {
            return $work();
        } catch (AuthorizationException $e) {
            // A service without #[RequiresPermission] methods isn't guarded, but may still refuse
            // in its own code (Files::upload()): its refusal gets the entry point's exception too.
            throw $denied instanceof \Closure ? $denied($e) : $e;
        } finally {
            array_pop(self::$scopes);
            self::$depth = $depth;
        }
    }

    /**
     * Calls $method on $service as an outside request. For entry points that pick the method at
     * runtime (JSON-RPC). A service the container already holds (a singleton or a test double)
     * isn't a guarded subclass, so its method is checked here instead.
     *
     * @param  class-string|object  $service
     * @param  array<int, mixed>  $arguments  Positional arguments, in the method's parameter order.
     */
    public static function call(string|object $service, string $method, array $arguments): mixed
    {
        return self::scope(function () use ($service, $method, $arguments) {
            $instance = is_object($service) ? $service : Container::getInstance()->make($service);

            if (self::isGuarded($instance)) {
                return $instance->{$method}(...$arguments);
            }

            // Checked against the class the caller asked for, which declares the permission. The
            // argument names come from that same class, so a bound implementation that renames a
            // parameter can't make the check miss its project (e.g. $id instead of $projectId).
            $class = is_string($service) ? $service : $instance::class;
            $declaring = method_exists($class, $method) ? $class : $instance;
            $names = array_map(
                fn (\ReflectionParameter $parameter): string => $parameter->getName(),
                (new \ReflectionMethod($declaring, $method))->getParameters()
            );
            $params = array_combine(array_slice($names, 0, count($arguments)), array_slice($arguments, 0, count($names))) ?: [];

            return self::invoke($instance, $method, false, [], function () use ($instance, $class, $method, $params, $arguments) {
                Container::getInstance()->make(PermissionEnforcer::class)->enforce($class, $method, $params);

                return $instance->{$method}(...$arguments);
            });
        });
    }

    /**
     * Called by the guarded subclasses for each public method: checks the permission when this is
     * the outermost service call of an open scope and the method declares one, then runs it.
     *
     * @param  array<string, mixed>  $params  The arguments the caller passed, by parameter name.
     * @param  \Closure(): mixed  $call  Runs the real method.
     *
     * @throws AuthorizationException When the person may not call the method.
     */
    public static function invoke(object $service, string $method, bool $checked, array $params, \Closure $call): mixed
    {
        if (self::$scopes === [] || self::$depth > 0) {
            return $call();
        }

        self::$depth++;

        try {
            if ($checked) {
                Container::getInstance()->make(PermissionEnforcer::class)
                    ->enforce(self::serviceClass($service), $method, $params);
            }

            return $call();
        } catch (AuthorizationException $e) {
            // The enforcer (or the service's own authorize()) has logged the refusal.
            $denied = end(self::$scopes);

            throw $denied instanceof \Closure ? $denied($e) : $e;
        } finally {
            self::$depth--;
        }
    }

    /**
     * Whether $service is a guarded subclass.
     */
    public static function isGuarded(object $service): bool
    {
        return str_starts_with($service::class, self::NAMESPACE.'\\');
    }

    /**
     * The service class a guarded subclass stands in for, or the class itself. Names derived
     * from the class (event and filter names) use this, so they don't change inside a scope.
     *
     * @param  class-string  $class
     * @return class-string
     */
    public static function originalClass(string $class): string
    {
        return str_starts_with($class, self::NAMESPACE.'\\') ? (get_parent_class($class) ?: $class) : $class;
    }

    /**
     * Has the container build guarded subclasses while a scope is open, for Leantime classes that
     * have #[RequiresPermission] methods and no binding of their own.
     */
    public static function install(ContainerContract $container): void
    {
        $container->beforeResolving(function (string $abstract, array $parameters, ContainerContract $app): void {
            if (self::$scopes === []
                || str_starts_with($abstract, self::NAMESPACE.'\\')
                || ! self::inGuardedNamespace($abstract)
                || $app->bound($abstract)
                || ! class_exists($abstract)) {
                return;
            }

            $guarded = self::guardedClass($abstract);
            if ($guarded !== null) {
                $app->bind($abstract, $guarded);
            }
        });
    }

    /**
     * The guarded subclass of a service class, or null when it has no #[RequiresPermission]
     * methods.
     *
     * @param  class-string  $class
     * @return class-string|null
     *
     * @throws \LogicException When the class has permission methods but can't be subclassed: the
     *                         call fails instead of running unchecked.
     */
    public static function guardedClass(string $class): ?string
    {
        if (! array_key_exists($class, self::$guarded)) {
            self::$guarded[$class] = self::load($class) ?? false;
        }

        return self::$guarded[$class] ?: null;
    }

    /**
     * @param  class-string  $class
     * @return class-string|null
     */
    private static function load(string $class): ?string
    {
        $reflection = new \ReflectionClass($class);

        if (! $reflection->isInstantiable() || ! self::hasPermissionMethods($reflection)) {
            return null;
        }

        if ($reflection->isFinal()) {
            throw new \LogicException("Can't check permissions on {$class}: the class is final.");
        }

        $name = 'G'.md5($class.'|'.self::GENERATOR_VERSION.'|'.self::sourceVersion($reflection));
        $guarded = self::NAMESPACE.'\\'.$name;

        if (! class_exists($guarded, false)) {
            $file = self::cacheDirectory().'/'.$name.'.php';

            if (! is_file($file)) {
                self::write($file, self::generate($reflection, $name));
            }

            require_once $file;
        }

        return $guarded;
    }

    private static function hasPermissionMethods(\ReflectionClass $reflection): bool
    {
        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (! $method->isStatic() && $method->getAttributes(RequiresPermission::class) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Changes whenever the class or one of its parents changes, so an edited service gets a newly
     * generated subclass.
     */
    private static function sourceVersion(\ReflectionClass $reflection): string
    {
        // The files' contents, not their times or sizes: an edit that keeps both (same length,
        // within a second) must still invalidate the wrapper. Traits count, since their methods
        // (and attributes) become the class's.
        $files = [];
        for ($class = $reflection; $class !== false; $class = $class->getParentClass()) {
            $files[] = $class->getFileName();
            $files = [...$files, ...self::traitFiles($class)];
        }

        $version = '';
        foreach (array_unique(array_filter($files)) as $file) {
            $version .= $file.':'.(string) @hash_file('xxh128', $file).';';
        }

        return $version;
    }

    /**
     * The files of the traits a class or trait uses, including traits those traits use.
     *
     * @return array<int, string|false>
     */
    private static function traitFiles(\ReflectionClass $class): array
    {
        $files = [];
        foreach ($class->getTraits() as $trait) {
            $files[] = $trait->getFileName();
            $files = [...$files, ...self::traitFiles($trait)];
        }

        return $files;
    }

    private static function cacheDirectory(): string
    {
        $directory = storage_path('framework/cache/guarded-services');

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new \RuntimeException("Can't create {$directory} for the guarded service classes.");
        }

        return $directory;
    }

    /**
     * Writes the class file atomically, so a request never loads a half-written file.
     */
    private static function write(string $file, string $code): void
    {
        $temporary = $file.'.'.bin2hex(random_bytes(6)).'.tmp';

        if (@file_put_contents($temporary, $code) === false || ! @rename($temporary, $file)) {
            @unlink($temporary);

            throw new \RuntimeException("Can't write the guarded service class {$file}.");
        }
    }

    /**
     * The subclass: every public method is overridden with the same signature and passes through
     * {@see self::invoke()}, checked when it declares a permission.
     */
    private static function generate(\ReflectionClass $reflection, string $name): string
    {
        $class = $reflection->getName();
        $methods = [];

        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || $method->isConstructor() || $method->isDestructor() || str_starts_with($method->getName(), '__')) {
                continue;
            }

            $checked = $method->getAttributes(RequiresPermission::class) !== [];

            try {
                $methods[] = self::method($method, $checked);
            } catch (\LogicException $e) {
                if ($checked) {
                    throw new \LogicException("Can't check permissions on {$class}::{$method->getName()}(): {$e->getMessage()}", previous: $e);
                }

                // A method without a permission that can't be copied keeps the parent's code: it
                // just doesn't count as a service call for nesting.
                Log::debug("Guarded services: {$class}::{$method->getName()}() not wrapped: {$e->getMessage()}");
            }
        }

        $readonly = $reflection->isReadOnly() ? 'readonly ' : '';

        return "<?php\n\n// Generated by ".self::class." from {$class}. Don't edit: delete to regenerate.\n\n"
            .'namespace '.self::NAMESPACE.";\n\n"
            .$readonly.'class '.$name.' extends \\'.$class."\n{\n".implode("\n\n", $methods)."\n}\n";
    }

    private static function method(\ReflectionMethod $method, bool $checked): string
    {
        if ($method->isFinal()) {
            throw new \LogicException('the method is final');
        }

        $declaring = $method->getDeclaringClass()->getName();
        $signature = [];
        $forward = [];
        $named = [];
        $captured = [];

        foreach ($method->getParameters() as $parameter) {
            $variable = '$'.$parameter->getName();
            $signature[] = self::parameter($declaring, $parameter);
            $forward[] = ($parameter->isVariadic() ? '...' : '').$variable;
            $captured[] = '&'.$variable;
            $named[] = var_export($parameter->getName(), true).' => '.$variable;
        }

        $returnType = $method->hasReturnType() ? ': '.self::type($declaring, $method->getReturnType()) : '';
        $returns = ! in_array((string) $method->getReturnType(), ['void', 'never'], true);
        $methodName = $method->getName();

        // Only the arguments the caller passed, so a left-out optional project id falls back the
        // way the enforcer intends.
        $params = '\\array_slice(['.implode(', ', $named).'], 0, \\func_num_args())';
        $parentCall = 'parent::'.$methodName.'('.implode(', ', $forward).')';
        $closure = 'function ()'.($captured === [] ? '' : ' use ('.implode(', ', $captured).')').' { return '.$parentCall.'; }';
        $invoke = '\\'.self::class.'::invoke($this, '.var_export($methodName, true).', '.($checked ? 'true' : 'false').', '.$params.', '.$closure.')';

        return '    public function '.($method->returnsReference() ? '&' : '').$methodName.'('.implode(', ', $signature).')'.$returnType."\n    {\n"
            .'        '.($returns ? 'return ' : '').$invoke.";\n    }";
    }

    private static function parameter(string $class, \ReflectionParameter $parameter): string
    {
        $code = $parameter->hasType() ? self::type($class, $parameter->getType()).' ' : '';
        $code .= ($parameter->isPassedByReference() ? '&' : '').($parameter->isVariadic() ? '...' : '').'$'.$parameter->getName();

        if ($parameter->isDefaultValueAvailable()) {
            $code .= ' = '.self::defaultValue($class, $parameter);
        }

        return $code;
    }

    private static function defaultValue(string $class, \ReflectionParameter $parameter): string
    {
        if ($parameter->isDefaultValueConstant()) {
            $constant = (string) $parameter->getDefaultValueConstantName();

            if (str_starts_with($constant, 'self::') || str_starts_with($constant, 'static::')) {
                return '\\'.$class.'::'.substr($constant, strpos($constant, '::') + 2);
            }

            return '\\'.ltrim($constant, '\\');
        }

        $value = $parameter->getDefaultValue();

        if (is_object($value)) {
            throw new \LogicException('unsupported default value for $'.$parameter->getName());
        }

        return var_export($value, true);
    }

    private static function type(string $class, ?\ReflectionType $type): string
    {
        if ($type instanceof \ReflectionUnionType) {
            // An intersection inside a union is parenthesized (A&B)|null; on its own it isn't.
            return implode('|', array_map(
                fn ($part): string => $part instanceof \ReflectionIntersectionType ? '('.self::type($class, $part).')' : self::type($class, $part),
                $type->getTypes()
            ));
        }

        if ($type instanceof \ReflectionIntersectionType) {
            return implode('&', array_map(fn ($part): string => self::type($class, $part), $type->getTypes()));
        }

        if (! $type instanceof \ReflectionNamedType) {
            return '';
        }

        $name = $type->getName();
        $nullable = $type->allowsNull() && ! in_array($name, ['mixed', 'null'], true) ? '?' : '';

        if ($name === 'self') {
            $name = '\\'.$class;
        } elseif ($name === 'parent') {
            $name = '\\'.get_parent_class($class);
        } elseif (! $type->isBuiltin() && $name !== 'static') {
            $name = '\\'.$name;
        }

        return $nullable.$name;
    }

    private static function inGuardedNamespace(string $class): bool
    {
        foreach (self::$namespaces as $namespace) {
            if (str_starts_with($class, $namespace)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The service class a method belongs to: the parent of a guarded subclass.
     *
     * @return class-string
     */
    private static function serviceClass(object $service): string
    {
        return self::isGuarded($service) ? (string) get_parent_class($service) : $service::class;
    }
}
