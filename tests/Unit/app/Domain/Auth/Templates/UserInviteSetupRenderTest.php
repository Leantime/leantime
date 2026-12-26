<?php

namespace Unit\app\Domain\Auth\Templates;

use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\Theme;
use Leantime\Domain\Auth\Controllers\UserInvite;
use Unit\TestCase;

/**
 * The set-up screens carry what their script (Auth/Js/signupSetup.js) needs as data attributes:
 * no scripts or click handlers in the page itself.
 */
final class UserInviteSetupRenderTest extends TestCase
{
    private string $layoutDir;

    protected function setUp(): void
    {
        parent::setUp();
        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }
        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);

        // Only the page's own content: the entry layout needs the whole app.
        $this->layoutDir = sys_get_temp_dir().'/lt-signup-layout-'.getmypid();
        @mkdir($this->layoutDir);
        file_put_contents($this->layoutDir.'/bare.blade.php', "@yield('content')");
        app('view')->addNamespace('signuptest', $this->layoutDir);
        app('view')->share(['tpl' => new class
        {
            public function __call(string $name, array $arguments): string
            {
                return '';
            }
        }]);
    }

    protected function tearDown(): void
    {
        @unlink($this->layoutDir.'/bare.blade.php');
        @rmdir($this->layoutDir);

        parent::tearDown();
    }

    private function renderScreen(int $step, bool $hasColorModeChoice = true): string
    {
        $theme = $this->createMock(Theme::class);
        $theme->method('getColorMode')->willReturn('light');
        $theme->method('getActive')->willReturn('default');

        return view('auth::userInviteSetup', [
            'layout' => 'signuptest::bare',
            'setup' => UserInvite::SETUP_STEPS[$step],
            'setupStep' => $step,
            'hasColorModeChoice' => $hasColorModeChoice,
            'themeCore' => $theme,
            'user' => ['firstname' => 'Riley'],
            'userColorMode' => 'light',
            'userTheme' => 'default',
            'themeFont' => 'Roboto',
            // The default before anyone picks: company colours, which this workspace hasn't set.
            'userColorScheme' => 'companyColors',
            'availableThemes' => ['default' => ['name' => 'Default'], 'minimal' => ['name' => 'Minimal']],
            'availableFonts' => ['roboto' => 'Roboto', 'atkinson' => 'Atkinson Hyperlegible'],
            'setupBackgrounds' => [
                'themeDefault' => ['name' => 'Leantime', 'primaryColor' => '#004666', 'secondaryColor' => '#00a887'],
            ],
        ])->render();
    }

    public function test_the_screens_have_no_inline_scripts_or_click_handlers(): void
    {
        foreach (array_keys(UserInvite::SETUP_STEPS) as $step) {
            $html = $this->renderScreen($step, hasColorModeChoice: false);

            $this->assertStringNotContainsString('onclick', $html, "step $step");
            $this->assertStringNotContainsString('<script', $html, "step $step");
            $this->assertStringContainsString('data-setup-choice="'.UserInvite::SETUP_STEPS[$step]['key'].'"', $html);
        }
    }

    public function test_only_a_first_visit_follows_the_computers_light_or_dark(): void
    {
        $this->assertStringContainsString('data-setup-match-computer', $this->renderScreen(2, hasColorModeChoice: false));
        $this->assertStringNotContainsString('data-setup-match-computer', $this->renderScreen(2, hasColorModeChoice: true));
        $this->assertStringNotContainsString('data-setup-match-computer', $this->renderScreen(3, hasColorModeChoice: false));
    }

    public function test_a_background_carries_its_colours_and_the_default_is_picked(): void
    {
        $html = $this->renderScreen(5);

        $this->assertStringContainsString('data-accent1="#004666"', $html);
        $this->assertStringContainsString('data-accent2="#00a887"', $html);
        $this->assertSame(1, substr_count($html, "checked='checked'"));
    }
}
