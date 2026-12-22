<?php

namespace Acceptance;

use Codeception\Attribute\Depends;
use Codeception\Attribute\Group;
use Tests\Support\AcceptanceTester;
use Tests\Support\Page\Acceptance\Login;

class LoginCest
{
    public function _before(AcceptanceTester $I) {}

    #[Group('login')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function loginPageWorks(AcceptanceTester $I): void
    {
        $I->amOnPage('/auth/login');
        $I->see('Sign in');
    }

    #[Group('login')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function loginDeniedForWrongCredentials(AcceptanceTester $I): void
    {
        $I->amOnPage('/auth/login');
        $I->waitForElementVisible('#login', 10);
        $I->fillField(['name' => 'username'], 'test@leantime.io');
        $I->fillField(['name' => 'password'], 'WrongPassword');
        $I->click('Sign in');
        $I->waitForElementVisible('.login-alert');

        $I->see("That email or password didn't match.");
    }

    #[Group('login')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function loginSuccessfully(AcceptanceTester $I, Login $loginPage): void
    {
        $loginPage->login('test@leantime.io', 'Test123456!');
    }

    #[Group('login')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function loginFormIsHidden(AcceptanceTester $I): void
    {
        $_ENV['LEAN_DISABLE_LOGIN_FORM'] = true;

        $I->amOnPage('/auth/login');
        $I->dontSeeElementInDOM('div#login');
    }
}
