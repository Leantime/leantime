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

    public function _before(AcceptanceTester $I, Login $loginPage): void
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
    public function startingAndStoppingATimerRunsWithoutAScriptError(AcceptanceTester $I): void
    {
        $I->wantTo('Start and stop the timer on a To-Do without a script error');

        $I->amOnPage('/tickets/showKanban');
        $timerButton = '#timer-button-container-'.$this->ticketId;
        $I->waitForElement($timerButton.' a[hx-patch*="start-timer"]', 60);
        $this->watchThePage($I);

        $I->executeJS('document.querySelector("'.$timerButton.' a[hx-patch*=start-timer]").click();');
        $I->waitForElement('#timerHeadMenu .punchOut', 30);
        $I->waitForElement($timerButton.' a[hx-patch*="stop-timer"]', 30);
        $I->wait(2);

        $I->executeJS('document.querySelector("'.$timerButton.' a[hx-patch*=stop-timer]").click();');
        $I->waitForJS('return document.querySelector("#timerHeadMenu .punchOut") === null;', 30);
        $I->waitForElement($timerButton.' a[hx-patch*="start-timer"]', 30);
        $I->wait(2);

        $this->assertNoScriptErrors($I);
        Assert::assertSame([], $this->requestsTo($I, 'stopwatch/get-status'), 'The answer redraws the header timer, so it does not ask for itself');
    }

    #[Group('ticket')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function aToDoAddedDuringARefreshIsShown(AcceptanceTester $I): void
    {
        $I->wantTo('Add a To-Do on My Work while the widget refreshes and see it in the list');

        $I->amOnPage('/dashboard/home');
        // The widget loads after the page; htmx connects its form a moment after it is shown.
        $I->waitForJS('var form = document.querySelector("#yourToDoContainer form[hx-post$=addTodo]"); return form !== null && Boolean((form["htmx-internal-data"] || {}).initHash);', 60);
        $this->watchThePage($I);

        $I->executeJS('
            // Two events in a row, as a due date change on a subtask sends them.
            htmx.trigger(document.body, "lt:tickets:ticket.updated");
            htmx.trigger(document.body, "lt:tickets:subtask.updated");
            var form = document.querySelector("#yourToDoContainer form[hx-post$=addTodo]");
            form.querySelector("[name=headline]").value = "Added during a refresh";
            form.querySelector("[name=projectId]").value = "'.$this->projectId.'";
            // A double click on Save.
            form.querySelector("[type=submit]").click();
            form.querySelector("[type=submit]").click();
        ');

        $I->waitForText('Added during a refresh', 30, '#yourToDoContainer');
        $I->wait(2);
        $I->seeNumRecords(1, 'zp_tickets', ['headline' => 'Added during a refresh']);
        $this->assertNoScriptErrors($I);
        Assert::assertCount(1, $this->requestsTo($I, 'addTodo'), 'A double click on Save sends the to-do once');
    }

    #[Group('ticket')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function twoQuickTicksInTheProjectChecklistBothStay(AcceptanceTester $I): void
    {
        $I->wantTo('Tick two steps of the project checklist in a row and see both ticked');

        // The checklist shows while the help guide is off (Company Settings).
        $this->switchHelpGuide($I, false);
        $I->amOnPage('/dashboard/show');
        $I->waitForElement('#progress_description', 60);
        $this->watchThePage($I);

        // The second click comes when the first answer starts to arrive: the first tick is saved, but
        // its request still runs. So the requests always overlap here, and the server is never asked
        // to save both at the same instant.
        $I->executeJS('
            window.__firstTick = "not sent";
            document.addEventListener("htmx:beforeSend", function (event) {
                if (event.target.id !== "progress_description") {
                    return;
                }
                var request = event.detail.xhr;
                window.__firstTick = "sent";
                request.addEventListener("load", function () { window.__firstTick = "finished"; });
                request.addEventListener("abort", function () { window.__firstTick = "stopped"; });
                request.addEventListener("readystatechange", function () {
                    if (request.readyState === XMLHttpRequest.HEADERS_RECEIVED) {
                        window.__checklistBefore = document.querySelector("#progressForm");
                        document.querySelector("#progress_defineTeam").click();
                    }
                });
            });
            document.querySelector("#progress_description").click();
        ');
        // The answer redraws the form, so from here on the ticks are the ones the server knows.
        $I->waitForJS('var form = document.querySelector("#progressForm"); return Boolean(window.__checklistBefore) && form !== null && form !== window.__checklistBefore;', 30);
        $I->wait(2);

        $I->seeCheckboxIsChecked('#progress_description');
        $I->seeCheckboxIsChecked('#progress_defineTeam');
        $this->assertNoScriptErrors($I);
        Assert::assertSame('stopped', $I->executeJS('return window.__firstTick;'), 'The second tick takes over from the first request');

        // With the guide on again its steps take the checklist's place.
        $this->switchHelpGuide($I, true);
        $I->amOnPage('/dashboard/show');
        $I->waitForElement('#projectDescription', 60);
        $I->dontSeeElementInDOM('#progressForm');
    }

    private function switchHelpGuide(AcceptanceTester $I, bool $on): void
    {
        $I->amOnPage('/setting/editCompanySettings');
        $I->waitForElement('#helpGuide', 60);
        $I->executeJS('var box = document.querySelector("#helpGuide"); if (box.checked !== '.($on ? 'true' : 'false').') { box.click(); } document.querySelector("#saveBtn").click();');
        $I->wait(3);
        $I->waitForElement('#helpGuide', 60);
        $I->seeInDatabase('zp_settings', ['key' => 'companysettings.helpGuide', 'value' => $on ? '1' : '0']);
    }

    private function watchThePage(AcceptanceTester $I): void
    {
        $I->executeJS('
            window.__requests = [];
            document.addEventListener("htmx:beforeSend", function (event) { window.__requests.push(event.detail.requestConfig.path); });
            window.__scriptErrors = [];
            window.addEventListener("error", function (event) { window.__scriptErrors.push(event.message); });
        ');
    }

    private function assertNoScriptErrors(AcceptanceTester $I): void
    {
        Assert::assertSame([], $I->executeJS('return window.__scriptErrors;'));
    }

    /**
     * The htmx requests to an address since watchThePage().
     *
     * @return array<int, string>
     */
    private function requestsTo(AcceptanceTester $I, string $address): array
    {
        return array_values(array_filter(
            $I->executeJS('return window.__requests;'),
            fn (string $path): bool => str_contains($path, $address)
        ));
    }
}
