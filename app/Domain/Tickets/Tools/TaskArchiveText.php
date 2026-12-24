<?php

namespace Leantime\Domain\Tickets\Tools;

use Illuminate\Support\Str;

/**
 * What archiving or restoring a to-do tells the assistant, so it can pass it on: archived (not
 * deleted), how to get it back, and that deleting for good is done in Leantime itself.
 */
final class TaskArchiveText
{
    /**
     * The reply after a to-do was archived.
     */
    public static function archived(int $id, string $headline): string
    {
        return 'Archived to-do #'.$id.self::name($headline).'. It is not deleted: it now has the Archived status, '
            .'which takes it off boards and to-do lists, and it keeps its time entries and comments. '
            .'restoreTask brings it back. Deleting a to-do for good is done by a person in Leantime itself.';
    }

    /**
     * The reply after archiving several to-dos in one call: what was archived, what wasn't and why,
     * then the same note as for one to-do.
     *
     * @param  array<int, string>  $archived  Headline by to-do ID.
     * @param  array<int, string>  $failed  Reason by to-do ID.
     */
    public static function archivedMany(array $archived, array $failed): string
    {
        $parts = [];
        if ($archived !== []) {
            $names = [];
            foreach ($archived as $id => $headline) {
                $names[] = '#'.$id.self::name($headline);
            }
            $parts[] = 'Archived '.count($archived).' to-do'.(count($archived) === 1 ? '' : 's').': '.implode(', ', $names).'.';
        }

        if ($failed !== []) {
            $reasons = [];
            foreach ($failed as $id => $reason) {
                $reasons[] = '#'.$id.': '.trim(Str::sanitizeForLLM($reason, true));
            }
            $parts[] = 'Not archived: '.implode(' ', $reasons);
        }

        if ($archived !== []) {
            $parts[] = 'They are not deleted: they now have the Archived status, which takes them off boards and to-do lists, '
                .'and they keep their time entries and comments. restoreTask brings each one back. '
                .'Deleting a to-do for good is done by a person in Leantime itself.';
        }

        return implode("\n", $parts);
    }

    /**
     * The reply after an archived to-do was brought back. Status names are written by people, so
     * they are cleaned like the headline.
     */
    public static function restored(int $id, string $headline, string $status): string
    {
        return 'Restored to-do #'.$id.self::name($headline).' with the status '.trim(Str::sanitizeForLLM($status, true)).'.';
    }

    /**
     * " (headline)", cleaned, or nothing when there's no headline.
     */
    private static function name(string $headline): string
    {
        $headline = trim(Str::sanitizeForLLM($headline, true));

        return $headline === '' ? '' : ' ('.$headline.')';
    }
}
