<?php

namespace Unit\app\Core\Support;

use Carbon\CarbonImmutable;
use Leantime\Core\Support\AbstractEntityFormatter;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Core\Support\DateTimeHelper;
use Unit\TestCase;

/**
 * Formatters (getTask, findTasks, getCalendar) return stored UTC dates in the signed-in person's
 * timezone, so a to-do due Friday 17:00 local doesn't read back as Saturday.
 */
final class EntityFormatterDatesTest extends TestCase
{
    protected function tearDown(): void
    {
        app()->forgetInstance(DateTimeHelper::class);

        parent::tearDown();
    }

    public function test_dates_are_returned_in_the_persons_timezone(): void
    {
        session(['usersettings.timezone' => 'America/New_York']);
        app()->forgetInstance(DateTimeHelper::class);
        // The Localization middleware registers the macros with the person's settings on each request.
        CarbonImmutable::mixin(new CarbonMacros('America/New_York', 'en-US', 'Y-m-d', 'H:i'));

        $this->assertSame('2026-12-05T17:00:00-05:00', $this->formatter()->date('2026-12-05 22:00:00'));
    }

    public function test_empty_dates_are_not_set(): void
    {
        $this->assertSame('Not set', $this->formatter()->date('0000-00-00 00:00:00'));
        $this->assertSame('Not set', $this->formatter()->date(null));
    }

    private function formatter(): object
    {
        $formatter = $this->getMockForAbstractClass(AbstractEntityFormatter::class, [], '', false);

        return new class($formatter)
        {
            public function __construct(private readonly AbstractEntityFormatter $formatter) {}

            public function date(mixed $value): string
            {
                return (new \ReflectionMethod($this->formatter, 'formatDate'))->invoke($this->formatter, $value);
            }
        };
    }
}
