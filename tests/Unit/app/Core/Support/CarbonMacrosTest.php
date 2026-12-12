<?php

namespace Tests\Unit\App\Core\Support;

use Carbon\CarbonImmutable;
use Leantime\Core\Language;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Core\Support\UserLocale;
use Unit\TestCase;

class CarbonMacrosTest extends TestCase
{
    private CarbonMacros $carbonMacros;

    private Language $languageMock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->languageMock = $this->createMock(Language::class);
        $this->languageMock->method('__')
            ->willReturnCallback(function ($key) {
                return match ($key) {
                    'language.dateformat' => 'm/d/Y',
                    'language.timeformat' => 'h:i A',
                    'language.dayNamesShort' => 'zo,ma,di,wo,do,vr,za',
                    'language.dayNamesMin' => 'zo,ma,di,wo,do,vr,za',
                    'language.monthNamesShort' => 'jan,feb,mrt,apr,mei,jun,jul,aug,sep,okt,nov,dec',
                    default => $key
                };
            });

        app()->instance(Language::class, $this->languageMock);

        // Initialize with test values
        $this->carbonMacros = new CarbonMacros(
            userTimezone: 'America/Los_Angeles',
            userLanguage: 'en_US',
            userDateFormat: 'm/d/Y',
            userTimeFormat: 'h:i A',
            dbFormat: 'Y-m-d H:i:s',
            dbTimezone: 'UTC'
        );

