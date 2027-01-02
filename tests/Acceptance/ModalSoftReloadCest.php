<?php

namespace Acceptance;

use Codeception\Attribute\Depends;
use Codeception\Attribute\Group;
use PHPUnit\Framework\Assert;
use Tests\Support\AcceptanceTester;
use Tests\Support\Page\Acceptance\Login;

/**
 * Closing a modal used to reload the whole page (#1809, #2969). A modal that changed nothing now
 * closes without any refresh, and one that changed data refreshes the page content in place.
 * Forms with data-lt-save-in-place save the same way. A JS marker set on the page survives all of
 * these, which it would not across a full page load.
 */
class ModalSoftReloadCest
{
    private int $ticketId = 0;

    public function _before(AcceptanceTester $I, Login $loginPage): void
    {
        $loginPage->login('test@leantime.io', 'Test123456!');

        $projectId = (int) $I->grabFromDatabase('zp_projects', 'id', []);
        $userId = (int) $I->grabFromDatabase('zp_user', 'id', ['username' => 'test@leantime.io']);
        $this->ticketId = (int) $I->haveInDatabase('zp_tickets', [
            'headline' => 'Soft reload test',
            'type' => 'task',
            'projectId' => $projectId,
            'userId' => $userId,
            'status' => 3,
            'date' => '2026-10-01 00:00:00',
        ]);

        $I->amOnPage('/projects/changeCurrentProject/'.$projectId);
        $I->amOnPage('/tickets/showKanban');
        $I->waitForElement('#ticket_'.$this->ticketId, 60);
        $I->executeJS('window.__softReloadMarker = "kept";');
    }

    #[Group('ticket')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function closingAnUnchangedModalDoesNotReload(AcceptanceTester $I): void
    {
        $I->wantTo('Close a To-Do modal without changes and stay on the same page instance');

        $this->openTicketModal($I);
        $I->executeJS('jQuery.nmTop().close();');
        $I->waitForElementNotVisible('.nyroModalCont', 30);
        $I->wait(2);

        Assert::assertSame('kept', $I->executeJS('return window.__softReloadMarker || "reloaded";'));
        $I->seeElement('#ticket_'.$this->ticketId);
    }

    #[Group('ticket')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function savingInAModalRefreshesTheBoardInPlace(AcceptanceTester $I): void
    {
        $I->wantTo('Save a To-Do in its modal and see the board updated without a full page reload');

        $this->openTicketModal($I);
        $I->waitForElementVisible('.nyroModalCont .main-title-input', 60);
        $I->fillField('.nyroModalCont .main-title-input', 'Soft reload test renamed');
        $I->clickWithRetry('.nyroModalCont .saveTicketBtn');
        $I->waitForElement('.growl', 60);
        $I->executeJS('jQuery.nmTop() && jQuery.nmTop().close();');
        $I->waitForElementNotVisible('.nyroModalCont', 30);

        $I->waitForText('Soft reload test renamed', 30, '#ticket_'.$this->ticketId);
        Assert::assertSame('kept', $I->executeJS('return window.__softReloadMarker || "reloaded";'));
        // Nothing of the closed dialog is left open for the next Escape or dialog to act on.
        Assert::assertFalse($I->executeJS('return !!jQuery.nmTop();'));
        // The board is interactive again after the in-place refresh.
        Assert::assertGreaterThan(0, (int) $I->executeJS('return document.querySelectorAll(".ui-sortable").length;'));
    }

    #[Group('ticket')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function addingAToDoOnTheBoardKeepsThePageAndTextInAnotherColumn(AcceptanceTester $I): void
    {
        $I->wantTo('Add a To-Do on the board without a page load, with text in another column kept');

        $I->executeJS(<<<'JS'
            const [first, second] = document.querySelectorAll('[data-lt-add-panel]');
            leantime.addToggle.open(second);
            second.querySelector('[data-quickadd-input]').value = 'Not saved yet';
            first.querySelector('[data-quickadd-input]').value = 'Added in place';
            first.querySelector('form').requestSubmit();
            JS);

        $I->waitForText('Added in place', 30, '.kanbanBoard');
        Assert::assertSame('kept', $I->executeJS('return window.__softReloadMarker || "reloaded";'));
        Assert::assertSame('Not saved yet', $I->executeJS(
            'return document.querySelector("[data-lt-add-panel]:not([hidden]) [data-quickadd-input]").value;'
        ));
    }

