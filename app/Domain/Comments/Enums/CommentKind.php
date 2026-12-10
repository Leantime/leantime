<?php

namespace Leantime\Domain\Comments\Enums;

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
     * Every stored value.
     *
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $kind): string => $kind->value, self::cases());
    }
}
