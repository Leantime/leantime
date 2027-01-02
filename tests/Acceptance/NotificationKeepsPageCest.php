<?php

namespace Acceptance;

use Codeception\Attribute\Depends;
use Codeception\Attribute\Group;
use Tests\Support\AcceptanceTester;
use Tests\Support\Page\Acceptance\Login;

/**
 * A notification about something that opens in a window opens it over the page you are on. Its address
 * names the dashboard (for emails), and following that took you away from your page.
 */
class NotificationKeepsPageCest
{
    public function _before(AcceptanceTester $I, Login $loginPage): void
    {
        $loginPage->login('test@leantime.io', 'Test123456!');
    }

    #[Group('notifications')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function theWindowOpensOverThePage(AcceptanceTester $I): void
    {
        $I->wantTo('Open my morning summary from the bell and stay on my page');

        $I->amOnPage('/timesheets/showMy');
        $home = $I->executeJS("return leantime.appUrl.replace(/\\/$/, '') + '/dashboard/home';");
        $I->haveInDatabase('zp_notifications', [
            'userId' => 1,
            'read' => 0,
            'type' => 'morning_summary',
            'module' => 'notifications',
            'moduleId' => 0,
            'datetime' => gmdate('Y-m-d H:i:s'),
            'url' => $home.'#/notifications/comingUp',
            'authorId' => 1,
            'message' => 'Morning summary for the page check',
        ]);

        $I->amOnPage('/timesheets/showMy');
        $I->waitForElementVisible('.notificationHandler', 30);
        $I->click('.notificationHandler');
        $I->waitForText('Morning summary for the page check', 30);
        $I->click('Morning summary for the page check');

        $I->waitForElementVisible('.nyroModalCont', 30);
        $I->seeInCurrentUrl('/timesheets/showMy');
        $I->seeElementInDOM('#timesheetList');
        $I->dontSeeElement('#notificationsList');
    }
}
