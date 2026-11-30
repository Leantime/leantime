<?php

namespace Leantime\Domain\Connector\Repositories;

use Illuminate\Database\ConnectionInterface;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Core\Support\EntityRelationshipEnum;

/**
 * Where imported items came from: "to-do #2140 is Jira's WEB-1", with the values of the file's
 * columns that weren't imported. Stored as an imported_from relationship (see
 * EntityRelationshipEnum::ImportedFrom), so no table of its own is needed.
 */
class ImportedItems
{
    /** Longest value kept per column; a whole description column isn't kept twice. */
    private const MAX_VALUE_LENGTH = 1000;

    private ConnectionInterface $db;

    public function __construct(DbCore $db)
    {
        $this->db = $db->getConnection();
    }

    /**
     * The items imported from a source before, by their key there.
     *
     * @param  string  $source  The source, e.g. "jira".
     * @param  string  $entityType  The item type, e.g. "Ticket".
     * @return array<string, int> Key => item id.
     */
    public function idsByKey(string $source, string $entityType): array
    {
        $rows = $this->db->table('zp_entity_relationship')
            ->where('entityB', 0)
            ->where('entityBType', $source)
            ->where('relationship', EntityRelationshipEnum::ImportedFrom->value)
            ->where('entityAType', $entityType)
            ->orderBy('id')
            ->get(['entityA', 'meta']);

        $ids = [];
        foreach ($rows as $row) {
            $meta = json_decode((string) $row->meta, true);
            $key = is_array($meta) ? trim((string) ($meta['key'] ?? '')) : '';
            if ($key !== '') {
                $ids[$key] = (int) $row->entityA;
            }
        }

        return $ids;
    }

    /**
     * Every item imported, with where it came from and the values kept with it.
     *
     * @param  string  $entityType  The item type, e.g. "Ticket".
     * @param  string|null  $source  Only this source (e.g. "jira"), or all.
     * @return array<int, array{id: int, source: string, key: string, values: array<string, string>}>
     */
    public function all(string $entityType, ?string $source = null): array
    {
        $query = $this->db->table('zp_entity_relationship')
            ->where('relationship', EntityRelationshipEnum::ImportedFrom->value)
            ->where('entityAType', $entityType);
        if ($source !== null) {
            $query->where('entityB', 0)->where('entityBType', $source);
        }

        $items = [];
        foreach ($query->orderBy('id')->get(['entityA', 'entityBType', 'meta']) as $row) {
            $meta = json_decode((string) $row->meta, true);
            $items[] = [
                'id' => (int) $row->entityA,
                'source' => (string) $row->entityBType,
                'key' => is_array($meta) ? (string) ($meta['key'] ?? '') : '',
                'values' => is_array($meta) ? array_map('strval', (array) ($meta['values'] ?? [])) : [],
            ];
        }

        return $items;
    }

    /**
     * Remembers where an item came from, replacing what an earlier import remembered for it.
     *
     * @param  int  $itemId  The item.
     * @param  string  $entityType  The item type, e.g. "Ticket".
     * @param  string  $source  The source, e.g. "jira".
     * @param  string  $key  The item's key there, e.g. "WEB-1".
     * @param  array<string, string>  $values  The file's columns that weren't imported, by heading.
     * @param  int  $userId  Who imported it.
     */
    public function remember(int $itemId, string $entityType, string $source, string $key, array $values, int $userId): void
    {
        $kept = [];
        foreach ($values as $heading => $value) {
            $kept[(string) $heading] = mb_substr((string) $value, 0, self::MAX_VALUE_LENGTH);
        }

        $this->db->transaction(function () use ($itemId, $entityType, $source, $key, $kept, $userId): void {
            $this->db->table('zp_entity_relationship')
                ->where('entityA', $itemId)
                ->where('entityAType', $entityType)
                ->where('entityBType', $source)
                ->where('relationship', EntityRelationshipEnum::ImportedFrom->value)
                ->delete();

            $this->db->table('zp_entity_relationship')->insert([
                'entityA' => $itemId,
                'entityAType' => $entityType,
                'entityB' => 0,
                'entityBType' => $source,
                'relationship' => EntityRelationshipEnum::ImportedFrom->value,
                'createdOn' => dtHelper()->dbNow()->formatDateTimeForDb(),
                'createdBy' => $userId > 0 ? $userId : null,
                'meta' => json_encode(['key' => $key, 'values' => $kept], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            ]);
        });
    }
}