        // Mix in the macros to CarbonImmutable
        CarbonImmutable::mixin($this->carbonMacros);
    }

    public function test_format_date_for_user(): void
    {
        $date = CarbonImmutable::create(2023, 12, 25, 14, 30, 0, 'UTC');
        $formatted = $date->formatDateForUser();

        // Should be formatted according to user's timezone (PST) and format (m/d/Y)
        $this->assertEquals('12/25/2023', $formatted);
    }

    public function test_format_time_for_user(): void
    {
        $date = CarbonImmutable::create(2023, 12, 25, 14, 30, 0, 'UTC');
        $formatted = $date->formatTimeForUser();

        // UTC 14:30 is 06:30 AM in PST
        $this->assertEquals('06:30 AM', $formatted);
    }

    public function test_format_24h_time_for_user(): void
    {
        $date = CarbonImmutable::create(2023, 12, 25, 14, 30, 0, 'UTC');
        $formatted = $date->format24HTimeForUser();

        // UTC 14:30 is 06:30 in PST
        $this->assertEquals('06:30', $formatted);
    }

    public function test_format_date_time_for_db(): void
    {
        // Create a date in user's timezone
        $date = CarbonImmutable::create(2023, 12, 25, 6, 30, 0, 'America/Los_Angeles');
        $formatted = $date->formatDateTimeForDb();

        // Should be converted to UTC and formatted as Y-m-d H:i:s
        $this->assertEquals('2023-12-25 14:30:00', $formatted);
    }

    public function test_set_to_user_timezone(): void
    {
        $date = CarbonImmutable::create(2023, 12, 25, 14, 30, 0, 'UTC');
        $converted = $date->setToUserTimezone();

        $this->assertEquals('America/Los_Angeles', $converted->timezone->getName());
        $this->assertEquals('06:30', $converted->format('H:i'));
    }

    public function test_set_to_db_timezone(): void
    {
        $date = CarbonImmutable::create(2023, 12, 25, 6, 30, 0, 'America/Los_Angeles');
        $converted = $date->setToDbTimezone();

        $this->assertEquals('UTC', $converted->timezone->getName());
        $this->assertEquals('14:30', $converted->format('H:i'));
    }

    public function test_dutch_language_support(): void
    {
        $macros = new CarbonMacros(
            userTimezone: 'Europe/Amsterdam',
            userLanguage: 'nl_NL',
            userDateFormat: 'd-m-Y',
            userTimeFormat: 'H:i',
            dbFormat: 'Y-m-d H:i:s',
            dbTimezone: 'UTC'
        );

        CarbonImmutable::mixin($macros);

        $date = CarbonImmutable::create(2023, 12, 25, 14, 30, 0, 'UTC');
        $formatted = $date->formatDateForUser();

        $this->assertEquals('25-12-2023', $formatted);
    }

    // Dates for someone other than the signed-in user (notification and email readers).

    private function now(): CarbonImmutable
    {
        // Thursday, Nov 26 2026, 15:00 UTC.
        return CarbonImmutable::create(2026, 11, 26, 15, 0, 0, 'UTC');
    }

    public function test_date_and_time_macros_use_a_given_readers_settings(): void
    {
        $reader = new UserLocale('Europe/Berlin', 'de-DE', 'd.m.Y', 'H:i');
        $date = CarbonImmutable::create(2023, 12, 25, 23, 30, 0, 'UTC');

        // 23:30 UTC is already the 26th in Berlin.
        $this->assertSame('26.12.2023', $date->formatDateForUser($reader));
        $this->assertSame('00:30', $date->formatTimeForUser($reader));
        // Without one, still the signed-in user's (Los Angeles, m/d/Y, h:i A).
        $this->assertSame('12/25/2023', $date->formatDateForUser());
        $this->assertSame('03:30 PM', $date->formatTimeForUser());
    }

    public function test_friendly_date_names_the_weekday_and_adds_the_year_only_when_it_differs(): void
    {
        $this->assertSame('Sat, Nov 28', CarbonImmutable::create(2026, 11, 28, 12, 0, 0, 'UTC')->formatFriendlyDateForUser(null, $this->now()));
        $this->assertSame('Sat, Jan 9, 2027', CarbonImmutable::create(2027, 1, 9, 12, 0, 0, 'UTC')->formatFriendlyDateForUser(null, $this->now()));
    }

    public function test_friendly_date_is_the_day_in_the_readers_timezone(): void
    {
        // 02:00 UTC on the 28th is still the 27th in Los Angeles.
        $date = CarbonImmutable::create(2026, 11, 28, 2, 0, 0, 'UTC');

        $this->assertSame('Fri, Nov 27', $date->formatFriendlyDateForUser(null, $this->now()));
        $this->assertSame('Sa., Nov 28', $date->formatFriendlyDateForUser(new UserLocale('Europe/Berlin', 'de-DE', 'd.m.Y', 'H:i'), $this->now()));
    }

    public function test_friendly_date_time_today_is_the_time_alone(): void
    {
        // 14:02 UTC is 06:02 AM in Los Angeles, the signed-in user's zone.
        $this->assertSame('06:02 AM', CarbonImmutable::create(2026, 11, 26, 14, 2, 0, 'UTC')->formatFriendlyDateTimeForUser(null, $this->now()));
    }

    public function test_friendly_date_time_yesterday_in_the_readers_language_and_time_format(): void
    {
        $at = CarbonImmutable::create(2026, 11, 25, 15, 2, 0, 'UTC');

        $this->assertSame('Yesterday 07:02 AM', $at->formatFriendlyDateTimeForUser(null, $this->now()));
        $this->assertSame('Yesterday 15:02', $at->formatFriendlyDateTimeForUser(new UserLocale('UTC', 'en-GB', 'd/m/Y', 'H:i'), $this->now()));
        $this->assertSame('Gestern 16:02', $at->formatFriendlyDateTimeForUser(new UserLocale('Europe/Berlin', 'de-DE', 'd.m.Y', 'H:i'), $this->now()));
        $this->assertSame('Hier 16:02', $at->formatFriendlyDateTimeForUser(new UserLocale('Europe/Paris', 'fr-FR', 'd/m/Y', 'H:i'), $this->now()));
    }

    public function test_friendly_date_time_within_the_week_is_the_weekday(): void
    {
        $at = CarbonImmutable::create(2026, 11, 21, 21, 0, 0, 'UTC');
        $reader = new UserLocale('UTC', 'en-US', 'm/d/Y', 'h:i A');

        $this->assertSame('Saturday 09:00 PM', $at->formatFriendlyDateTimeForUser($reader, $this->now()));
        $this->assertSame('samedi 21:00', $at->formatFriendlyDateTimeForUser(new UserLocale('UTC', 'fr-FR', 'd/m/Y', 'H:i'), $this->now()));
    }

    public function test_friendly_date_time_a_week_or_more_ago_is_the_day_and_time(): void
    {
        $reader = new UserLocale('UTC', 'en-US', 'm/d/Y', 'h:i A');

        $this->assertSame('Thu, Nov 19, 09:05 AM', CarbonImmutable::create(2026, 11, 19, 9, 5, 0, 'UTC')->formatFriendlyDateTimeForUser($reader, $this->now()));
        $this->assertSame('Thu, Nov 20, 2025, 09:05 AM', CarbonImmutable::create(2025, 11, 20, 9, 5, 0, 'UTC')->formatFriendlyDateTimeForUser($reader, $this->now()));
    }

    public function test_friendly_date_time_counts_calendar_days_across_a_clock_change(): void
    {
        // Berlin leaves summer time on Oct 25 2026: that day has 25 hours. Late on the 24th,
        // seen early on the 26th, is still two days ago, not one.
        $reader = new UserLocale('Europe/Berlin', 'en-GB', 'd/m/Y', 'H:i');
        $now = CarbonImmutable::create(2026, 10, 26, 6, 0, 0, 'Europe/Berlin');

        $this->assertSame('Saturday 23:30', CarbonImmutable::create(2026, 10, 24, 23, 30, 0, 'Europe/Berlin')->formatFriendlyDateTimeForUser($reader, $now));
        $this->assertSame('Yesterday 23:30', CarbonImmutable::create(2026, 10, 25, 23, 30, 0, 'Europe/Berlin')->formatFriendlyDateTimeForUser($reader, $now));
    }

    public function test_friendly_date_time_in_the_future_is_the_day_and_time(): void
    {
        $reader = new UserLocale('UTC', 'en-US', 'm/d/Y', 'h:i A');

        $this->assertSame('Fri, Nov 27, 09:00 AM', CarbonImmutable::create(2026, 11, 27, 9, 0, 0, 'UTC')->formatFriendlyDateTimeForUser($reader, $this->now()));
    }
}
