<?php

namespace Unit\app\Core\Support;

use Carbon\CarbonImmutable;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Language;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Core\Support\DateTimeHelper;
use Unit\TestCase;

/**
 * Whatever date and time format a person chose, a date must read back as the day it shows: the one
 * the page prints (Carbon's names) and the one the date picker writes (the language file's names).
 * Where the two differ the date used to be erased on save.
 */
final class DateFormatsReadBackTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private function helper(string $language, string $dateFormat, string $timeFormat = 'H:i'): DateTimeHelper
    {
        $texts = parse_ini_file(APP_ROOT.'/app/Language/'.$language.'.ini', false, INI_SCANNER_RAW);
        app()->instance(Language::class, $this->make(Language::class, ['__' => fn (string $key): string => trim($texts[$key] ?? '', '"')]));
        app()->instance(Environment::class, $this->make(Environment::class, ['defaultTimezone' => 'UTC', 'language' => 'en-US']));
        session([
            'usersettings.timezone' => 'Europe/Berlin',
            'usersettings.language' => $language,
            'usersettings.date_format' => $dateFormat,
            'usersettings.time_format' => $timeFormat,
        ]);
        CarbonImmutable::mixin(new CarbonMacros('Europe/Berlin', str_replace('-', '_', $language), $dateFormat, $timeFormat));

        return new DateTimeHelper;
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function writtenDates(): array
    {
        return [
            'German picker' => ['de-DE', 'D, d M y', 'Di., 29 Dez 26', '2026-12-29'],
            'German picker, day name misspelled in the language file' => ['de-DE', 'l, d-M-y', 'Mitwoch, 13-Jan-27', '2027-01-13'],
            'French picker' => ['fr-FR', 'D, d M y', 'Mer, 03 Fév 27', '2027-02-03'],
            'French page' => ['fr-FR', 'D, d M y', 'mer., 03 févr. 27', '2027-02-03'],
            'Dutch picker' => ['nl-NL', 'l, d-M-y', 'dinsdag, 02-mrt-27', '2027-03-02'],
            'Portuguese page' => ['pt-BR', 'l, d-M-y', 'quarta-feira, 20-jan-27', '2027-01-20'],
            'Russian picker' => ['ru-RU', 'd F Y', '29 Декабрь 2026', '2026-12-29'],
            'Russian page' => ['ru-RU', 'd F Y', '29 декабря 2026', '2026-12-29'],
            'Vietnamese page, month name with a number' => ['vi-VN', 'F d, Y', 'tháng 12 05, 2026', '2026-12-05'],
            'English' => ['en-US', 'F d, Y', 'December 29, 2026', '2026-12-29'],
            'Two-digit year, last century' => ['en-US', 'D, d M y', 'Wed, 29 Dec 99', '1999-12-29'],
            'Two-digit year, first of last century' => ['en-US', 'D, d M y', 'Thu, 01 Jan 70', '1970-01-01'],
            'Two-digit year, last of this century' => ['en-US', 'D, d M y', 'Tue, 31 Dec 69', '2069-12-31'],
            'Numbers only' => ['de-DE', 'd.m.Y', '29.12.2026', '2026-12-29'],
            'A plain day, as the app sends it' => ['de-DE', 'D, d M y', '2026-12-29', '2026-12-29'],
        ];
    }

    /**
     * @dataProvider writtenDates
     */
    public function test_a_written_date_is_read_as_that_day(string $language, string $format, string $written, string $day): void
    {
        $this->assertSame($day.' 00:00:00', $this->helper($language, $format)->parseUserDateTime($written, 'start')->format('Y-m-d H:i:s'));
        $this->assertSame($day.' 23:59:59', $this->helper($language, $format)->parseUserDateTime($written, 'end')->format('Y-m-d H:i:s'));
    }

    /**
     * @dataProvider timeFormats
     */
    public function test_the_time_of_a_time_field_is_kept(string $timeFormat): void
    {
        // 23:59 on the other side of a clock change: with "H:i P" it was saved an hour later, on April 1.
        $read = $this->helper('en-US', 'Y-m-d', $timeFormat)->parseUserDateTime('2027-03-31', '23:59');

        $this->assertSame('2027-03-31 23:59 +02:00', $read->format('Y-m-d H:i P'));
    }

    /**
     * @return array<int, array<int, string>>
     */
    public static function timeFormats(): array
    {
        return [['H:i P'], ['H:i O'], ['H:i T'], ['H:i:s'], ['H:i'], ['h:i A'], ['h:i:s']];
    }

    public function test_a_time_in_the_persons_own_format_still_works(): void
    {
        $this->assertSame('2027-03-31 15:30', $this->helper('en-US', 'Y-m-d', 'h:i A')->parseUserDateTime('2027-03-31', '03:30 PM')->format('Y-m-d H:i'));
    }

    public function test_a_month_nobody_knows_is_refused(): void
    {
        $this->expectException(\Carbon\Exceptions\InvalidFormatException::class);

        $this->helper('en-US', 'd F Y')->parseUserDateTime('29 Smarch 2026', 'start');
    }
}
