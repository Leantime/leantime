<?php

namespace Leantime\Core\Support;

use Leantime\Core\Configuration\Environment;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;

/**
 * Looks up a person's {@see UserLocale} from their settings, for code that formats dates for
 * someone other than the signed-in user (notifications, emails, background jobs).
 *
 * The fallbacks match the Localization middleware's for the signed-in user: the person's
 * language, else the company's, else the instance default; their timezone, else the instance
 * default; their date and time formats, else their language's defaults.
 */
class UserLocales
{
    /** @var array<int, UserLocale> by user id, for this instance's lifetime */
    private array $byUser = [];

    /** @var array<int, array{date: ?string, time: ?string}> by user id: the formats they chose */
    private array $chosenFormats = [];

    /** @var array<string, array{date: string, time: string}> language → its ini formats */
    private static array $iniFormats = [];

    public function __construct(
        private readonly SettingRepository $settings,
        private readonly Environment $config,
    ) {}

    public function forUser(int $userId): UserLocale
    {
        if (isset($this->byUser[$userId])) {
            return $this->byUser[$userId];
        }

        $keys = ['companysettings.language'];
        if ($userId > 0) {
            $keys = array_merge($keys, [
                'usersettings.'.$userId.'.language',
                'usersettings.'.$userId.'.timezone',
                'usersettings.'.$userId.'.date_format',
                'usersettings.'.$userId.'.time_format',
            ]);
        }

        try {
            $stored = $this->settings->getSettingsForKeys($keys);
        } catch (\Throwable) {
            $stored = [];
        }
        $setting = static fn (string $key): ?string => is_string($stored[$key] ?? null) && $stored[$key] !== '' ? $stored[$key] : null;

        $language = $this->language([
            $setting('usersettings.'.$userId.'.language'),
            $setting('companysettings.language'),
            (string) $this->config->language,
        ]);
        $formats = self::iniFormats($language);
        $this->chosenFormats[$userId] = [
            'date' => $setting('usersettings.'.$userId.'.date_format'),
            'time' => $setting('usersettings.'.$userId.'.time_format'),
        ];

        return $this->byUser[$userId] = new UserLocale(
            timezone: $this->timezone([$setting('usersettings.'.$userId.'.timezone'), (string) $this->config->defaultTimezone]),
            language: $language,
            dateFormat: $setting('usersettings.'.$userId.'.date_format') ?? $formats['date'],
            timeFormat: $setting('usersettings.'.$userId.'.time_format') ?? $formats['time'],
        );
    }

    /**
     * The date and time formats the person chose themselves; null where they kept their language's
     * default. The web session stores only these, so a language change also changes the default.
     *
     * @return array{date: ?string, time: ?string}
     */
    public function chosenFormats(int $userId): array
    {
        $this->forUser($userId);

        return $this->chosenFormats[$userId];
    }

    /**
     * The first candidate that looks like a language code, else 'en-US'. Letters, digits and
     * hyphens only, since it names a language file below.
     *
     * @param  array<int, string|null>  $candidates
     */
    private function language(array $candidates): string
    {
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $candidate) === 1) {
                return $candidate;
            }
        }

        return 'en-US';
    }

    /**
     * The first candidate PHP accepts as a timezone, else UTC.
     *
     * @param  array<int, string|null>  $candidates
     */
    private function timezone(array $candidates): string
    {
        foreach ($candidates as $candidate) {
            if (! is_string($candidate) || $candidate === '') {
                continue;
            }
            try {
                return (new \DateTimeZone($candidate))->getName();
            } catch (\Exception) {
                continue;
            }
        }

        return 'UTC';
    }

    /**
     * A language's default date and time formats from its ini files (custom/Language overriding
     * app/Language), falling back to en-US's. Read from the files rather than through
     * Language::__(), which answers with the signed-in user's formats when they chose any.
     *
     * @return array{date: string, time: string}
     */
    private static function iniFormats(string $language): array
    {
        if (isset(self::$iniFormats[$language])) {
            return self::$iniFormats[$language];
        }

        $formats = ['date' => '', 'time' => ''];
        foreach ([APP_ROOT.'/app/Language/', APP_ROOT.'/custom/Language/'] as $folder) {
            $file = $folder.$language.'.ini';
            if (! is_file($file)) {
                continue;
            }
            $ini = @parse_ini_file($file, false, INI_SCANNER_RAW);
            if (! is_array($ini)) {
                continue;
            }
            if (! empty($ini['language.dateformat'])) {
                $formats['date'] = (string) $ini['language.dateformat'];
            }
            if (! empty($ini['language.timeformat'])) {
                $formats['time'] = (string) $ini['language.timeformat'];
            }
        }

        if ($language !== 'en-US') {
            $english = self::iniFormats('en-US');
            $formats['date'] = $formats['date'] !== '' ? $formats['date'] : $english['date'];
            $formats['time'] = $formats['time'] !== '' ? $formats['time'] : $english['time'];
        }

        return self::$iniFormats[$language] = [
            'date' => $formats['date'] !== '' ? $formats['date'] : 'Y-m-d',
            'time' => $formats['time'] !== '' ? $formats['time'] : 'H:i',
        ];
    }
}
