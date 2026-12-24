<?php

namespace Tests\Unit\app\Core\Auth\Permissions;

use Illuminate\Support\Facades\Cache;
use Leantime\Core\Auth\Contracts\ChecksProjectAccess;
use Leantime\Core\Auth\Permissions\PermissionRepository;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Auth\RoleResolver;

/**
 * The role -> permission grant map comes from the instance's own database, so it is cached on the
 * default (instance-scoped) store, never the shared installation store: on a multi-tenant host
 * that one key served every tenant whichever grant map was rebuilt last. An empty map (unseeded
 * role tables) is never cached, so a seed or reseed takes effect on the next request.
 */
final class PermissionServiceCacheTest extends \Unit\TestCase
{
    use \Codeception\Test\Feature\Stub;

    private int $mapReads = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.stores.installation' => ['driver' => 'array'],
            'cache.stores.instance' => ['driver' => 'array'],
            'cache.default' => 'instance',
        ]);
        Cache::forgetDriver(['installation', 'instance']);
    }

    /**
     * @param  array<string, array<int, string>>  $grantMap
     */
    private function service(array $grantMap): PermissionService
    {
        $repo = $this->make(PermissionRepository::class, [
            'getRolePermissionMap' => function () use ($grantMap): array {
                $this->mapReads++;

                return $grantMap;
            },
        ]);

        return new PermissionService(
            $repo,
            $this->makeEmpty(RoleResolver::class),
            $this->makeEmpty(ChecksProjectAccess::class),
            $this->allModulesOn(),
        );
    }

    public function test_the_grant_map_is_cached_on_the_instance_store_not_the_shared_installation_store(): void
    {
        $service = $this->service(['owner' => ['users.view']]);

        $this->assertTrue($service->roleHasPermission('owner', 'users.view'));
        $this->assertTrue($service->roleHasPermission('owner', 'users.view'));

        $this->assertSame(1, $this->mapReads, 'The map is read from the database once, then served from cache');
        $this->assertNotNull(Cache::store()->get('leantime.permissionMap'));
        $this->assertNull(Cache::store('installation')->get('leantime.permissionMap'), 'Never on the store shared by every tenant');
    }

    public function test_an_empty_grant_map_is_read_once_per_request_and_not_cached(): void
    {
        $service = $this->service([]);

        $this->assertFalse($service->roleHasPermission('owner', 'users.view'));
        $this->assertFalse($service->roleHasPermission('owner', 'users.view'));

        $this->assertSame(1, $this->mapReads, 'A page full of checks reads (and logs) an unseeded map once');
        $this->assertNull(Cache::store()->get('leantime.permissionMap'), 'Not cached across requests, so a reseed takes effect on the next one');

        $service->flushCache();
        $service->roleHasPermission('owner', 'users.view');
        $this->assertSame(2, $this->mapReads, 'A seed in this request (which flushes) is picked up at once');

        $this->service([])->roleHasPermission('owner', 'users.view');
        $this->assertSame(3, $this->mapReads, 'The next request reads the tables again');
    }

    public function test_flush_cache_forgets_the_instance_copy(): void
    {
        $service = $this->service(['owner' => ['users.view']]);
        $service->roleHasPermission('owner', 'users.view');

        $service->flushCache();

        $this->assertNull(Cache::store()->get('leantime.permissionMap'));
    }

    public function test_a_page_full_of_checks_reads_the_cache_once(): void
    {
        $service = $this->service(['owner' => ['users.view']]);
        $this->assertTrue($service->roleHasPermission('owner', 'users.view'));

        Cache::store()->forget('leantime.permissionMap');
        $this->assertTrue($service->roleHasPermission('owner', 'users.view'));
        $this->assertSame(1, $this->mapReads, 'Later checks use the map this request already read');
    }

    public function test_the_next_queued_job_sees_grants_another_process_changed(): void
    {
        $service = $this->service(['owner' => ['users.view']]);
        $this->assertTrue($service->roleHasPermission('owner', 'users.view'));

        // Another process changed the role and saved the new map; the worker starts its next job.
        Cache::store()->forever('leantime.permissionMap', ['owner' => []]);
        $service->forgetResolvedProjects();

        $this->assertFalse($service->roleHasPermission('owner', 'users.view'));
    }

    public function test_the_permission_vocabulary_is_read_once_per_request_and_again_after_a_flush(): void
    {
        $reads = 0;
        $repo = $this->make(PermissionRepository::class, [
            'getAllPermissions' => function () use (&$reads): array {
                $reads++;

                return [['permissionKey' => 'tickets.view', 'isProjectScoped' => 1]];
            },
        ]);
        $service = new PermissionService($repo, $this->makeEmpty(RoleResolver::class), $this->makeEmpty(ChecksProjectAccess::class), $this->allModulesOn());

        $this->assertTrue($service->isProjectScoped('tickets.view'));
        Cache::store()->forget('leantime.permissionMeta');
        $this->assertTrue($service->isManagedPermission('tickets.view'));
        $this->assertSame(1, $reads);

        $service->flushCache();
        $this->assertTrue($service->isManagedPermission('tickets.view'));
        $this->assertSame(2, $reads);
    }
}
