<?php

namespace Leantime\Domain\Connector\Services;

use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Facades\Cache;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Domain\Connector\Models\Integration as IntegrationModel;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Repositories\Integrations as IntegrationsRepo;
use Leantime\Domain\Connector\Repositories\LeantimeEntities;

class Integrations
{
    /** Seconds a passed review can be confirmed in; after that the file is checked again. */
    public const REVIEW_LIFETIME = 86400;

    /**
     * Session key of the passed review: its token, rows, mappings and entity in one value. The
     * session saves only the keys a request changed, so separate keys could pair one tab's
     * token with another tab's rows when two reviews finish at the same time.
     */
    public const REVIEW_KEY = 'connectorImportReview';

    /**
     * Session key prefix of a claimed review, one key per token, so a claim saved late can't
     * overwrite another tab's.
     */
    private const CLAIMED_KEY_PREFIX = 'connectorImportClaimed_';

    private IntegrationsRepo $integrationRepo;

    private LeantimeEntities $leantimeEntities;

    /**
     * Initializes the service dependencies.
     */
    public function __construct(IntegrationsRepo $integrationRepo, LeantimeEntities $leantimeEntities)
    {
        $this->integrationRepo = $integrationRepo;
        $this->leantimeEntities = $leantimeEntities;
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
        return $this->leantimeEntities->availableLeantimeEntities[$entity]['fields'] ?? [];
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
        if (isset($request['leantimeEntities'])) {
            $entity = $request['leantimeEntities'];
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
            return explode(',', $currentIntegration->fields);
        }

        return $provider->getFields();
    }

    /**
     * Reads the cached import payload (fields + values) of the last passed review.
     *
     * Pairs with Connector::cacheSerializedFieldValues(), which writes it.
     *
     * @api
     *
     * @return array{values: array, fields: array} The decoded values and field mappings
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function getCachedImportPayload(): array
    {
        $review = $this->storedReview();

        return ['values' => $review['values'], 'fields' => $review['fields']];
    }

    /**
     * The token of the rows the last review stored, for the review page's Confirm form.
     *
     * @api
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function getCachedImportToken(): string
    {
        return $this->storedReview()['token'];
    }

    /**
     * The last passed review, decoded with safe_unserialize() to avoid object injection.
     *
     * @return array{token: string, values: array, fields: array, entity: string}
     */
    private function storedReview(): array
    {
        $review = safe_unserialize(session(self::REVIEW_KEY), []);
        $review = is_array($review) ? $review : [];

        return [
            'token' => is_string($review['token'] ?? null) ? $review['token'] : '',
            'values' => is_array($review['values'] ?? null) ? $review['values'] : [],
            'fields' => is_array($review['fields'] ?? null) ? $review['fields'] : [],
            'entity' => is_string($review['entity'] ?? null) ? $review['entity'] : '',
        ];
    }

    /**
     * Hands out the reviewed import payload once, to the Confirm of the review that stored it.
     *
     * The review step stores a token with the rows and puts it in its Confirm form. The rows
     * are handed out only when the submitted token matches, so a Confirm from an older review
     * (another tab reviewed something else since) imports nothing. The first request to claim
     * the token gets the rows; any other (a double click, a reload, a parallel request) gets
     * nothing, even when it read the same session, because the claim is an atomic cache add.
     * The claim is also noted in the session, under a key of its own per token, so a Confirm
     * resent after the cache was cleared still imports nothing. The reviewed rows aren't
     * cleared, so a review another tab stored meanwhile survives.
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
        // Token, rows, mappings and entity are read from one value, so they belong together.
        $review = $this->storedReview();
        $storedToken = $review['token'];

        if ($storedToken === '' || ! hash_equals($storedToken, $token) || empty($review['values']) || empty($review['fields'])) {
            return $nothing;
        }

        // A review is confirmed within its lifetime or not at all. The claim marker is kept an
        // hour past that deadline, so it can't expire while the review could still be claimed.
        $expires = $this->tokenDeadline($storedToken);
        if ($expires === null || $expires <= now()->getTimestamp()) {
            return $nothing;
        }

        // Claimed before, and the cache that recorded it was cleared since.
        $claimedKey = self::CLAIMED_KEY_PREFIX.hash('sha256', $storedToken);
        if (session($claimedKey) === true) {
            return $nothing;
        }

        if (! Cache::add('connector.importClaimed.'.$storedToken, true, now()->setTimestamp($expires)->addHour())) {
            return $nothing;
        }

        // Only a key of its own is written: the session saves just the keys a request changed,
        // so clearing the review here would also clear a review another tab stored while this
        // import ran, and one shared claim key could be overwritten by another tab's late save.
        session([$claimedKey => true]);

        return ['values' => $review['values'], 'fields' => $review['fields'], 'entity' => $review['entity']];
    }

    /**
     * The deadline a review token carries (its part after the last dot, a Unix timestamp), or
     * null for a token without one.
     */
    private function tokenDeadline(string $token): ?int
    {
        $deadline = substr((string) strrchr($token, '.'), 1);

        return ctype_digit($deadline) ? (int) $deadline : null;
    }

    /**
     * Clears the cached import payload and its token.
     *
     * @api
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function forgetCachedImportPayload(): void
    {
        session()->forget(self::REVIEW_KEY);
    }
}
