<?php

namespace Leantime\Domain\Comments\Enums;

use Illuminate\Database\Query\Builder;

/**
 * Comments that record something: a decision made in a chat, or a summary of finished work.
 * Stored in the comment's status column (project status updates use the same column for their
 * colour), so these kinds need no schema change.
 */
enum CommentKind: string
{
    case Decision = 'decision';
    case Summary = 'summary';

    /**
     * The language key of the pill shown on the comment.
     */
    public function labelKey(): string
    {
        return match ($this) {
            self::Decision => 'label.comment_kind_decision',
            self::Summary => 'label.comment_kind_summary',
        };
    }

    /**
     * The badge tone: decisions stand out, summaries stay quiet.
     */
    public function tone(): string
    {
        return match ($this) {
            self::Decision => 'accent',
            self::Summary => 'muted',
        };
    }

    /**
     * The badge icon.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Decision => 'fa fa-scale-balanced',
            self::Summary => 'fa fa-check',
        };
    }

    /**
     * Leave decision and summary comments out of a query on project status updates. A project's
     * comments are its status updates (the latest one's colour is the project's status), and
     * these kinds share the status column. Comments without a status (NULL) stay in.
     *
     * @param  Builder  $query  The query (or a nested where) to narrow.
     * @param  string  $column  The comment status column as the query names it, e.g. "zp_comment.status".
     */
    public static function excludeFrom(Builder $query, string $column): void
    {
        // A plain NOT IN would also drop updates without a status (NULL).
        $query->where(fn (Builder $q) => $q->whereNull($column)->orWhereNotIn($column, self::values()));
    }

    /**
     * The latest status update in a project's comments, newest first: the first one that isn't a
     * decision or summary. The project feed shows those too, but they carry no status colour.
     *
     * @param  array<int, array<string, mixed>>  $comments  Project comments, newest first.
     * @return array<string, mixed>|null The latest status update, or null when there is none.
     */
    public static function latestStatusUpdate(array $comments): ?array
    {
        foreach ($comments as $comment) {
            if (self::tryFrom((string) ($comment['status'] ?? '')) === null) {
                return $comment;
            }
        }

        return null;
    }

    /**
     * Every stored value.
     *
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $kind): string => $kind->value, self::cases());
    }
}
