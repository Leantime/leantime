<?php

namespace Unit\app\Core\Auth\Permissions;

use Leantime\Core\Auth\Permissions\GuardedServices;
use Leantime\Core\Auth\Permissions\PermissionEnforcer;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Events\DispatchesEvents;
use Leantime\Core\Exceptions\AuthorizationException;
use Unit\TestCase;

/**
 * Service methods called by an entry point (JSON-RPC, MCP) check their own #[RequiresPermission]:
 * the outermost call only, with the arguments it was given, and nothing outside a scope.
 */
final class GuardedServicesTest extends TestCase
{
    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> Checks the enforcer ran. */
    private array $checked = [];

    /** @var list<string> Methods the person may not call. */
    private array $denied = [];

    protected function setUp(): void
    {
        parent::setUp();

        GuardedServices::$namespaces[] = 'Unit\\';
        GuardedServices::install(app());
        GuardedTestService::$ran = [];

        $enforcer = $this->createMock(PermissionEnforcer::class);
        $enforcer->method('enforce')->willReturnCallback(function (object|string $class, string $method, array $params = []): void {
            $class = is_object($class) ? $class::class : $class;
            $this->checked[] = [$class, $method, $params];

            if (in_array($method, $this->denied, true)) {
                throw new AuthorizationException;
            }
        });
        app()->instance(PermissionEnforcer::class, $enforcer);
    }

    protected function tearDown(): void
    {
        GuardedServices::$namespaces = ['Leantime\\'];

        parent::tearDown();
    }

    public function test_outside_a_scope_nothing_is_checked(): void
    {
        $this->denied = ['getThing'];

        app(GuardedTestService::class)->getThing(9);

        $this->assertSame([], $this->checked);
        $this->assertSame(['getThing'], GuardedTestService::$ran);
    }

    public function test_the_outermost_call_is_checked_with_its_arguments_by_name(): void
    {
        GuardedServices::scope(fn () => app(GuardedTestService::class)->getThing(9, false));

        $this->assertSame([[GuardedTestService::class, 'getThing', ['projectId' => 9, 'withDetails' => false]]], $this->checked);
    }

    public function test_arguments_left_out_are_not_passed_to_the_check(): void
    {
        GuardedServices::scope(fn () => app(GuardedTestService::class)->getThing(9));

        $this->assertSame([[GuardedTestService::class, 'getThing', ['projectId' => 9]]], $this->checked);
    }

    public function test_a_refused_method_does_not_run(): void
    {
        $this->denied = ['getThing'];

        try {
            GuardedServices::scope(fn () => app(GuardedTestService::class)->getThing(9));
            $this->fail('getThing() ran without permission.');
        } catch (AuthorizationException) {
            $this->assertSame([], GuardedTestService::$ran);
        }
    }

    public function test_calls_inside_a_checked_method_are_not_checked_again(): void
    {
        GuardedServices::scope(fn () => app(GuardedTestService::class)->getThingAndHelper(9));

        $this->assertSame(['getThingAndHelper'], array_column($this->checked, 1));
        $this->assertSame(['getThing', 'helper', 'getThingAndHelper'], GuardedTestService::$ran);
    }

    public function test_calls_inside_a_method_without_a_permission_are_not_checked_either(): void
    {
        // Like JSON-RPC: only the method the entry point calls counts, attribute or not.
        GuardedServices::scope(fn () => app(GuardedTestService::class)->unguardedWrapper(9));

        $this->assertSame([], $this->checked);
        $this->assertSame(['getThing', 'helper'], GuardedTestService::$ran);
    }

    public function test_the_entry_point_chooses_the_exception_for_a_refusal(): void
    {
        $this->denied = ['getThing'];

        $this->expectException(\DomainException::class);

        GuardedServices::scope(
            fn () => app(GuardedTestService::class)->getThing(9),
            fn (AuthorizationException $e): \DomainException => new \DomainException('refused', previous: $e)
        );
    }

    public function test_a_refusal_from_the_service_itself_is_mapped_the_same_way(): void
    {
        $this->expectException(\DomainException::class);

        GuardedServices::scope(
            fn () => app(GuardedTestService::class)->refuses(),
            fn (AuthorizationException $e): \DomainException => new \DomainException('refused', previous: $e)
        );
    }

