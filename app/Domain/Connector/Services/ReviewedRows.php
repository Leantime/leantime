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

    /** What is handed out when there are no rows. */
    public const NOTHING = ['values' => [], 'fields' => [], 'entity' => ''];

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
        if (! is_dir($this->directory())) {
            mkdir($this->directory(), 0775, true);
        }
        $json = json_encode(['entity' => $entity, 'fields' => $fields, 'values' => $values], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        // Written before the session names it, and the earlier rows removed only after: a token
        // never names a file that wasn't written (Confirm would then import nothing, silently).
        if (file_put_contents($this->path($token), $json, LOCK_EX) !== strlen($json)) {
            @unlink($this->path($token));
            $this->forget();

            throw new \RuntimeException('Could not store the reviewed import rows.');
        }

        session()->forget(['serValues', 'serFields']);
        session([self::SESSION_TOKEN => $token]);

        if ($previous !== '' && is_file($this->path($previous))) {
            @unlink($this->path($previous));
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

        return $token === '' ? self::NOTHING : $this->read($this->path($token));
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
     * Takes the rows stored under a token, once: the first call gets them, any other gets nothing.
     *
     * The file is renamed to a name of this call's own before it is read, and renaming is
     * atomic, so of two Confirms sent at the same time only one gets the rows. The session is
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

        $claimed = $this->path($token).'.claimed-'.bin2hex(random_bytes(8));
        if (! @rename($this->path($token), $claimed)) {
            return self::NOTHING;
        }

        $rows = $this->read($claimed);
        @unlink($claimed);

        return $rows;
    }

    /**
     * The rows, mappings and entity in a stored file; empty when it is missing or unreadable.
     *
     * @return array{values: array, fields: array, entity: string}
     */
    private function read(string $path): array
    {
        if (! is_file($path)) {
            return self::NOTHING;
        }

        try {
            $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            Log::warning('Unreadable reviewed import rows '.basename($path));

            return self::NOTHING;
        }

        return [
            'values' => (array) ($data['values'] ?? []),
            'fields' => (array) ($data['fields'] ?? []),
            'entity' => (string) ($data['entity'] ?? ''),
        ];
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
