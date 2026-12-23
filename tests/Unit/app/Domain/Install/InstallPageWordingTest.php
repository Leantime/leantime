<?php

namespace Unit\app\Domain\Install;

use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\Template;
use Unit\TestCase;

/**
 * The first page of a new install greets someone who has never been here, and says what happens
 * and where the password comes from. /install/update shares the greeting's listener.
 */
final class InstallPageWordingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        $plugins = $this->createStub(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);
    }

    /** The side panel's greeting on a path, with the route set as the front controller sets it. */
    private function greetingOn(string $path): string
    {
        $request = IncomingRequest::create($path);
        app()->instance('request', $request);

        // Without its constructor, which reads permissions from the database.
        $frontController = (new \ReflectionClass(Frontcontroller::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Frontcontroller::class, 'incomingRequest'))->setValue($frontController, $request);
        $frontController->parseRequestParts($request);

        // include, not include_once: another test may have reset the listeners already loaded.
        include APP_ROOT.'/app/Domain/Install/register.php';

        return EventDispatcher::dispatch_filter('welcomeText', 'headlines.welcome_back', [], 'leantime.domain.install.template');
    }

    public function test_the_installer_and_the_database_update_do_not_say_welcome_back(): void
    {
        $this->assertStringContainsString(__('headlines.welcome'), $this->greetingOn('/install'));
        $this->assertStringContainsString(__('headlines.welcome'), $this->greetingOn('/install/update'));
    }

    public function test_other_pages_keep_their_greeting(): void
    {
        $this->assertSame('headlines.welcome_back', $this->greetingOn('/auth/login'));
    }

    public function test_the_install_page_says_the_password_comes_next(): void
    {
        app('view')->share('tpl', $this->createStub(Template::class));

        $html = view('install::new', ['layout' => 'global::layouts.blank'])->render();

        $this->assertStringContainsString('Set up Leantime', $html);
        $this->assertStringContainsString('Your admin account', $html);
        $this->assertStringContainsString("You'll choose a password on the next step.", $html);
    }
}
