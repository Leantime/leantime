<?php

namespace Leantime\Domain\Connector\Repositories;

use Illuminate\Database\ConnectionInterface;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Core\Support\EntityRelationshipEnum;

/**
 * Where imported items came from: "to-do #2140 is Jira's WEB-1 (issue 10001)", with the values
 * of the file's columns that weren't imported. Stored as an imported_from relationship (see
 * EntityRelationshipEnum::ImportedFrom), so no table of its own is needed.
 *
 * entityBType holds "{source}:{key}" (e.g. "jira:WEB-1"), so looking up a file's keys uses the
 * relationship table's index on (entityB, entityBType, relationship) and never reads the kept
 * values of other items. meta holds the key, the item's id in the other tool ("ref", e.g. Jira's
 * Issue id, which tells two Jira sites' WEB-1 apart) and the kept values.
 */
class ImportedItems
{
    /** Longest value kept per column; a whole description column isn't kept twice. */
    private const MAX_VALUE_LENGTH = 1000;

    /** Most bytes of meta: zp_entity_relationship.meta is a TEXT column (65,535 bytes). */
    private const MAX_META_BYTES = 60000;

    /** Length of zp_entity_relationship.entityBType. */
    private const TYPE_LENGTH = 45;

    private ConnectionInterface $db;

    public function __construct(DbCore $db)
    {
        $this->db = $db->getConnection();
    }

    /** Longest source name kept as it is in entityBType; longer ones are shortened to a hash. */
    private const SOURCE_LENGTH = 20;

    /**
     * The value stored in entityBType for a key: "jira:WEB-1", or a short hash of the key when
     * it doesn't fit the column. Always starts with sourcePrefix(), so all of a source's keys
     * are found with one prefix, and never longer than the column.
     */
    public static function sourceType(string $source, string $key): string
    {
        $prefix = self::sourcePrefix($source);
        $type = $prefix.$key;

        return strlen($type) <= self::TYPE_LENGTH
            ? $type
            : $prefix.'#'.substr(sha1($key), 0, self::TYPE_LENGTH - strlen($prefix) - 1);
    }

    /**
     * The start of every entityBType of a source: "jira:", or a hash of the source name (of
     * fixed length) when the name is long.
     */
    public static function sourcePrefix(string $source): string
    {
        return (strlen($source) <= self::SOURCE_LENGTH ? $source : '#'.substr(sha1($source), 0, 12)).':';
    }

    /**
     * The items imported from a source before, for the given keys only.
     *
     * @param  string  $source  The source, e.g. "jira".
     * @param  string  $entityType  The item type, e.g. "Ticket".
     * @param  array<int, string>  $keys  The keys to look up.
     * @return array<string, array<int, array{id: int, ref: ?string}>> Key => every item imported with it.
     */
    public function itemsByKeys(string $source, string $entityType, array $keys): array
    {
        $keyOfType = [];
        foreach ($keys as $key) {
            $keyOfType[self::sourceType($source, $key)] = $key;
        }
        if ($keyOfType === []) {
            return [];
        }

        $items = [];
        foreach (array_chunk(array_keys($keyOfType), 500) as $types) {
            $rows = $this->db->table('zp_entity_relationship')
                ->where('entityB', 0)
                ->whereIn('entityBType', $types)
                ->where('relationship', EntityRelationshipEnum::ImportedFrom->value)
                ->where('entityAType', $entityType)
                ->orderBy('id')
                ->get(['entityA', 'entityBType', 'meta']);

            foreach ($rows as $row) {
                $meta = json_decode((string) $row->meta, true);
                $ref = is_array($meta) && isset($meta['ref']) && $meta['ref'] !== '' ? (string) $meta['ref'] : null;
                $items[$keyOfType[(string) $row->entityBType]][] = ['id' => (int) $row->entityA, 'ref' => $ref];
            }
        }

        return $items;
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
            $query->where('entityB', 0)->where('entityBType', 'like', self::likePrefix($source));
        }

