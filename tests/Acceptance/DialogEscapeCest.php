<?php

namespace Acceptance;

use Codeception\Attribute\Depends;
use Facebook\WebDriver\WebDriverKeys;
use Tests\Support\AcceptanceTester;
use Tests\Support\Page\Acceptance\Login;

/**
 * After something is saved in a dialog the page behind it refreshes in place, which removes the
 * listeners the page's own scripts added. Escape must still close the next dialog, also on pages
 * whose script sets up dialogs (the calendar).
 */
class DialogEscapeCest
{
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function escapeClosesADialogAfterThePageWasRefreshedInPlace(AcceptanceTester $I, Login $loginPage)
    {
        $I->wantTo('Close a dialog with Escape after the page behind it refreshed in place');

        $loginPage->login('test@leantime.io', 'Test123456!');
        $I->amOnPage('/calendar/showMyCalendar');
        $I->waitForJS('return document.readyState === "complete" && !!window.leantime && !!jQuery.nmTop;', 60);

        $I->executeJS('document.addEventListener("lt:ui:page.refreshed", function () { window.__refreshed = true; }); leantime.modals.softReload();');
        $I->waitForJS('return window.__refreshed === true;', 60);
        $I->wait(1);

        $I->executeJS('location.hash = "#/calendar/addEvent";');
        $I->waitForElementVisible('.nyroModalCont #event_date_from', 60);
        $I->wait(1);
        $I->pressKey('body', WebDriverKeys::ESCAPE);
        $I->waitForElementNotVisible('.nyroModalCont', 30);
    }
}
