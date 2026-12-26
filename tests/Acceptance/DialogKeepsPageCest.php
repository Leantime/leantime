<?php

namespace Acceptance;

use Codeception\Attribute\Depends;
use Codeception\Attribute\Group;
use PHPUnit\Framework\Assert;
use Tests\Support\AcceptanceTester;
use Tests\Support\Page\Acceptance\Login;

/**
 * Dialogs that used to end in a full page load: a to-do opened from an email link, and "Yes, delete".
 * A JS marker set on the page is gone after a page load.
 */
class DialogKeepsPageCest
{
    private int $ticketId = 0;

    public function _before(AcceptanceTester $I, Login $loginPage): void
    {
        $loginPage->login('test@leantime.io', 'Test123456!');

        $projectId = (int) $I->grabFromDatabase('zp_projects', 'id', []);
        $this->ticketId = (int) $I->haveInDatabase('zp_tickets', [
            'headline' => 'Keeps the page',
            'type' => 'task',
            'projectId' => $projectId,
            'userId' => (int) $I->grabFromDatabase('zp_user', 'id', ['username' => 'test@leantime.io']),
            'status' => 3,
            'date' => '2026-10-01 00:00:00',
        ]);
        $I->amOnPage('/projects/changeCurrentProject/'.$projectId);
    }

    #[Group('ticket')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function savingAToDoOpenedFromAnEmailLinkKeepsThePage(AcceptanceTester $I): void
    {
        $I->wantTo('Open a To-Do from an email link, save it and stay on the board');

        $I->amOnPage('/tickets/showKanban?showTicketModal='.$this->ticketId);
        $I->waitForElementVisible('.nyroModalCont .main-title-input', 60);
        $I->executeJS('window.__marker = "kept";');
        $I->fillField('.nyroModalCont .main-title-input', 'Saved from the link');
        $I->clickWithRetry('.nyroModalCont .saveTicketBtn');
        $I->waitForElement('.growl', 60);
        $I->executeJS('jQuery.nmTop() && jQuery.nmTop().close();');

        $I->waitForText('Saved from the link', 30, '#ticket_'.$this->ticketId);
        Assert::assertSame('kept', $I->executeJS('return window.__marker || "reloaded";'));
    }

    #[Group('ticket')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function deletingAToDoKeepsThePage(AcceptanceTester $I): void
    {
        $I->wantTo('Delete a To-Do on the board and stay on the same page');

        $I->amOnPage('/tickets/showKanban');
        $I->waitForElement('#ticket_'.$this->ticketId, 60);
        $I->executeJS('window.__marker = "kept"; location.hash = "#/tickets/delTicket/'.$this->ticketId.'";');
        $I->waitForElementVisible('.nyroModalCont input[name=del]', 60);
        $I->clickWithRetry('.nyroModalCont input[name=del]');

        $I->waitForElementNotVisible('#ticket_'.$this->ticketId, 60);
        $I->waitForElementNotVisible('.nyroModalCont', 30);
        $I->seeElement('.growl');
        Assert::assertSame('kept', $I->executeJS('return window.__marker || "reloaded";'));
        $I->dontSeeInDatabase('zp_tickets', ['id' => $this->ticketId]);
    }
}
