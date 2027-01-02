<?php

namespace Unit\app\Core\UI;

use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Files\FileManager;
use Leantime\Core\Language;
use Leantime\Core\UI\Theme;
use Leantime\Domain\Setting\Repositories\Setting;

final class ThemeTest extends \Unit\TestCase
{
    use \Codeception\Test\Feature\Stub;

    /**
     * The test object
     *
     * @var Theme
     */
    protected $theme;

    protected $settingsRepoMock;

    protected $languageMock;

    protected $configMock;

    protected $appSettingsMock;

    protected $fileManagerMock;

    protected function setUp(): void
    {

        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        $this->settingsRepoMock = $this->make(Setting::class, [

        ]);
        $this->languageMock = $this->make(Language::class, [

        ]);

        $this->fileManagerMock = $this->make(FileManager::class, [

        ]);

        $this->configMock = $this->make(Environment::class, [
            'primarycolor' => '#123',
            'secondarycolor' => '#123',

        ]);

        $this->appSettingsMock = $this->make(AppSettings::class, [
            'appVersion' => '123',
        ]);

    }

    protected function _after(): void
    {
        $this->theme = null;
    }

    // Write tests below

    /**
     * Test GetMenuTypes method
     */
    public function test_get_default_color_scheme_with_color_env_set(): void
    {

        // Load class to be tested
        $this->theme = new Theme(
            settingsRepo: $this->settingsRepoMock,
            language: $this->languageMock,
            config: $this->configMock,
            appSettings: $this->appSettingsMock,
            fileManager: $this->fileManagerMock
        );

        $colorScheme = $this->theme->getColorScheme();
        $this->assertEquals('companyColors', $colorScheme);

    }

    /**
     * Test GetMenuTypes method
     */
    public function test_get_default_color_scheme_without_env(): void
    {

        $configMock = $this->make(Environment::class, []);

        $theme = new Theme(
            settingsRepo: $this->settingsRepoMock,
            language: $this->languageMock,
            config: $configMock,
            appSettings: $this->appSettingsMock,
            fileManager: $this->fileManagerMock
        );

        $colorScheme = $theme->getColorScheme();
        $this->assertEquals('themeDefault', $colorScheme);

    }

    public function test_forest_gets_readable_colors_in_dark_mode(): void
    {
        $forest = ['name' => 'Forest', 'primaryColor' => '#74211c', 'secondaryColor' => '#32251e'];
        $schemeForMode = new \ReflectionMethod(Theme::class, 'getColorSchemeForMode');

        $darkTheme = $this->make(Theme::class, ['getColorMode' => 'dark']);
        $lightTheme = $this->make(Theme::class, ['getColorMode' => 'light']);

        $this->assertSame(
            ['name' => 'Forest', 'primaryColor' => '#e59a95', 'secondaryColor' => '#c2a89a'],
            $schemeForMode->invoke($darkTheme, 'forrest', $forest)
        );
        $this->assertSame($forest, $schemeForMode->invoke($lightTheme, 'forrest', $forest));
    }
}
