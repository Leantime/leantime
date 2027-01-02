<?php

namespace Unit\app\Domain\Auth\Templates;

use Codeception\Test\Feature\Stub;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\Template;
use Leantime\Domain\Auth\Services\Auth;
use Unit\TestCase;

/**
 * The password form is only hidden while the login page shows another way to sign in. Otherwise
 * nobody could get in, for example when the plugin with the sign-in buttons is off.
 */
final class LoginFormRenderTest extends TestCase
{
    use Stub;

    private const PROVIDER_BUTTON = '<div><a href="http://localhost/sso/start" class="btn">Acme ID</a></div>';

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        // The view factory discovers plugin composer paths and can() checks the permission
        // engine; both hit the database, which unit tests do not have.
        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturn(true);
        app()->instance(PermissionService::class, $permissions);
    }

    /**
     * @param  bool  $hide  The installation asks for the form to be hidden.
     * @param  string  $fromPlugins  What plugins print at the end of the page.
     * @param  string  $label  The translation key of the label over the first field.
     */
    private function page(bool $hide, bool $oidc = false, string $fromPlugins = '', string $label = 'label.email'): \DOMXPath
    {
        $tpl = $this->make(Template::class, [
            'displayInlineNotification' => '',
            'dispatchTplEvent' => function (string $hook) use ($fromPlugins): void {
                echo $hook === 'beforeRegcontentClose' ? $fromPlugins : '';
            },
        ]);

        // The header component reads it as shared data, as on a real page.
        view()->share('tpl', $tpl);

        $html = view('auth::login', [
            'layout' => 'global::layouts.blank', 'noLoginForm' => $hide, 'oidcEnabled' => $oidc,
            'inputLabel' => $label, 'inputPlaceholder' => 'input.placeholders.enter_email', 'redirectUrl' => '',
        ])->render();

        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new \DOMXPath($dom);
    }

    private function hasPasswordForm(\DOMXPath $page): bool
    {
        return $page->query('//form[@id="login"]//input[@name="password"]')->length === 1;
    }

    private function buttons(\DOMXPath $page): int
    {
        return $page->query('//a[contains(@href, "/sso/start")]')->length;
    }

    public function test_the_form_stays_when_there_is_no_other_way_to_sign_in(): void
    {
        $page = $this->page(hide: true);

        $this->assertTrue($this->hasPasswordForm($page));
        $this->assertStringNotContainsString(__('text.no_login_form'), $page->document->textContent);
    }

    public function test_a_plugin_that_prints_no_button_is_no_way_to_sign_in(): void
    {
        foreach ([
            "\n<div class=\"providers\">\n</div>\n",
            '<!-- '.self::PROVIDER_BUTTON.' -->',
            '<form><input type="hidden" name="provider" value="acme"></form>',
            '<div hidden>'.self::PROVIDER_BUTTON.'<button>Go</button><input type="submit"></div>',
            '<template>'.self::PROVIDER_BUTTON.'</template>',
        ] as $fromPlugins) {
            $this->assertTrue($this->hasPasswordForm($this->page(hide: true, fromPlugins: $fromPlugins)), $fromPlugins);
        }
    }

    public function test_the_form_is_hidden_while_a_plugin_shows_its_button(): void
    {
        $page = $this->page(hide: true, fromPlugins: self::PROVIDER_BUTTON);

        $this->assertFalse($this->hasPasswordForm($page));
        $this->assertSame(1, $this->buttons($page));
        $this->assertStringContainsString(__('text.no_login_form'), $page->document->textContent);
    }

    public function test_the_form_is_hidden_while_openid_connect_is_on(): void
    {
        $page = $this->page(hide: true, oidc: true);

        $this->assertFalse($this->hasPasswordForm($page));
        $this->assertSame(1, $page->query('//a[contains(@href, "/oidc/login")]')->length);
    }

    public function test_an_installation_that_does_not_hide_the_form_always_shows_it(): void
    {
        foreach ([[false, ''], [true, ''], [false, self::PROVIDER_BUTTON], [true, self::PROVIDER_BUTTON]] as [$oidc, $fromPlugins]) {
            $page = $this->page(hide: false, oidc: $oidc, fromPlugins: $fromPlugins);

            $this->assertTrue($this->hasPasswordForm($page));
            $this->assertSame($fromPlugins === '' ? 0 : 1, $this->buttons($page), 'a plugin button is printed once, below the form');
        }
    }

    public function test_the_label_says_what_the_field_accepts(): void
    {
        foreach (['label.email' => 'Email', 'label.email_or_username' => 'Username or email'] as $key => $text) {
            $label = $this->page(hide: false, label: $key)->query('//label[@for="username"]')->item(0);

            $this->assertSame($text, trim((string) $label?->textContent));
        }
    }

    public function test_what_counts_as_a_way_to_sign_in(): void
    {
        $this->assertTrue(Auth::offersSignIn('<form method="post"><button>Go</button></form>'));
        $this->assertTrue(Auth::offersSignIn('<INPUT type="submit">'));
        $this->assertTrue(Auth::offersSignIn('<a onclick="signIn()">Acme ID</a>'));
        $this->assertTrue(Auth::offersSignIn('<a href="/sso/start"><svg><path d="M0 0"/></svg> Änderung & mehr</a>'));

        foreach (['', "\n ", '<div>Welcome</div><abbr>SSO</abbr>', '<a name="top"></a>', '<button disabled>Acme ID</button>', '<input type="hidden" name="provider">', '<a href="/sso/start" hidden>Acme ID</a>'] as $html) {
            $this->assertFalse(Auth::offersSignIn($html), $html);
        }
    }
}
