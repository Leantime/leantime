<?php

namespace Leantime\Domain\Connector\Services;

use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Facades\Cache;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Domain\Connector\Events\ImportFieldsFilter;
use Leantime\Domain\Connector\Events\ItemsImported;
use Leantime\Domain\Connector\Models\Integration as IntegrationModel;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Repositories\Integrations as IntegrationsRepo;
use Leantime\Domain\Connector\Repositories\LeantimeEntities;

class Integrations
{
    private IntegrationsRepo $integrationRepo;

    private LeantimeEntities $leantimeEntities;

    /**
     * Initializes the service dependencies.
     */
    private ReviewedRows $reviewedRows;

    public function __construct(IntegrationsRepo $integrationRepo, LeantimeEntities $leantimeEntities, ?ReviewedRows $reviewedRows = null)
    {
        $this->integrationRepo = $integrationRepo;
        $this->leantimeEntities = $leantimeEntities;
        $this->reviewedRows = $reviewedRows ?? new ReviewedRows;
    }

    /**
     * Gets a single integration by id.
     *
     * @api
     *
     * @param  int  $id  Integration id
     * @return object|array|false The integration record or false when not found
     *
     * @throws BindingResolutionException
     * @throws \ReflectionException
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function get(int $id): object|array|false
    {
        return $this->integrationRepo->get($id);
    }

    /**
     * Updates a ticket from an integration. Not yet implemented.
     *
     * @api
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function updateTicket(object|array $object): bool
    {
        // TODO: Implement update() method.
        return false;
    }

    /**
     * Creates a new integration record.
     *
     * @api
     *
     * @throws \ReflectionException
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function create(object|array $object): int|false
    {
        return $this->integrationRepo->insert($object);
    }

    /**
     * Deletes an integration. Not yet implemented.
     *
     * @api
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function delete(int $id): bool
    {
        // TODO: Implement delete() method.
        return false;
    }

    /**
     * Returns all integrations matching the given search params. Not yet implemented.
     *
     * @api
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function getAll(?array $searchparams = null): array|false
    {
        // TODO: Implement getAll() method.
        return false;
    }

    /**
     * Patches an integration record with the given values.
     *
     * @api
     *
     * @param  int  $id  Integration id
     * @param  array  $params  Column => value pairs to update
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function patch(int $id, array $params): bool
    {
        return $this->integrationRepo->patch($id, $params);
    }

    /**
     * Returns the list of Leantime entities available as import targets.
     *
     * @api
     *
     * @return array Map of entity key => entity definition
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function getAvailableEntities(): array
    {
        return $this->leantimeEntities->availableLeantimeEntities;
    }

    /**
     * Returns the available field definitions for a given Leantime entity.
     *
     * @api
     *
     * @param  string  $entity  Entity key (e.g. tickets, projects, users)
     * @return array Map of field key => field definition
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function getEntityFields(string $entity): array
    {
        // Plugins add their own fields here (see ImportFieldsFilter).
        $fields = ImportFieldsFilter::dispatch(fields: $this->leantimeEntities->availableLeantimeEntities[$entity]['fields'] ?? [], entity: $entity);
        $fields = is_array($fields) ? $fields : [];

        // Only imports that hand plugin values back (ItemsImported) offer plugin fields.
        if (! in_array($entity, ItemsImported::ENTITIES, true)) {
            $fields = array_filter($fields, fn ($key) => ! str_starts_with((string) $key, ImportFieldsFilter::PLUGIN_PREFIX), ARRAY_FILTER_USE_KEY);
        }

        return $fields;
    }

    /**
     * Resolves the import entity for the fields-mapping step.
     *
     * Encapsulates the request/session fallback chain: prefers the submitted
     * leantimeEntities value (persisting it to the session), otherwise falls
     * back to the previously stored session entity. When an entity is resolved
     * it hydrates the given integration model and patches the integration record.
     *
     * @api
     *
     * @param  array  $request  Request parameters (expects optional 'leantimeEntities')
     * @param  IntegrationModel  $currentIntegration  Integration model to hydrate with the resolved entity
     * @return string|null The resolved entity key, or null when no entity could be determined
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function resolveImportEntity(array $request, IntegrationModel $currentIntegration): ?string
    {
        if (array_key_exists('leantimeEntities', $request)) {
            // Asked on this request: nothing chosen (or something unknown) is no choice.
            $entity = (string) $request['leantimeEntities'];
            if (! array_key_exists($entity, $this->getAvailableEntities())) {
                return null;
            }
            session(['currentImportEntity' => $entity]);
        } elseif (session()->exists('currentImportEntity') && session('currentImportEntity') != '') {
            $entity = session('currentImportEntity');
        } else {
            return null;
        }

        $currentIntegration->entity = $entity;

        $this->patch($currentIntegration->id, ['entity' => $entity]);

        return $entity;
    }

    /**
     * Resolves the provider fields used in the fields-mapping step.
     *
     * Uses the persisted integration fields when present, otherwise falls back
     * to the live provider fields.
     *
     * @api
     *
     * @param  IntegrationModel  $currentIntegration  Integration model that may carry stored fields
     * @param  object  $provider  Provider instance exposing getFields()
     * @return array List of provider field identifiers
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function resolveProviderFields(IntegrationModel $currentIntegration, object $provider): array
    {
        if (isset($currentIntegration->fields) && $currentIntegration->fields != '') {
            // Stored as a JSON list (headings may contain commas), or comma-separated by older uploads.
            $decoded = json_decode((string) $currentIntegration->fields, true);
            if (is_array($decoded)) {
                return array_values(array_map('strval', $decoded));
            }

            return explode(',', $currentIntegration->fields);
        }

        return $provider->getFields();
    }

    /**
     * Reads the rows the last review stored (see ReviewedRows), without claiming them.
     *
     * @api
     *
     * @return array{values: array, fields: array, entity: string} The rows, mappings and entity.
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function getCachedImportPayload(): array
    {
        return $this->reviewedRows->load();
    }

    /**
     * The token of the rows the last review stored, for the review page's Confirm form.
     *
     * @api
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function getCachedImportToken(): string
    {
        return $this->reviewedRows->token();
    }

    /**
     * Hands out the reviewed import payload once, to the Confirm of the review that stored it.
     *
     * The review step stores a token with the rows and puts it in its Confirm form. The rows
     * are handed out only when the submitted token matches, so a Confirm from an older review
     * (another tab reviewed something else since) imports nothing. The first request to claim
     * the token gets the rows; any other (a double click, a reload, a parallel request) gets
     * nothing, even when it read the stored rows before the first one removed them, because
     * the claim is an atomic cache add. The claim leaves the session alone, so a review that
     * another tab stored meanwhile can still be confirmed.
     *
     * @api
     *
     * @param  string  $token  The token the Confirm form submitted.
     * @return array{values: array, fields: array, entity: string} The rows, their mappings and
     *                                                             the reviewed entity; empty when
     *                                                             there is nothing to import.
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function claimCachedImportPayload(string $token): array
    {
        $nothing = ['values' => [], 'fields' => [], 'entity' => ''];
        $payload = $this->getCachedImportPayload();
        $storedToken = $this->getCachedImportToken();

        if ($storedToken === '' || ! hash_equals($storedToken, $token) || empty($payload['values']) || empty($payload['fields'])) {
            return $nothing;
        }

        if (! Cache::add('connector.importClaimed.'.$storedToken, true, now()->addDay())) {
            return $nothing;
        }

        // Only this review's file: clearing the session too would also clear a review another
        // tab stored meanwhile (see ReviewedRows::discard()).
        $this->reviewedRows->discard($storedToken);

        return $payload;
    }

    /**
     * Clears the cached import payload and its token.
     *
     * @api
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function forgetCachedImportPayload(): void
    {
        $this->reviewedRows->forget();
    }
}
