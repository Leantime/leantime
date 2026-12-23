<?php

namespace Acceptance;

use Codeception\Attribute\Depends;
use Codeception\Attribute\Group;
use PHPUnit\Framework\Assert;
use Tests\Support\AcceptanceTester;
use Tests\Support\Page\Acceptance\Login;

/**
 * Boxes that htmx replaces as a whole (the header timer, the to-do widget, the project checklist)
 * can have a second request running when they are replaced. The answer to that request then had no
 * place on the page: htmx failed with "Cannot read properties of null (reading 'querySelector')"
 * and what the person just did stayed invisible.
 */
class WidgetRefreshCest
{
    private int $projectId = 0;

    private int $ticketId = 0;

    public function _before(AcceptanceTester $I, Login $loginPage)
    {
        $loginPage->login('test@leantime.io', 'Test123456!');

        $this->projectId = (int) $I->grabFromDatabase('zp_projects', 'id', []);
        $userId = (int) $I->grabFromDatabase('zp_user', 'id', ['username' => 'test@leantime.io']);
        $this->ticketId = (int) $I->haveInDatabase('zp_tickets', [
            'headline' => 'Widget refresh test',
            'type' => 'task',
            'projectId' => $this->projectId,
            'userId' => $userId,
            'status' => 3,
            'date' => '2026-10-01 00:00:00',
        ]);

        $I->amOnPage('/projects/changeCurrentProject/'.$this->projectId);
    }

    #[Group('ticket')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function startingAndStoppingATimerRunsWithoutAScriptError(AcceptanceTester $I)
    {
        $I->wantTo('Start and stop the timer on a To-Do without a script error');

        $I->amOnPage('/tickets/showKanban');
        $I->waitForElement('#timerContainer-'.$this->ticketId.' a', 60);
        $this->collectScriptErrors($I);

        $I->executeJS('document.querySelector("#timerContainer-'.$this->ticketId.' a").click();');
        $I->waitForElement('#timerHeadMenu .punchOut', 30);
        $I->waitForElement('#timerContainer-'.$this->ticketId.' a[hx-patch*="stop-timer"]', 30);
        $I->wait(2);

        $I->executeJS('document.querySelector("#timerContainer-'.$this->ticketId.' a").click();');
        $I->waitForJS('return document.querySelector("#timerHeadMenu .punchOut") === null;', 30);
        $I->wait(2);

        $this->assertNoScriptErrors($I);
    }

    #[Group('ticket')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function aToDoAddedDuringARefreshIsShown(AcceptanceTester $I)
    {
        $I->wantTo('Add a To-Do on My Work while the widget refreshes and see it in the list');

        $I->amOnPage('/dashboard/home');
        $I->waitForElement('#yourToDoContainer form[hx-post$="addTodo"]', 60);
        $this->collectScriptErrors($I);

        $I->executeJS('
            htmx.trigger(document.body, "lt:tickets:ticket.updated");
            var form = document.querySelector("#yourToDoContainer form[hx-post$=addTodo]");
            form.querySelector("[name=headline]").value = "Added during a refresh";
            form.querySelector("[name=projectId]").value = "'.$this->projectId.'";
            form.querySelector("[type=submit]").click();
            form.querySelector("[type=submit]").click();
        ');

        $I->waitForText('Added during a refresh', 30, '#yourToDoContainer');
        $I->wait(2);
        $I->seeNumRecords(1, 'zp_tickets', ['headline' => 'Added during a refresh']);
        $this->assertNoScriptErrors($I);
    }

    #[Group('ticket')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function twoQuickTicksInTheProjectChecklistBothStay(AcceptanceTester $I)
    {
        $I->wantTo('Tick two steps of the project checklist in a row and see both ticked');

        $I->amOnPage('/dashboard/show');
        $I->waitForElement('#progress_description', 60);
        $this->collectScriptErrors($I);

        $I->executeJS('
            document.querySelector("#progress_description").click();
            document.querySelector("#progress_defineTeam").click();
        ');
        $I->wait(5);

        Assert::assertTrue($I->executeJS('return document.querySelector("#progress_description").checked;'));
        Assert::assertTrue($I->executeJS('return document.querySelector("#progress_defineTeam").checked;'));
        $this->assertNoScriptErrors($I);
    }

    private function collectScriptErrors(AcceptanceTester $I): void
    {
        $I->executeJS('
            window.__scriptErrors = [];
            window.addEventListener("error", function (event) { window.__scriptErrors.push(event.message); });
        ');
    }

    private function assertNoScriptErrors(AcceptanceTester $I): void
    {
        Assert::assertSame([], $I->executeJS('return window.__scriptErrors;'));
    }
}
