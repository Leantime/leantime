<?php

namespace Leantime\Domain\Comments\Enums;

use Illuminate\Database\Query\Builder;

/**
 * Comments that record something: a decision made in a chat, a summary of finished work, or a
 * question for one person (answered once that person replies).
 * Stored in the comment's status column (project status updates use the same column for their
 * colour), so these kinds need no schema change.
 */
enum CommentKind: string
{
    case Decision = 'decision';
    case Summary = 'summary';
    case Question = 'question';
    case Answered = 'answered';

    /**
     * The language key of the pill shown on the comment.
     */
    public function labelKey(): string
    {
        return match ($this) {
            self::Decision => 'label.comment_kind_decision',
            self::Summary => 'label.comment_kind_summary',
            self::Question => 'label.comment_kind_question',
            self::Answered => 'label.comment_kind_answered',
        };
    }

    /**
     * The badge tone: decisions and open questions stand out, summaries and answered questions stay quiet.
     */
    public function tone(): string
    {
        return match ($this) {
            self::Decision, self::Question => 'accent',
            self::Summary, self::Answered => 'muted',
        };
    }

    /**
     * The badge icon.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Decision => 'fa fa-scale-balanced',
            self::Question => 'fa fa-circle-question',
            self::Summary, self::Answered => 'fa fa-check',
        };
    }

    /**
     * Leave these comments out of a query on project status updates. A project's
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
     * The latest status update in a project's comments, newest first: the first one that isn't
     * one of these kinds. The project feed shows those too, but they carry no status colour.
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