        $items = [];
        foreach ($query->orderBy('id')->get(['entityA', 'entityBType', 'meta']) as $row) {
            $meta = json_decode((string) $row->meta, true);
            $items[] = [
                'id' => (int) $row->entityA,
                'source' => strstr((string) $row->entityBType, ':', true) ?: (string) $row->entityBType,
                'key' => is_array($meta) ? (string) ($meta['key'] ?? '') : '',
                'values' => is_array($meta) ? array_map(strval(...), (array) ($meta['values'] ?? [])) : [],
            ];
        }

        return $items;
    }

    /**
     * A LIKE pattern for all of a source's keys, with LIKE's wildcards in the prefix escaped.
     */
    private static function likePrefix(string $source): string
    {
        return addcslashes(self::sourcePrefix($source), '%_\\').'%';
    }

    /**
     * The meta stored for an item, as JSON that fits the meta column: a long value is shortened,
     * and when the values together are too long the last ones are left out ("cut": true). The
     * key and ref are always kept.
     *
     * @param  array<string, string>  $values  The file's columns that weren't imported, by heading.
     */
    public static function meta(string $key, ?string $ref, array $values, int $maxBytes = self::MAX_META_BYTES): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
        $meta = ['key' => $key, 'ref' => $ref, 'values' => []];
        // The empty values object, plus room for the "cut" flag.
        $bytes = strlen((string) json_encode($meta, $flags)) + strlen(',"cut":true');
        foreach ($values as $heading => $value) {
            $value = mb_substr((string) $value, 0, self::MAX_VALUE_LENGTH);
            // Each value adds its heading, its value, the colon and a comma.
            $adds = strlen((string) json_encode((string) $heading, $flags)) + strlen((string) json_encode($value, $flags)) + 2;
            if ($bytes + $adds > $maxBytes) {
                $meta['cut'] = true;
                break;
            }
            $meta['values'][(string) $heading] = $value;
            $bytes += $adds;
        }

        return (string) json_encode($meta, $flags);
    }

    /**
     * Remembers where an item came from, replacing what an earlier import of the same source
     * remembered for it.
     *
     * The kept values are cut to fit the meta column: a long value is shortened, and when the
     * values together are too long the last ones are left out. The key is always kept.
     *
     * @param  int  $itemId  The item.
     * @param  string  $entityType  The item type, e.g. "Ticket".
     * @param  string  $source  The source, e.g. "jira".
     * @param  string  $key  The item's key there, e.g. "WEB-1".
     * @param  string|null  $ref  The item's id there, e.g. Jira's Issue id "10001".
     * @param  array<string, string>  $values  The file's columns that weren't imported, by heading.
     * @param  int  $userId  Who imported it.
     */
    public function remember(int $itemId, string $entityType, string $source, string $key, ?string $ref, array $values, int $userId): void
    {
        $meta = self::meta($key, $ref, $values);

        $this->db->transaction(function () use ($itemId, $entityType, $source, $key, $meta, $userId): void {
            $this->db->table('zp_entity_relationship')
                ->where('entityA', $itemId)
                ->where('entityAType', $entityType)
                ->where('entityB', 0)
                ->where('entityBType', 'like', self::likePrefix($source))
                ->where('relationship', EntityRelationshipEnum::ImportedFrom->value)
                ->delete();

            $this->db->table('zp_entity_relationship')->insert([
                'entityA' => $itemId,
                'entityAType' => $entityType,
                'entityB' => 0,
                'entityBType' => self::sourceType($source, $key),
                'relationship' => EntityRelationshipEnum::ImportedFrom->value,
                'createdOn' => dtHelper()->dbNow()->formatDateTimeForDb(),
                'createdBy' => $userId > 0 ? $userId : null,
                'meta' => $meta,
            ]);
        });
    }
}