    #[Group('ticket')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function addingAToDoInTheListKeepsTheOpenToDoWorking(AcceptanceTester $I): void
    {
        $I->wantTo('Add a To-Do in the list and go on working in the To-Do that is open beside it');

        $I->amOnPage('/tickets/showList');
        $I->waitForElement('#row-'.$this->ticketId, 60);
        $I->executeJS('window.__softReloadMarker = "kept"; document.getElementById("row-'.$this->ticketId.'").click();');
        // The subtasks load on their own.
        $I->waitForElement('#ticketContent #ticketSubtasks form', 60);
        $I->waitForElement('#ticketContent .uppy-Root', 60);
        $I->executeJS(<<<'JS'
            const form = document.querySelector('.ticketListSidebar form');
            form.querySelector('[name=headline]').value = 'Added beside an open one';
            form.requestSubmit(form.querySelector('[type=submit]'));
            JS);

        $I->waitForText('Added beside an open one', 30, '.ticketListSidebar');
        Assert::assertSame('kept', $I->executeJS('return window.__softReloadMarker || "reloaded";'));
        $I->seeElementInDOM('#ticketContent #ticketSubtasks form');
        $I->dontSeeElementInDOM('#ticketContent [data-lt-was]');
        // Its upload field too.
        $I->seeElementInDOM('#ticketContent .uppy-Root');
    }

    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function savingOneSectionOfTheProfileKeepsTheOpenTabAndUnsavedText(AcceptanceTester $I): void
    {
        $I->wantTo('Save my notification settings without a page load, with typed text in another tab kept');

        $I->amOnPage('/users/editOwn#notifications');
        $I->waitForElementVisible('#notifications input[type=submit]', 60);
        $I->executeJS('window.__softReloadMarker = "kept"; document.getElementById("phone").value = "555 1234";');
        $I->clickWithRetry('#notifications input[type=submit]');
        $I->waitForElement('.growl', 60);

        Assert::assertSame('kept', $I->executeJS('return window.__softReloadMarker || "reloaded";'));
        Assert::assertSame('555 1234', $I->executeJS('return document.getElementById("phone").value;'));
        $I->seeElement('#notifications input[type=submit]');
    }

    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function twoSectionsSavedRightAfterEachOtherAreBothSaved(AcceptanceTester $I): void
    {
        $I->wantTo('Save my profile and my notification settings before the first save is answered');

        $I->amOnPage('/users/editOwn');
        $I->waitForElementVisible('#phone', 60);
        // The second save waits for the first one, which gives the page a new form token.
        $I->executeJS(<<<'JS'
            window.__softReloadMarker = 'kept';
            window.__saves = 0;
            document.addEventListener('lt:ui:page.refreshed', () => { window.__saves++; });
            const phone = document.getElementById('phone');
            const notifications = document.querySelector('#notifications form [name="notifications"]');
            window.__notifications = !notifications.checked;
            phone.value = '555 9876';
            notifications.checked = window.__notifications;
            phone.form.requestSubmit(phone.form.querySelector('[type=submit]'));
            notifications.form.requestSubmit(notifications.form.querySelector('[type=submit]'));
            JS);
        $I->waitForJS('return window.__saves === 2;', 60);
        Assert::assertSame('kept', $I->executeJS('return window.__softReloadMarker || "reloaded";'));

        $saved = $I->executeJS('return window.__notifications;');
        $I->amOnPage('/users/editOwn');
        $I->waitForElementVisible('#phone', 60);
        Assert::assertSame('555 9876', $I->executeJS('return document.getElementById("phone").value;'));
        Assert::assertSame($saved, $I->executeJS('return document.querySelector("#notifications form [name=notifications]").checked;'));
    }

    private function openTicketModal(AcceptanceTester $I): void
    {
        $I->executeJS('location.hash = "#/tickets/showTicket/'.$this->ticketId.'";');
        $I->waitForElementVisible('.nyroModalCont', 60);
        $I->wait(1);
    }
}
