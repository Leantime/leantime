<?php

namespace Leantime\Domain\Connector\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Ramsey\Uuid\Uuid;

/**
 * The rows a review passed, kept for the import step.
 *
 * They are stored in a file on the installation's file storage (imports/, next to the uploaded
 * files, see ImportStorage, and removed by the same daily cleanup), not in the session: a large
 * file's rows would otherwise travel with every request. Behind a load balancer the review and
 * the import can run on different servers, so one server's own disk won't do. The session keeps only the token that
 * names the file. The entity that was reviewed is in the file with the rows: the session is
 * saved by merging the keys a request changed, so a token and an entity kept as two session
 * keys could pair one review's rows with another tab's entity (to-dos imported as milestones).
 */
class ReviewedRows
{
    private const SESSION_TOKEN = 'serImportToken';

    /** What is handed out when there are no rows. */
    public const NOTHING = ['values' => [], 'fields' => [], 'entity' => ''];

    /**
     * Seconds a claim holds its lock at most. A claim reads, decodes and deletes one JSON file,
     * well under a second even from S3; the lock is released as soon as it is done. The limit
     * only frees the rows when a process dies mid-claim, so a retry isn't locked out for long.
     */
    private const CLAIM_LOCK_SECONDS = 30;

    private readonly ImportStorage $storage;

    public function __construct(?ImportStorage $storage = null)
    {
        $this->storage = $storage ?? new ImportStorage;
    }

    /**
     * Stores reviewed rows, replacing earlier ones, and returns their token.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @param  array<int|string, array<string, mixed>>  $values  Rows after the review.
     * @param  string  $entity  The entity that was reviewed.
     *
     * @throws \RuntimeException When the rows can't be written. The earlier rows are removed too, so
     *                           Confirm can't import a review that isn't the one on the page.
     */
    public function store(array $fields, array $values, string $entity): string
    {
        $previous = $this->token();

        $token = Uuid::uuid4()->toString();
        $json = json_encode(['entity' => $entity, 'fields' => $fields, 'values' => $values], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        // Written before the session names it, and the earlier rows removed only after: a token
        // never names a file that wasn't written (Confirm would then import nothing, silently).
        try {
            $this->storage->write($this->key($token), $json);
        } catch (\RuntimeException $e) {
            $this->storage->disk()->delete($this->key($token));
            $this->forget();

            throw new \RuntimeException('Could not store the reviewed import rows.', previous: $e);
        }

        session()->forget(['serValues', 'serFields']);
        session([self::SESSION_TOKEN => $token]);

        if ($previous !== '') {
            $this->storage->disk()->delete($this->key($previous));
        }

        return $token;
    }

    /**
     * Token of the stored rows, or '' when there are none.
     */
    public function token(): string
    {
        $token = session(self::SESSION_TOKEN, '');

        return is_string($token) && Uuid::isValid($token) ? $token : '';
    }

    /**
     * The stored rows, mappings and entity; empty when there are none.
     *
     * @return array{values: array, fields: array, entity: string}
     */
    public function load(): array
    {
        $token = $this->token();

        return $token === '' ? self::NOTHING : ($this->read($this->key($token)) ?? self::NOTHING);
    }

    /**
     * Removes the stored rows and their token.
     */
    public function forget(): void
    {
        $token = $this->token();
        if ($token !== '') {
            $this->storage->disk()->delete($this->key($token));
        }

        session()->forget([self::SESSION_TOKEN, 'serValues', 'serFields']);
    }

    /**
     * Takes the rows stored under a token, once: the first call gets them, any other gets nothing.
     *
     * Claims run one at a time per token (a cache lock) and remove the file as they take it, so
     * of two Confirms sent at the same time only one gets the rows. Across servers that needs a
     * cache store the servers share; on a local disk the file is also renamed to a name of this
     * call's own before it is read, which is atomic on its own. The session is
     * left as it is: it is saved by merging the keys a request changed, so clearing the token
     * here would also clear a newer token that another tab's review stored meanwhile, and that
     * tab's Confirm would then import nothing. The token left in the session names a file that
     * is gone, so it loads nothing.
     *
     * @param  string  $token  The token of the rows to take.
     * @return array{values: array, fields: array, entity: string}
     */
    public function claim(string $token): array
    {
        if (! Uuid::isValid($token)) {
            return self::NOTHING;
        }

        // Another claim of the same rows is running: it gets them, this one gets nothing.
        $lock = Cache::lock('import-claim:'.$token, self::CLAIM_LOCK_SECONDS);
        if (! $lock->get()) {
            return self::NOTHING;
        }

        try {
            $disk = $this->storage->disk();
            $stored = $this->key($token);
            $key = $stored;
            if ($this->storage->isLocal()) {
                $key = $stored.'.claimed-'.bin2hex(random_bytes(8));
                if (! $disk->exists($stored) || ! $disk->move($stored, $key)) {
                    return self::NOTHING;
                }
            }

            $rows = $this->read($key);
            if ($rows === null) {
                // Couldn't be read: a claimed copy goes back, so the rows aren't lost or orphaned
                // and the next Confirm can try again.
                if ($key !== $stored && ! $disk->move($key, $stored)) {
                    $disk->delete($key);
                }

                return self::NOTHING;
            }

            // Taken only once removed: on S3 the stored key is the rows themselves, and rows still
            // there after this claim could be imported again by the next Confirm. (A local claimed
            // copy has a name of its own, so no other claim can reach it; the cleanup removes it.)
            try {
                $removed = $disk->delete($key);
            } catch (\Throwable $e) {
                Log::error('Reviewed import rows could not be removed', ['exception' => $e]);
                $removed = false;
            }
            if (! $removed && $key === $stored) {
                Log::error('Reviewed import rows '.$token.' not handed out: they could not be removed');

                return self::NOTHING;
            }

            return $rows;
        } finally {
            $lock->release();
        }
    }

    /**
     * The rows, mappings and entity in a stored file; null when it is missing or the storage
     * can't read it (worth another try), empty when it isn't valid JSON (it never will be, so a
     * claim removes it).
     *
     * @return array{values: array, fields: array, entity: string}|null
     */
    private function read(string $key): ?array
    {
        $json = $this->storage->read($key);
        if ($json === null) {
            return null;
        }

        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            Log::warning('Unreadable reviewed import rows '.basename($key));

            return self::NOTHING;
        }

        return [
            'values' => (array) ($data['values'] ?? []),
            'fields' => (array) ($data['fields'] ?? []),
            'entity' => (string) ($data['entity'] ?? ''),
        ];
    }

    private function key(string $token): string
    {
        return $this->storage->key('reviewed-'.$token.'.json');
    }
}
