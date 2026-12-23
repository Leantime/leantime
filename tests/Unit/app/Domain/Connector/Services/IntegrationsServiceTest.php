<?php

namespace Unit\app\Domain\Connector\Services;

use Leantime\Domain\Connector\Models\Integration as IntegrationModel;
use Leantime\Domain\Connector\Repositories\Integrations as IntegrationsRepo;
use Leantime\Domain\Connector\Repositories\LeantimeEntities;
use Leantime\Domain\Connector\Services\Integrations;
use Leantime\Domain\Connector\Services\ReviewedRows;
use Unit\TestCase;

/**
 * Unit tests for the integration-wizard orchestration extracted from the
 * Connector\Integration controller into the Integrations service.
 */
final class IntegrationsServiceTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /**
     * Builds the service with a real (DB-free) LeantimeEntities repo and a
     * stubbed integration repository.
     */
    private function makeService(array $repoOverrides = []): Integrations
    {
        return new Integrations(
            $this->make(IntegrationsRepo::class, $repoOverrides),
            new LeantimeEntities,
        );
    }

    public function test_get_entity_fields_returns_field_map_for_known_entity(): void
    {
        $fields = $this->makeService()->getEntityFields('tickets');

        $this->assertArrayHasKey('headline', $fields);
        $this->assertSame('Title', $fields['headline']['name']);
    }

    public function test_get_entity_fields_returns_empty_array_for_unknown_entity(): void
    {
        $this->assertSame([], $this->makeService()->getEntityFields('does-not-exist'));
    }

    public function test_get_available_entities_includes_core_entities(): void
    {
        $entities = $this->makeService()->getAvailableEntities();

        $this->assertArrayHasKey('tickets', $entities);
        $this->assertArrayHasKey('projects', $entities);
        $this->assertArrayHasKey('users', $entities);
    }

    public function test_resolve_provider_fields_uses_stored_fields_when_present(): void
    {
        $integration = new IntegrationModel;
        $integration->fields = 'colA,colB,colC';

        $provider = new class
        {
            public function getFields(): array
            {
                return ['providerOnly'];
            }
        };

        $result = $this->makeService()->resolveProviderFields($integration, $provider);

        $this->assertSame(['colA', 'colB', 'colC'], $result);
    }

    public function test_resolve_provider_fields_falls_back_to_provider(): void
    {
        $integration = new IntegrationModel;
        $integration->fields = '';

        $provider = new class
        {
            public function getFields(): array
            {
                return ['fieldFromProvider'];
            }
        };

        $result = $this->makeService()->resolveProviderFields($integration, $provider);

        $this->assertSame(['fieldFromProvider'], $result);
    }

    public function test_resolve_import_entity_uses_request_value_and_persists(): void
    {
        session()->forget('currentImportEntity');

        $patchCalls = [];
        $service = $this->makeService([
            'patch' => function ($id, $params) use (&$patchCalls): bool {
                $patchCalls[] = [$id, $params];

                return true;
            },
        ]);

        $integration = new IntegrationModel;
        $integration->id = 42;

        $entity = $service->resolveImportEntity(['leantimeEntities' => 'tickets'], $integration);

        $this->assertSame('tickets', $entity);
        $this->assertSame('tickets', $integration->entity);
        $this->assertSame('tickets', session('currentImportEntity'));
        $this->assertSame([[42, ['entity' => 'tickets']]], $patchCalls);
    }

    public function test_resolve_import_entity_falls_back_to_session(): void
    {
        session(['currentImportEntity' => 'projects']);

        $patchCalls = [];
        $service = $this->makeService([
            'patch' => function ($id, $params) use (&$patchCalls): bool {
                $patchCalls[] = [$id, $params];

                return true;
            },
        ]);

        $integration = new IntegrationModel;
        $integration->id = 7;

        $entity = $service->resolveImportEntity([], $integration);

        $this->assertSame('projects', $entity);
        $this->assertSame('projects', $integration->entity);
        $this->assertSame([[7, ['entity' => 'projects']]], $patchCalls);
    }

    public function test_resolve_import_entity_returns_null_when_unresolvable(): void
    {
        session(['currentImportEntity' => '']);

        $patched = false;
        $service = $this->makeService([
            'patch' => function () use (&$patched): bool {
                $patched = true;

                return true;
            },
        ]);

        $integration = new IntegrationModel;
        $integration->id = 1;

        $entity = $service->resolveImportEntity([], $integration);

        $this->assertNull($entity);
        $this->assertFalse($patched, 'No record should be patched when the entity cannot be resolved');
    }

    public function test_get_cached_import_payload_reads_the_reviewed_rows(): void
    {
        $fields = [['sourceField' => 'a', 'leantimeField' => 'headline']];
        $values = [['a' => 'Hello']];

        (new ReviewedRows)->store($fields, $values, 'tickets');

        $payload = $this->makeService()->getCachedImportPayload();

        $this->assertSame($fields, $payload['fields']);
        $this->assertSame($values, $payload['values']);
        $this->assertSame('tickets', $payload['entity']);
        $this->assertNull(session('serValues'), 'the rows are kept in a file, not in the session');
    }

    public function test_get_cached_import_payload_defaults_to_empty_arrays(): void
    {
        (new ReviewedRows)->forget();

        $payload = $this->makeService()->getCachedImportPayload();

        $this->assertSame([], $payload['fields']);
        $this->assertSame([], $payload['values']);
    }

    public function test_plugins_add_their_own_fields_for_an_entity(): void
    {
        \Leantime\Core\Events\EventDispatcher::add_filter_listener(
            \Leantime\Domain\Connector\Events\ImportFieldsFilter::class,
            fn (array $fields, \Leantime\Domain\Connector\Events\ImportFieldsFilter $filter): array => $filter->entity === 'tickets'
                ? $fields + ['plugin:CustomFields:12' => ['name' => 'Budget code (custom field)']]
                : $fields
        );

        $this->assertSame('Budget code (custom field)', $this->makeService()->getEntityFields('tickets')['plugin:CustomFields:12']['name'] ?? null);
        $this->assertArrayNotHasKey('plugin:CustomFields:12', $this->makeService()->getEntityFields('projects'));
    }

    public function test_plugin_fields_are_offered_only_where_the_plugin_gets_their_values(): void
    {
        // Listeners stay registered for the rest of the run: this one only acts during this test.
        $active = true;
        \Leantime\Core\Events\EventDispatcher::add_filter_listener(
            \Leantime\Domain\Connector\Events\ImportFieldsFilter::class,
            function (array $fields) use (&$active) {
                return $active ? $fields + ['plugin:Everywhere:1' => ['name' => 'Everywhere']] : $fields;
            }
        );

        try {
            $service = $this->makeService();
            foreach (['tickets', 'milestones'] as $entity) {
                $this->assertArrayHasKey('plugin:Everywhere:1', $service->getEntityFields($entity), $entity.' hands plugin values back');
            }
            foreach (['projects', 'users', 'ideas', 'goals'] as $entity) {
                $fields = $service->getEntityFields($entity);
                $this->assertArrayNotHasKey('plugin:Everywhere:1', $fields, $entity.' would drop the values');
                $this->assertNotSame([], $fields, $entity.' keeps its own fields');
            }
        } finally {
            $active = false;
        }
    }
}
