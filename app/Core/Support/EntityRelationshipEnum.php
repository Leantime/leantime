<?php

namespace Leantime\Core\Support;

/**
 * Enum class EntityRelationshipEnum
 *
 * Represents various types of entity relationships.
 */
enum EntityRelationshipEnum: string
{
    /**
     * Represents a collaborator relationship between ticket and user.
     */
    case Collaborator = 'collaborator';

    /**
     * Represents a "generated from" relationship (entity created from a canvas item).
     */
    case GeneratedFrom = 'generated_from';

    /**
     * Represents a "maps to" relationship (cross-structure element mapping).
     */
    case MapsTo = 'maps_to';

    /**
     * Associates a goal with its execution milestones. The milestone(s) are rendered
     * as a list on the goal; for percent-measured goals their completion also supplies
     * the goal's current value. Other metric types remain manually measured.
     * Direction convention: entityA = goal (GoalItem), entityB = milestone
     * (Ticket). The edge-based successor to the legacy single
     * zp_canvas_items.milestoneId column (retained during the transition) so a
     * goal can hold many milestones.
     */
    case TrackedBy = 'tracked_by';

    /**
     * An item made by an import, and where it came from. Direction convention: entityA = the
     * item (e.g. Ticket), entityB = 0, entityBType = "{source}:{key}" (e.g. "jira:WEB-1", indexed
     * for lookups); meta holds the key, the item's id there (Jira's Issue id) and the values of
     * the file's columns that weren't imported. A later import of the same file updates the item
     * instead of adding it again. See Connector\Repositories\ImportedItems.
     */
    case ImportedFrom = 'imported_from';
}
