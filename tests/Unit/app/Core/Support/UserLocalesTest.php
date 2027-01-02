<?php

namespace Tests\Unit\App\Core\Support;

use Leantime\Core\Configuration\Environment;
use Leantime\Core\Support\UserLocales;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Unit\TestCase;

/**
 * A person's date settings for formatting outside their own session: their choices first, then
 * the company's language and the instance defaults, as the Localization middleware does for the
 * signed-in user.
 */
final class UserLocalesTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<int, array<int, string>> Each getSettingsForKeys() call's keys. */
    private array $lookups = [];

    /** @param  array<string, string>  $settings  Stored zp_settings by key. */
    private function locales(array $settings, string $instanceLanguage = 'en-US', string $instanceTimezone = 'America/New_York'): UserLocales
    {
        return new UserLocales(
            $this->make(SettingRepository::class, [
                'getSettingsForKeys' => function (array $keys) use ($settings): array {
                    $this->lookups[] = $keys;

                    return array_intersect_key($settings, array_flip($keys));
                },
            ]),
            $this->make(Environment::class, ['defaultTimezone' => $instanceTimezone, 'language' => $instanceLanguage]),
        );
    }

    public function test_a_persons_own_settings_win(): void
    {
        $locale = $this->locales([
            'usersettings.7.timezone' => 'Europe/Berlin',
            'usersettings.7.language' => 'de-DE',
            'usersettings.7.date_format' => 'Y-m-d',
            'usersettings.7.time_format' => 'g:i a',
            'companysettings.language' => 'fr-FR',
        ])->forUser(7);

        $this->assertSame('Europe/Berlin', $locale->timezone);
        $this->assertSame('de-DE', $locale->language);
        $this->assertSame('de_DE', $locale->carbonLocale());
        $this->assertSame('Y-m-d', $locale->dateFormat);
        $this->assertSame('g:i a', $locale->timeFormat);
    }

    public function test_without_their_own_language_the_companys_is_used_then_the_instances(): void
    {
        $this->assertSame('fr-FR', $this->locales(['companysettings.language' => 'fr-FR'])->forUser(7)->language);
        $this->assertSame('de-DE', $this->locales([], 'de-DE')->forUser(7)->language);
    }

    public function test_without_chosen_formats_their_languages_defaults_apply(): void
    {
        $german = $this->locales(['usersettings.7.language' => 'de-DE'])->forUser(7);
        $american = $this->locales([])->forUser(7);

        // From de-DE.ini and en-US.ini.
        $this->assertSame('d.m.Y', $german->dateFormat);
        $this->assertSame('H:i', $german->timeFormat);
        $this->assertSame('m/d/Y', $american->dateFormat);
        $this->assertSame('h:i A', $american->timeFormat);
    }

    public function test_without_their_own_timezone_the_instance_default_applies_and_a_bad_one_falls_back(): void
    {
        $this->assertSame('America/New_York', $this->locales([])->forUser(7)->timezone);
        $this->assertSame('America/New_York', $this->locales(['usersettings.7.timezone' => 'Mars/Olympus'])->forUser(7)->timezone);
        $this->assertSame('UTC', $this->locales([], 'en-US', 'Not/AZone')->forUser(7)->timezone);
    }

    public function test_a_language_code_that_isnt_one_is_ignored(): void
    {
        $locale = $this->locales(['usersettings.7.language' => '../../etc/passwd'])->forUser(7);

        $this->assertSame('en-US', $locale->language);
        $this->assertSame('m/d/Y', $locale->dateFormat);
    }

    public function test_chosen_formats_are_only_what_the_person_picked(): void
    {
        $locales = $this->locales(['usersettings.7.time_format' => 'g:i a']);

        $this->assertSame(['date' => null, 'time' => 'g:i a'], $locales->chosenFormats(7));
        $this->assertCount(1, $this->lookups, 'one read covers the locale and the chosen formats');
        $locales->forUser(7);
        $this->assertCount(1, $this->lookups);
    }

    public function test_settings_are_read_once_per_person(): void
    {
        $locales = $this->locales([]);
        $locales->forUser(7);
        $locales->forUser(7);
        $locales->forUser(8);

        $this->assertCount(2, $this->lookups);
    }
}
