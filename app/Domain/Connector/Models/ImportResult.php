<?php

namespace Leantime\Domain\Connector\Models;

/**
 * Outcome of one import run: how many rows were saved and which rows failed, and why.
 *
 * Row numbers are spreadsheet row numbers (the header is row 1, the first record row 2), so
 * the person importing can find the row in their file.
 */
class ImportResult
{
    /** Rows that were saved. */
    public int $imported = 0;

    /** Of the saved rows, those that updated an existing item. */
    public int $updated = 0;

    /** Rows saved as milestones (a Jira epic imported as a milestone), not counted in $imported. */
    public int $milestones = 0;

    /** Of the milestones, those that updated an existing milestone (an epic imported again). */
    public int $milestonesUpdated = 0;

    /** Sprints the import created for sprint names the projects didn't have yet. */
    public int $sprints = 0;

    /** Statuses the import added to projects (the person chose "New status" on the check step). */
    public int $statuses = 0;

    /** @var array<int, string> Projects the import created (the person chose "Create" on the check step): id => name. */
    public array $projects = [];

    /** @var array<int, array{row: int, message: string}> Rows that were not saved. */
    public array $failures = [];

    /** @var array<int, string> What plugins did with the import, for the Done page (see ItemsImported::addNote()). */
    public array $notes = [];

    /**
     * To-dos imported without values the person skipped on the check step ("Skip for now"), for
     * the Done page and the summary notification, keyed by id in the order they were last saved.
     * fields: the Leantime fields that were skipped.
     *
     * @var array<int, array{id: int, headline: string, projectId: int, fields: array<int, string>}>
     */
    public array $skipped = [];

    /**
     * Records a row that was saved.
     *
     * @param  bool  $update  Whether the row updated an existing item rather than adding one.
     */
    public function addImported(bool $update = false): void
    {
        $this->imported++;
        if ($update) {
            $this->updated++;
        }
    }

    /**
     * Records a row that was saved as a milestone.
     *
     * @param  bool  $update  Whether the row updated an existing milestone rather than adding one.
     */
    public function addMilestone(bool $update = false): void
    {
        $this->milestones++;
        if ($update) {
            $this->milestonesUpdated++;
        }
    }

    /**
     * What a saved to-do or milestone still lacks because the person skipped it ("Skip for
     * now"). One entry per item, from its last saved row: no fields clears it (a later row of
     * the same file gave the value).
     *
     * @param  int  $id  The to-do's or milestone's id.
     * @param  string  $headline  Its title.
     * @param  int  $projectId  Its project.
     * @param  array<int, string>  $fields  The Leantime fields skipped (editorId, status, storypoints, priority, type).
     */
    public function setSkipped(int $id, string $headline, int $projectId, array $fields): void
    {
        // Removed first, so a later row moves the item to the end (last saved, last listed).
        unset($this->skipped[$id]);
        if ($fields !== []) {
            $this->skipped[$id] = ['id' => $id, 'headline' => $headline, 'projectId' => $projectId, 'fields' => array_values($fields)];
        }
    }

    /**
     * Records a sprint the import created.
     */
    public function addSprint(): void
    {
        $this->sprints++;
    }

    /**
     * Records a row that was not saved.
     *
     * @param  int  $row  Spreadsheet row number (header = 1).
     * @param  string  $message  Why the row was not saved, ready to show to the user.
     */
    public function addFailure(int $row, string $message): void
    {
        $this->failures[] = ['row' => $row, 'message' => $message];
    }

    /**
     * Whether every row was saved.
     */
    public function isSuccessful(): bool
    {
        return $this->failures === [];
    }

    /**
     * Number of rows that were saved: to-dos (or other items) and milestones.
     */
    public function savedCount(): int
    {
        return $this->imported + $this->milestones;
    }

    /**
     * Number of rows that were not saved.
     */
    public function failedCount(): int
    {
        return count($this->failures);
    }
}
