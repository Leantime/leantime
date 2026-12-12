<?php

namespace Unit\app\Domain\Notifications\Reminders;

use Leantime\Domain\Notifications\Services\WeeklySummaryBuilder;

/**
 * The weekly builder with its lookups replaced ({@see FakeSummaryAccess}).
 */
class TestWeeklySummaryBuilder extends WeeklySummaryBuilder
{
    use FakeSummaryAccess;
}
