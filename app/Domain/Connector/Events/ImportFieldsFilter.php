<?php

namespace Leantime\Domain\Connector\Events;

use Leantime\Core\Events\Concerns\InteractsWithFilters;
use Leantime\Core\Events\Contracts\LeantimeFilter;

/**
 * The fields an import offers for each column of a file, so plugins can add their own: the
 * CustomFields plugin its custom fields, or "New custom field from this column".
 *
 * A plugin's field key is "plugin:{Plugin}:{key}" (e.g. "plugin:CustomFields:12") with a name
 * the matching step shows. Its values never reach the to-do service: after the import the
 * plugin gets them through ItemsImported. Several columns may be matched to one plugin field.
 *
 *     EventDispatcher::add_filter_listener(ImportFieldsFilter::class,
 *         fn (array $fields, ImportFieldsFilter $filter) => $filter->entity === 'tickets'
 *             ? $fields + ['plugin:CustomFields:12' => ['name' => 'Budget code (custom field)']]
 *             : $fields);
 */
final class ImportFieldsFilter implements LeantimeFilter
{
    use InteractsWithFilters;

    /** Prefix of a field a plugin adds. */
    public const PLUGIN_PREFIX = 'plugin:';

    /**
     * @param  array<string, array<string, mixed>>  $fields  Field key => definition (at least "name").
     * @param  string  $entity  What the rows become: tickets, milestones, projects, users, ideas, goals.
     */
    public function __construct(
        public array $fields,
        public readonly string $entity,
    ) {}

    /**
     * The fields threaded through the pipeline.
     */
    public function payload(): mixed
    {
        return $this->fields;
    }
}