    public function test_a_refusal_from_an_unguarded_service_is_mapped_too(): void
    {
        // No #[RequiresPermission] methods, so no guarded subclass; it refuses in its own code.
        $this->assertNull(GuardedServices::guardedClass(SelfCheckingTestService::class));

        $this->expectException(\DomainException::class);

        GuardedServices::scope(
            fn () => app(SelfCheckingTestService::class)->upload(),
            fn (AuthorizationException $e): \DomainException => new \DomainException('refused', previous: $e)
        );
    }

    public function test_call_checks_a_service_the_container_already_holds(): void
    {
        // A singleton or test double isn't a guarded subclass: it's checked against the class asked for.
        app()->instance(GuardedTestService::class, new GuardedTestService);
        $this->denied = ['getThing'];

        $this->expectException(AuthorizationException::class);

        try {
            GuardedServices::call(GuardedTestService::class, 'getThing', [9, true]);
        } finally {
            $this->assertSame([[GuardedTestService::class, 'getThing', ['projectId' => 9, 'withDetails' => true]]], $this->checked);
            $this->assertSame([], GuardedTestService::$ran);
        }
    }

    public function test_call_resolves_a_guarded_service_and_checks_it(): void
    {
        $result = GuardedServices::call(GuardedTestService::class, 'getThing', [9, true]);

        $this->assertSame('thing', $result);
        $this->assertSame([[GuardedTestService::class, 'getThing', ['projectId' => 9, 'withDetails' => true]]], $this->checked);
    }

    public function test_call_names_arguments_after_the_class_asked_for(): void
    {
        // A bound implementation calls the parameter $id; the permission is declared on
        // $projectId by the class asked for, so that's the name the check gets.
        app()->instance(GuardedTestService::class, new RenamingTestService);

        GuardedServices::call(GuardedTestService::class, 'getThing', [9]);

        $this->assertSame([[GuardedTestService::class, 'getThing', ['projectId' => 9]]], $this->checked);
    }

    public function test_intersection_types_are_generated_as_php_accepts_them(): void
    {
        // Standalone A&B without parentheses; inside a union, (A&B)|null.
        $guarded = GuardedServices::guardedClass(IntersectionTestService::class);

        $this->assertNotNull($guarded);
        $this->assertTrue(is_subclass_of($guarded, IntersectionTestService::class));
    }

    public function test_the_guarded_class_is_cached_as_a_file(): void
    {
        $guarded = GuardedServices::guardedClass(GuardedTestService::class);

        $file = (new \ReflectionClass($guarded))->getFileName();

        $this->assertStringStartsWith(storage_path('framework/cache/guarded-services/'), $file);
        $this->assertFileExists($file);
    }

    public function test_events_keep_the_service_name_inside_a_scope(): void
    {
        // Event and filter names come from the class. Listeners registered for the service's
        // own name must still match when it runs as a guarded subclass.
        $context = GuardedServices::scope(fn () => app(GuardedTestService::class)->eventContext());

        $this->assertSame('unit.app.core.auth.permissions.guardedtestservice.saved', $context);
        $this->assertSame(GuardedTestService::class, GuardedServices::originalClass(get_class(GuardedServices::scope(fn () => app(GuardedTestService::class)))));
    }

    /**
     * The container can't hand out a guarded subclass for a class that is already bound (a
     * singleton, an instance, a factory), so its permission methods would run unchecked inside
     * an MCP tool call. None is bound today; bind it to GuardedServices::guardedClass() or leave
     * it unbound.
     */
    public function test_no_service_with_permission_methods_is_bound_in_the_container(): void
    {
        $bound = [];

        foreach (array_keys(app()->getBindings()) as $abstract) {
            if (str_starts_with($abstract, 'Leantime\\') && class_exists($abstract) && GuardedServices::guardedClass($abstract) !== null) {
                $bound[] = $abstract;
            }
        }

        $this->assertSame([], $bound);
    }

    public function test_the_cached_class_changes_when_the_source_changes_even_at_the_same_size_and_time(): void
    {
        $file = storage_path('framework/cache/guarded-source-test.php');
        file_put_contents($file, "<?php\nclass GuardedSourceVersionFixture { #[\\Leantime\\Core\\Auth\\Permissions\\RequiresPermission('a.view')] public function a(): void {} }\n");
        require_once $file;
        $version = new \ReflectionMethod(GuardedServices::class, 'sourceVersion');
        $reflection = new \ReflectionClass('GuardedSourceVersionFixture');

        $before = $version->invoke(null, $reflection);
        $mtime = filemtime($file);

        // Same length, same modification time, different permission.
        file_put_contents($file, "<?php\nclass GuardedSourceVersionFixture { #[\\Leantime\\Core\\Auth\\Permissions\\RequiresPermission('b.edit')] public function a(): void {} }\n");
        touch($file, $mtime);
        clearstatcache();

        $this->assertNotSame($before, $version->invoke(null, $reflection));

        unlink($file);
    }

