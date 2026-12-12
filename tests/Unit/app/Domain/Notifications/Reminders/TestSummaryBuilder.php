<?php

namespace Unit\app\Domain\Notifications\Reminders;

use Leantime\Domain\Notifications\Services\SummaryBuilder;

/**
 * The morning builder with its lookups replaced ({@see FakeSummaryAccess}).
 */
class TestSummaryBuilder extends SummaryBuilder
{
    use FakeSummaryAccess;
}
