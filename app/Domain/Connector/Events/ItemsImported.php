<?php

namespace Leantime\Domain\Connector\Events;

use Leantime\Core\Events\Concerns\InteractsWithEvents;
use Leantime\Core\Events\Contracts\LeantimeEvent;

/**
 * Fired once after an import of to-dos or milestones saved rows, with every saved item, so
 * plugins can finish what is theirs: fill the fields they added through ImportFieldsFilter, or
 * use columns nobody matched (a Jira "Team" for resources).
 *
 * Each item is one saved row:
 * - id, isNew: the to-do or milestone, and whether the row added it;
 * - source, key: where it came from, e.g. "jira" and "WEB-1" (null for files Leantime doesn't recognise);
 * - pluginValues: the values of plugin fields, as field key => column heading => value;
 * - unmatched: the columns matched to nothing, as heading => value.
 *
 * Fired after the rows are saved, before the import's summary notification is sent.
 */
final class ItemsImported implements LeantimeEvent
{
    use InteractsWithEvents;

    /** The imports that fire this event, so the only ones that offer plugin fields (see ImportFieldsFilter). */
    public const ENTITIES = ['tickets', 'milestones'];

    /**
     * @param  string  $entity  tickets or milestones.
     * @param  array<int, array{id: int, isNew: bool, source: ?string, key: ?string, pluginValues: array<string, array<string, string>>, unmatched: array<string, string>}>  $items  One per saved row.
     */
    public function __construct(
        public readonly string $entity,
        public readonly array $items,
    ) {}
}
