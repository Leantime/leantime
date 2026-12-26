<?php

namespace Leantime\Domain\Setting\Repositories;

use Exception;
use Illuminate\Database\ConnectionInterface;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Core\Support\Installation;
use Leantime\Domain\Setting\Services\SettingCache;

class Setting
{
    /** The setting holding this installation's id ({@see \Leantime\Domain\Setting\Services\Setting::getCompanyId()}). */
    public const INSTALL_ID = 'companysettings.telemetry.anonymousId';

    /** Settings whose absence is never cached: a stale "not set" must not hide a stored value. */
    private const NEVER_CACHED_AS_MISSING = [self::INSTALL_ID];

    private ConnectionInterface $db;

    private SettingCache $cache;

    public array $applications = [
        'general' => 'General',
    ];

    /**
     * __construct - neu db connection
     */
    public function __construct(DbCore $db, SettingCache $cache)
    {
        $this->db = $db->getConnection();
        $this->cache = $cache;
    }

    /**
     * @return false|mixed
     */
    public function getSetting(string $type, mixed $default = false): mixed
    {
        if ($this->checkIfInstalled() === false) {
            return false;
        }

        // Check cache first
        $cachedValue = $this->cache->get($type);
        if ($cachedValue !== null) {
            return $cachedValue;
        }

        try {
            $result = $this->db->table('zp_settings')
                ->where('key', $type)
                ->limit(1)
                ->first();

            if ($result !== null && isset($result->value)) {
                // Store in cache for future requests
                $this->cache->set($type, $result->value);

                return $result->value;
            }

            // value is not in the db, which is fine. Let's cache that too
            $this->cacheMissing($type);

            return $default;
        } catch (Exception $e) {
            report($e);

            return false;
        }
    }

    /**
     * Reads a setting from the database, whatever the cache holds, and caches the value found.
     *
     * Unlike {@see getSetting()} it tells "no such row" (null) apart from a database that can't
     * answer (throws), for callers that create the setting when it doesn't exist.
     *
     * @param  string  $type  The setting key.
     * @return string|null The stored value; null when there is no row (or it holds NULL).
     *
     * @throws Exception When the database can't be read.
     */
    public function getStoredSetting(string $type): ?string
    {
        $value = $this->db->table('zp_settings')
            ->where('key', $type)
            ->limit(1)
            ->first()?->value;

        if ($value === null) {
            return null;
        }

        $this->cache->set($type, $value);

        return (string) $value;
    }

    /**
     * Remembers that a setting has no row, so the next read doesn't ask the database again.
     */
    private function cacheMissing(string $type): void
    {
        if (! in_array($type, self::NEVER_CACHED_AS_MISSING, true)) {
            $this->cache->set($type, false);
        }
    }

    /**
     * Writes a setting and keeps the cache in step with what the database confirmed.
     *
     * The new value is cached only when the write reports success. On a false result the
     * cached copy is dropped instead, so the next getSetting() reads the stored row:
     * updateOrInsert() also returns false when an existing row matched but nothing changed
     * (drivers that count changed rather than matched rows), and only the database can tell
     * that benign no-op apart from a lost write.
     *
     * @param  string  $type  The setting key.
     * @param  mixed  $value  The value to store.
     * @return bool True when the write reported success; false when Leantime is not installed or the write reported nothing written.
     */
    public function saveSetting(string $type, mixed $value): bool
    {
        if ($this->checkIfInstalled() === false) {
            return false;
        }

        $saved = $this->db->table('zp_settings')
            ->updateOrInsert(
                ['key' => $type],
                ['value' => $value]
            );

        if (! $saved) {
            $this->cache->forget($type);

            return false;
        }

        $this->cache->set($type, $value);

        return true;
    }

    /**
     * Inserts a setting only when the key does not exist yet, atomically.
     *
     * Relies on the primary key on zp_settings.key (INSERT IGNORE / ON CONFLICT DO NOTHING), so
     * concurrent callers can never overwrite each other: exactly one insert wins.
     *
     * @param  string  $type  The setting key.
     * @param  mixed  $value  The value to store.
     * @return bool True when this call inserted the row; false when the key already existed or Leantime is not installed.
     */
    public function addSettingIfAbsent(string $type, mixed $value): bool
    {
        if ($this->checkIfInstalled() === false) {
            return false;
        }

        $inserted = $this->db->table('zp_settings')->insertOrIgnore(['key' => $type, 'value' => $value]) > 0;

        // Either way the stored row is now authoritative; drop any cached copy (including a cached miss).
        $this->cache->forget($type);

        return $inserted;
    }

    /**
     * Retrieves multiple settings in a single query.
     *
     * @param  array<string>  $keys  The setting keys to fetch.
     * @param  bool  $useCache  False reads every key from the database, neither reading nor
     *                          writing the cache — for long-running callers (queue workers)
     *                          whose in-memory copy may predate another process's save. The
     *                          cache is left alone so this read can never overwrite a newer save.
     * @return array<string, mixed> Map of key => value for found settings.
     */
    public function getSettingsForKeys(array $keys, bool $useCache = true): array
    {
        if ($keys === [] || $this->checkIfInstalled() === false) {
            return [];
        }

        if (! $useCache) {
            try {
                return $this->db->table('zp_settings')
                    ->whereIn('key', $keys)
                    ->pluck('value', 'key')
                    ->all();
            } catch (Exception $e) {
                report($e);

                return [];
            }
        }

        $results = [];

        // Check cache first for all keys
        $uncachedKeys = [];
        foreach ($keys as $key) {
            $cachedValue = $this->cache->get($key);
            if ($cachedValue !== null) {
                $results[$key] = $cachedValue;
            } else {
                $uncachedKeys[] = $key;
            }
        }

        if ($uncachedKeys === []) {
            return $results;
        }

        try {
            $rows = $this->db->table('zp_settings')
                ->whereIn('key', $uncachedKeys)
                ->get(['key', 'value']);

            $foundKeys = [];
            foreach ($rows as $row) {
                $results[$row->key] = $row->value;
                $this->cache->set($row->key, $row->value);
                $foundKeys[] = $row->key;
            }

            // Cache misses as false
            foreach (array_diff($uncachedKeys, $foundKeys) as $missingKey) {
                $this->cacheMissing($missingKey);
            }
        } catch (Exception $e) {
            report($e);
        }

        return $results;
    }

    public function deleteSetting(string $type): void
    {
        $this->db->table('zp_settings')
            ->where('key', $type)
            ->delete();

        // Remove from cache
        $this->cache->forget($type);
    }

    /**
     * checkIfInstalled checks if zp user table exists (and assumes that leantime is installed)
     */
    public function checkIfInstalled(): bool
    {
        $cachedValue = $this->cache->get('isInstalled');
        if ($cachedValue !== null) {
            return true;
        }

        try {
            $this->db->table('zp_user')->count();

            $this->cache->set('isInstalled', true);

            return true;
        } catch (Exception $e) {
            // No users table is what a new install looks like, not an error.
            if (! Installation::isMissingTable($e)) {
                report($e);
            }

            return false;
        }
    }
}
