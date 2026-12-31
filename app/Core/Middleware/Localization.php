<?php

namespace Leantime\Core\Middleware;

use Carbon\CarbonImmutable;
use Closure;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Core\Support\UserLocales;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Symfony\Component\HttpFoundation\Response;

class Localization
{
    public function __construct(
        private readonly SettingRepository $settingsRepo,
        private readonly Environment $config,
        private readonly Language $language,
        private ?UserLocales $locales = null,
    ) {
        $this->locales ??= new UserLocales($settingsRepo, $config);
    }

    /**
     * Handle the incoming request.
     *
     * @param  IncomingRequest  $request  The incoming request object.
     * @param  Closure  $next  The closure to execute next.
     * @return Response The response object.
     *
     * @throws \ReflectionException
     */
    public function handle(IncomingRequest $request, Closure $next): Response
    {
        $this->loadFormats();

        // dtHelper() is shared for the whole request and reads the timezone and formats when it is
        // made. Signing in with a token (the API) already used it, before these settings were
        // loaded, so that one still has the instance's defaults: the next call makes a new one.
        app()->forgetInstance(DateTimeHelper::class);

        return $next($request);
    }

    /**
     * Puts the person's language, timezone and date and time formats in the session and in Carbon.
     */
    private function loadFormats(): void
    {
        // Check if localization settings are already cached in the session.
        // Settings rarely change mid-session, so we only fetch from DB on first load.
        // When users change their settings, the settings save endpoint refreshes the session.
        if (session()->has('localization.cached')) {

            CarbonImmutable::mixin(new CarbonMacros(
                session('usersettings.timezone') ?: $this->config->defaultTimezone,
                str_replace('-', '_', session('usersettings.language') ?: session('companysettings.language') ?: $this->config->language),
                session('usersettings.date_format') ?: $this->language->__('language.dateformat'),
                session('usersettings.time_format') ?: $this->language->__('language.timeformat')
            ));

            return;
        }

        // First request in session: the language and timezone fallbacks are UserLocales' (the same
        // ones emails and notifications use for a reader): the person's language, else the
        // company's, else the instance default; their timezone, else the instance default.
        $userId = (int) (session('userdata.id') ?? 0);

        session()->put('companysettings.language', $this->locales->forUser(0)->language);

        if ($userId <= 0) {
            CarbonImmutable::mixin(new CarbonMacros(
                $this->config->defaultTimezone,
                str_replace('-', '_', session('companysettings.language')),
                $this->language->__('language.dateformat'),
                $this->language->__('language.timeformat')
            ));

            session()->put('localization.cached', true);

            return;
        }

        $locale = $this->locales->forUser($userId);
        session()->put('usersettings.language', $locale->language);
        session()->put('usersettings.timezone', $locale->timezone);

        // Only the formats the user chose go into the session. Without a choice the session holds null
        // and Language::__('language.timeformat') answers with the default of the language loaded for
        // that request. Storing the language default here instead froze it: Language::__ prefers the
        // session value, so the next recompute (e.g. after the language changed to French) read the
        // old English "h:i A" back and kept it for the rest of the session (#3877).
        $chosen = $this->locales->chosenFormats($userId);
        session()->put('usersettings.date_format', $chosen['date']);
        session()->put('usersettings.time_format', $chosen['time']);

        // Set macros for CarbonImmutable date handling
        CarbonImmutable::mixin(new CarbonMacros(
            session('usersettings.timezone'),
            str_replace('-', '_', session('usersettings.language')),
            $this->language->__('language.dateformat'),
            $this->language->__('language.timeformat')
        ));

        session()->put('localization.cached', true);
    }
}
