<?php

namespace Leantime\Domain\Search\Models;

/**
 * One row in the search results. Templates render this and nothing else, so a provider
 * decides here what a hit looks like.
 */
final readonly class SearchResult
{
    /**
     * @param  string  $type  Provider key the result belongs to.
     * @param  int  $id  Entity id within that type.
     * @param  string  $title  Plain text title (escaped and highlighted by the template).
     * @param  string  $snippet  Plain text excerpt around the first match, may be empty.
     * @param  string  $icon  Font Awesome class shown in front of the row.
     * @param  string  $badge  Translated qualifier shown in the meta line (e.g. "Milestone"), may be empty.
     * @param  int|null  $projectId  Owning project, null for entities without one.
     * @param  string  $projectName  Owning project's name, may be empty.
     * @param  string|null  $modified  Last-modified timestamp as stored (UTC database format).
     * @param  string|null  $modalPath  Hash route that opens the entity in a modal when the user is already
     *                                  in its project (e.g. "/tickets/showTicket/12"); null to always redirect.
     * @param  bool  $done  Finished work, shown with the word "Done".
     */
    public function __construct(
        public string $type,
        public int $id,
        public string $title,
        public string $snippet = '',
        public string $icon = '',
        public string $badge = '',
        public ?int $projectId = null,
        public string $projectName = '',
        public ?string $modified = null,
        public ?string $modalPath = null,
        public bool $done = false,
    ) {}
}
