<?php

declare(strict_types=1);

namespace Tests\Support\Page\Acceptance;

use Codeception\Util\Fixtures;

class Login
{
    /**
     * @var \Tests\Support\AcceptanceTester;
     */
    protected $I;

    public function __construct(\Tests\Support\AcceptanceTester $I, Install $installPage)
    {
        $this->I = $I;
        $this->installPage = $installPage;
    }

    public function login($username, $password): void
    {
        if ($this->loadSessionShapshot('leantime_session')) {
            return;
        }

        if (! Fixtures::exists('installed')) {
            $this->installPage->install(
                'test@leantime.io',
                'Test123456!',
                'John',
                'Smith',
                'Smith & Co'
            );
        }

        $this->I->amOnPage('/auth/login');
        $this->I->fillField(['name' => 'username'], $username);
        $this->I->fillField(['name' => 'password'], $password);
        $this->I->click('Sign in');
        $this->I->waitForElementVisible('.welcome-widget', 120);
        $this->I->see('Hi John');

        $this->saveSessionSnapshot('leantime_session');
    }

    protected function loadSessionShapshot(string $name): bool
    {
        if (! Fixtures::exists($name)) {
            return false;
        }

        // Leave the previous test's page first. Codeception clears cookies between tests but keeps
        // that page open, so its background requests (HTMX widgets, polling, follow-ups of a drag)
        // can go out without a session cookie, get a new guest session, and overwrite the cookie
        // set below before the test's first page loads. A static file runs no scripts and sets no
        // cookie.
        $this->I->amOnPage('/robots.txt');
        $this->I->setCookie($name, Fixtures::get($name));

        return true;
    }

    protected function saveSessionSnapshot(string $name): void
    {
        Fixtures::add($name, $this->I->grabCookie($name));
    }
}
