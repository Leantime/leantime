<?php

namespace Acceptance;

use Codeception\Attribute\Depends;
use Codeception\Attribute\Group;
use Tests\Support\AcceptanceTester;
use Tests\Support\Page\Acceptance\Login;

/**
 * The period menu of the Status Report after the browser's Back button. htmx restores the page
 * and runs the menu's script again: the menu then opened and closed in the same click, and the
 * calendar of the From and To fields didn't open. The script also runs again when a dialog
 * refreshes the page in place.
 */
class PeriodMenuCest
{
    private const BUTTON = '.lt-periodpicker-btn';

    private const MENU = '.lt-periodpicker-menu';

    public function _before(AcceptanceTester $I, Login $loginPage): void
    {
        $loginPage->login('test@leantime.io', 'Test123456!');
        $I->amOnPage('/projects/changeCurrentProject/'.(int) $I->grabFromDatabase('zp_projects', 'id', []));
    }

    #[Group('report')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function thePeriodMenuWorksAfterBack(AcceptanceTester $I): void
    {
        $I->wantTo('Open the period menu and its calendar after the Back button');

        $I->amOnPage('/reports/project?preset=thisQuarter');
        $I->waitForJS('return document.readyState === "complete" && !!window.htmx && !!document.querySelector("'.self::BUTTON.'");', 60);
        $this->openMenu($I);

        $this->click($I, self::MENU.' a[href*="preset=lastQuarter"]');
        $I->waitForJS('return location.search.indexOf("lastQuarter") !== -1;', 30);

        $I->moveBack();
        $I->waitForJS('return location.search.indexOf("thisQuarter") !== -1 && !!document.querySelector("'.self::BUTTON.'");', 30);
        $I->wait(1);
        $this->openMenu($I);

        $this->openCalendar($I);
    }

    #[Group('report')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function thePeriodMenuWorksAfterADialogRefreshedThePage(AcceptanceTester $I): void
    {
        $I->wantTo('Open the period menu and its calendar after a dialog refreshed the page in place');

        $I->amOnPage('/reports/project?preset=thisQuarter');
        $I->waitForJS('return document.readyState === "complete" && !!window.leantime && !!leantime.modals && !!document.querySelector("'.self::BUTTON.'");', 60);

        $I->executeJS('document.addEventListener("lt:ui:page.refreshed", function () { window.refreshedInPlace = true; }); leantime.modals.softReload();');
        $I->waitForJS('return window.refreshedInPlace === true;', 30);
        $this->openMenu($I);
        $this->openCalendar($I);
    }

    /** One click, then the menu has to be open. */
    private function openMenu(AcceptanceTester $I): void
    {
        $this->click($I, self::BUTTON);
        $I->waitForJS('return !document.querySelector("'.self::MENU.'").hasAttribute("hidden");', 10);
    }

    private function openCalendar(AcceptanceTester $I): void
    {
        $I->executeJS('jQuery("'.self::MENU.' .lt-periodpicker-input").first().trigger("focus");');
        $I->waitForElementVisible('#ui-datepicker-div .ui-datepicker-calendar', 10);
    }

    /** Clicks by script, because a first visit can show a help window over the page. */
    private function click(AcceptanceTester $I, string $selector): void
    {
        $I->executeJS('document.querySelector('.json_encode($selector).').click();');
    }
}
