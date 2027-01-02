<?php

namespace Leantime\Views\Composers;

use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\UI\Composer;
use Leantime\Core\UI\FontFiles;
use Leantime\Core\UI\PageTitle;
use Leantime\Core\UI\Theme;
use Leantime\Domain\Menu\Repositories\Menu;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Setting\Repositories\Setting;
use Leantime\Domain\Setting\Services\Setting as SettingService;

class Header extends Composer
{
    public static array $views = [
        'global::sections.header',
    ];

    private Environment $config;

    private Theme $themeCore;

    private \Leantime\Domain\Api\Services\I18n $i18nService;

    private AppSettings $appSettings;

    private Setting $settingsRepo;

    private Menu $menuRepo;

    private PageTitle $pageTitle;

    private Projects $projectService;

    public function init(
        \Leantime\Domain\Api\Services\I18n $i18nService,
        Setting $settingsRepo,
        Environment $config,
        AppSettings $appSettings,
        Theme $themeCore,
        Menu $menuRepo,
        PageTitle $pageTitle,
        Projects $projectService
    ): void {
        $this->i18nService = $i18nService;
        $this->settingsRepo = $settingsRepo;
        $this->config = $config;
        $this->appSettings = $appSettings;
        $this->themeCore = $themeCore;
        $this->menuRepo = $menuRepo;
        $this->pageTitle = $pageTitle;
        $this->projectService = $projectService;
    }

    /**
     * Variables for the page header: site name, theme, colors, background and the
     * editor settings that the page's JavaScript reads (window.leantime.editorSettings).
     *
     * @return array<string, mixed>
     */
    public function with(): array
    {
        // Batch-preload all theme settings in a single query on first load.
        // This populates SettingCache's in-memory tier so all subsequent
        // getSetting() calls from getActive(), getColorMode(), etc. are instant.
        $this->themeCore->preloadUserSettings();

        $theme = $this->themeCore->getActive();
        $colorMode = $this->themeCore->getColorMode();
        $colorScheme = $this->themeCore->getColorScheme();
        $themeFont = $this->themeCore->getFont();

        // Set colors to use
        if (! session()->exists('companysettings.sitename')) {
            $sitename = $this->settingsRepo->getSetting('companysettings.sitename');
            if ($sitename !== false) {
                session(['companysettings.sitename' => $sitename]);
            } else {
                session(['companysettings.sitename' => $this->config->sitename]);
            }
        }

        $backgroundOpacity = 0.1;
        if ($this->themeCore->getBackgroundType() == 'image') {
            $backgroundOpacity = 1;
        }

        $sitename = session('companysettings.sitename') ?? '';

        // Paper is always light: a dark page also brings the theme's light styles, for print only.
        $printStyleUrl = $this->themeCore->getPrintStyleUrl();

        return [
            'sitename' => $sitename,
            'pageTitle' => PageTitle::build($this->pageTitle->name(), $this->titleProjectName(), $sitename),
            'primaryColor' => $this->themeCore->getPrimaryColor(),
            'theme' => $theme,
            'version' => $this->appSettings->appVersion ?? '',
            'softReload' => (bool) $this->config->softReload,
            'themeScripts' => [
                $this->themeCore->getJsUrl(),
                $this->themeCore->getCustomJsUrl(),
            ],
            'themeColorMode' => $colorMode,
            'themeColorScheme' => $colorScheme,
            'themeFont' => $themeFont,
            'fontFiles' => FontFiles::urls($this->appSettings->appVersion ?? '', $this->textFont((string) $themeFont)),
            'i18nVersion' => $this->i18nService->jsDictionaryVersion(),
            'themeStyles' => [
                [
                    'id' => 'themeStyleSheet',
                    'url' => $this->themeCore->getStyleUrl(),
                    'media' => $printStyleUrl ? 'screen' : null,
                ],
                [
                    'url' => $printStyleUrl,
                    'media' => 'print',
                ],
                [
                    'url' => $this->themeCore->getCustomStyleUrl(),
                ],
            ],
            'accents' => [
                $this->themeCore->getPrimaryColor(),
                $this->themeCore->getSecondaryColor(),
                false,  // accent3 uses CSS default
                false,  // accent4 uses CSS default
            ],
            'themeBg' => $this->themeCore->getBackgroundImage(),
            'themeBgCss' => self::toCssString((string) $this->themeCore->getBackgroundImage()),
            'themeOpacity' => $backgroundOpacity,
            'themeType' => $this->themeCore->getBackgroundType(),
            'printAccents' => $printStyleUrl ? $this->themeCore->getBaseAccentColors() : null,
            'emojiSuggestions' => $this->settingsRepo->getSetting(SettingService::SETTING_EMOJI_SUGGESTIONS) !== '0',
        ];
    }

    /**
     * The font as the styles name it. Empty for a font that isn't one of the choices: the value can
     * come from a cookie.
     */
    private function textFont(string $choice): string
    {
        $fonts = $this->themeCore->getAvailableFonts();

        return $fonts[$choice] ?? (in_array($choice, $fonts, true) ? $choice : '');
    }

    /**
     * The current project's name for the tab title, on pages that belong to a project (the ones
     * showing the project menu). Empty on personal and company pages, and when logged out.
     */
    private function titleProjectName(): string
    {
        if (! session()->exists('userdata') || empty(session('currentProject'))) {
            return '';
        }

        $section = $this->menuRepo->getSectionMenuType(Frontcontroller::getCurrentRoute(), 'project');
        if (in_array($section, ['personal', 'company', 'projecthub'], true)) {
            return '';
        }

        // The full, current name: the session copy is cut to 25 characters and is not updated
        // when the project is renamed.
        return (string) ($this->projectService->getProjectName((int) session('currentProject')) ?? '');
    }

    /**
     * Encode a value as a double-quoted CSS string literal safe to print inside a <style> element.
     *
     * The background image URL is user/admin controlled and printed into raw <style> text, where
     * HTML escaping does not apply and FILTER_SANITIZE_URL keeps quotes, parentheses, ";" and "<".
     * Every character outside a conservative URL-safe set is emitted as a CSS hex escape, so the
     * value can neither close the url("...") string nor the <style> element.
     *
     * @param  string  $value  The raw value (e.g. a URL).
     * @return string The quoted CSS string, e.g. "https://x/bg.png".
     */
    public static function toCssString(string $value): string
    {
        $escaped = preg_replace_callback(
            '/[^A-Za-z0-9\/:._\-~?&=%#+,@!$*]/u',
            fn (array $match): string => '\\'.dechex((int) mb_ord($match[0], 'UTF-8')).' ',
            $value
        );

        return '"'.($escaped ?? '').'"';
    }
}
