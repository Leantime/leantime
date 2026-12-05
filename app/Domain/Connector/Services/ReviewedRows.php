<?php

namespace Leantime\Domain\Connector\Services;

use Illuminate\Support\Facades\Log;
use Ramsey\Uuid\Uuid;

/**
 * The rows a review passed, kept for the import step.
 *
 * They are stored in a file on the server's own disk (storage/app/imports, next to the
 * uploaded files, and removed by the same daily cleanup), not in the session: a large file's
 * rows would otherwise travel with every request. The session keeps only the token that
 * names the file. The entity that was reviewed is in the file with the rows: the session is
 * saved by merging the keys a request changed, so a token and an entity kept as two session
 * keys could pair one review's rows with another tab's entity (to-dos imported as milestones).
 */
class ReviewedRows
{
    private const SESSION_TOKEN = 'serImportToken';

    /**
     * Stores reviewed rows, replacing earlier ones, and returns their token.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @param  array<int|string, array<string, mixed>>  $values  Rows after the review.
     * @param  string  $entity  The entity that was reviewed.
     */
    public function store(array $fields, array $values, string $entity): string
    {
        $this->forget();

        $token = Uuid::uuid4()->toString();
        if (! is_dir($this->directory())) {
            mkdir($this->directory(), 0775, true);
        }
        file_put_contents(
            $this->path($token),
            json_encode(['entity' => $entity, 'fields' => $fields, 'values' => $values], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            LOCK_EX
        );

        session([self::SESSION_TOKEN => $token]);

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
        $nothing = ['values' => [], 'fields' => [], 'entity' => ''];
        $token = $this->token();
        if ($token === '' || ! is_file($this->path($token))) {
            return $nothing;
        }

        try {
            $data = json_decode((string) file_get_contents($this->path($token)), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            Log::warning('Unreadable reviewed import rows '.$token);

            return $nothing;
        }

        return [
            'values' => (array) ($data['values'] ?? []),
            'fields' => (array) ($data['fields'] ?? []),
            'entity' => (string) ($data['entity'] ?? ''),
        ];
    }

    /**
     * Removes the stored rows and their token.
     */
    public function forget(): void
    {
        $token = $this->token();
        if ($token !== '' && is_file($this->path($token))) {
            @unlink($this->path($token));
        }

        session()->forget([self::SESSION_TOKEN, 'serValues', 'serFields']);
    }

    /**
     * Removes the rows stored under a token, and leaves the session as it is.
     *
     * For the import step, which claims the rows: the session is saved by merging the keys a
     * request changed, so clearing the token here would also clear a newer token that another
     * tab's review stored meanwhile, and that tab's Confirm would then import nothing. The token
     * left in the session names a file that is gone, so it loads nothing, and a claimed token
     * can't be claimed again (see Integrations::claimCachedImportPayload()).
     *
     * @param  string  $token  The token of the rows to remove.
     */
    public function discard(string $token): void
    {
        if (Uuid::isValid($token) && is_file($this->path($token))) {
            @unlink($this->path($token));
        }
    }

    private function path(string $token): string
    {
        return $this->directory().'/reviewed-'.$token.'.json';
    }

    private function directory(): string
    {
        return storage_path('app/imports');
    }
}