    public function test_the_cached_class_follows_traits_used_by_traits(): void
    {
        // A service uses trait A, which uses trait B: an edit to B must change the key too.
        $dir = storage_path('framework/cache/guarded-trait-test');
        @mkdir($dir, 0777, true);
        file_put_contents($dir.'/b.php', "<?php\ntrait GuardedNestedTraitB { public function b(): void {} }\n");
        file_put_contents($dir.'/a.php', "<?php\ntrait GuardedNestedTraitA { use GuardedNestedTraitB; }\n");
        file_put_contents($dir.'/s.php', "<?php\nclass GuardedNestedTraitService { use GuardedNestedTraitA; }\n");
        require_once $dir.'/b.php';
        require_once $dir.'/a.php';
        require_once $dir.'/s.php';
        $version = new \ReflectionMethod(GuardedServices::class, 'sourceVersion');
        $reflection = new \ReflectionClass('GuardedNestedTraitService');

        $before = $version->invoke(null, $reflection);
        file_put_contents($dir.'/b.php', "<?php\ntrait GuardedNestedTraitB { public function c(): void {} }\n");
        clearstatcache();

        $this->assertNotSame($before, $version->invoke(null, $reflection));

        array_map(unlink(...), glob($dir.'/*.php'));
        rmdir($dir);
    }

    public function test_a_class_without_permission_methods_is_not_guarded(): void
    {
        $this->assertNull(GuardedServices::guardedClass(\stdClass::class));
    }

    /**
     * Every core domain service with #[RequiresPermission] methods gets a guarded subclass that
     * keeps its signatures. One that can't would fail every JSON-RPC and MCP call to it.
     */
    public function test_every_core_service_with_permission_methods_can_be_guarded(): void
    {
        $guarded = 0;

        foreach (glob(APP_ROOT.'/app/Domain/*/Services/*.php') as $file) {
            $class = 'Leantime\\Domain\\'.basename(dirname($file, 2)).'\\Services\\'.basename($file, '.php');
            if (! class_exists($class) || ! (new \ReflectionClass($class))->isInstantiable()) {
                continue;
            }

            $subclass = GuardedServices::guardedClass($class);
            if ($subclass !== null) {
                $this->assertTrue(is_subclass_of($subclass, $class), $class);
                $guarded++;
            }
        }

        $this->assertGreaterThan(20, $guarded);
    }
}

class GuardedTestService
{
    use DispatchesEvents;

    /** @var list<string> */
    public static array $ran = [];

    #[RequiresPermission('things.view', projectIdParam: 'projectId')]
    public function getThing(int $projectId, bool $withDetails = true): string
    {
        self::$ran[] = 'getThing';

        return 'thing';
    }

    #[RequiresPermission('things.view', projectIdParam: 'projectId')]
    public function getThingAndHelper(int $projectId): void
    {
        $this->getThing($projectId);
        $this->helper();
        self::$ran[] = 'getThingAndHelper';
    }

    public function unguardedWrapper(int $projectId): void
    {
        $this->getThing($projectId);
        $this->helper();
    }

    #[RequiresPermission('things.manage')]
    public function helper(): void
    {
        self::$ran[] = 'helper';
    }

    #[RequiresPermission('things.view')]
    public function refuses(): void
    {
        throw new AuthorizationException;
    }

    public function eventContext(): string
    {
        return static::get_event_context('saved');
    }
}

class SelfCheckingTestService
{
    public function upload(): void
    {
        throw new AuthorizationException;
    }
}

class RenamingTestService extends GuardedTestService
{
    public function getThing(int $id, bool $withDetails = true): string
    {
        return 'thing';
    }
}

class IntersectionTestService
{
    #[RequiresPermission('things.view')]
    public function both(\Countable&\Traversable $items, (\Countable&\Traversable)|null $more = null): int
    {
        return count($items);
    }
}
