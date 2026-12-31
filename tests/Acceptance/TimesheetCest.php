<?php

namespace Acceptance;

use Codeception\Attribute\Depends;
use Codeception\Attribute\Group;
use Tests\Support\AcceptanceTester;
use Tests\Support\Page\Acceptance\Login;

class TimesheetCest
{
    public function _before(AcceptanceTester $I, Login $loginPage): void
    {
        $loginPage->login('test@leantime.io', 'Test123456!');
    }

    /**
     * Create timesheet on my page.
     */
    #[Group('timesheet')]
    #[Depends('Acceptance\TicketsCest:createTicket')]
    public function createMyTimesheet(AcceptanceTester $I): void
    {
        $I->wantTo('Add hours to tickets on my timesheet');

        $I->amOnPage('/timesheets/showMy');
        // Select project.
        // Enhanced selects: the native <select> is hidden, .ss-main is the visible control and the
        // open list (.ss-content) is mounted on <body>, opening below or above the control.
        $openOption = '.ss-content.ss-open-below .ss-option:not(.ss-hide), .ss-content.ss-open-above .ss-option:not(.ss-hide)';
        $I->waitForElementNotVisible('.project-select', 120);
        $I->clickWithRetry('#projectSelect .ss-main');
        $I->waitForElementVisible($openOption, 120);
        $I->clickWithRetry($openOption);

        // Select ticket.
        $I->waitForElementNotVisible('.ticket-select', 120);
        $I->clickWithRetry('#ticketSelect .ss-main');
        $I->waitForElementVisible($openOption, 120);
        $I->clickWithRetry($openOption);

        // Select type.
        $I->waitForElementVisible('.kind-select', 120);
        $I->selectOption('.kind-select', 'General, billable');

        // Set hours in active
        $I->fillField('//*[contains(@class, "rowday1")]//input[@class="hourCell"]', 1);
        $I->fillField('//*[contains(@class, "rowday2")]//input[@class="hourCell"]', 2);
        $I->clickWithRetry('.saveTimesheetBtn');
        $I->waitForElement('.growl', 60);

        $I->seeInField('//*[contains(@class, "rowday1")]//input[@class="hourCell"]', '1');
        $I->seeInField('//*[contains(@class, "rowday2")]//input[@class="hourCell"]', '2');

        $I->wait(3);

        $I->seeInSource('<td id="finalSum">3</td>');
        $I->seeInDatabase('zp_timesheets', [
            'id' => 1,
            'hours' => 1,
            'kind' => 'GENERAL_BILLABLE',
        ]);
        $I->seeInDatabase('zp_timesheets', [
            'id' => 2,
            'hours' => 2,
            'kind' => 'GENERAL_BILLABLE',
        ]);
    }

    #[Group('timesheet')]
    #[Depends('createMyTimesheet')]
    public function checkForEmptyTimesheet(AcceptanceTester $I): void
    {
        $I->wantTo('I do not what to see empty ("zero") time registrations');

        $I->amOnPage('/timesheets/showMy');

        // Do not what to see empty time regs.
        $I->dontSeeInDatabase('zp_timesheets', [
            'hours' => 0,
        ]);
    }

    #[Group('timesheet')]
    #[Depends('createMyTimesheet')]
    public function notShiftingTimesheet(AcceptanceTester $I): void
    {
        $I->wantTo('Try registering time on the same ticket on another day. Should not remove existing registrations.');

        $I->amOnPage('/timesheets/showMy');

        // Since we assume "Create Timesheet was created we just add values to day 3 and 4.

        // Set hours.
        $I->fillField('//*[contains(@class, "rowday3")]//input[@class="hourCell"]', 1);
        $I->fillField('//*[contains(@class, "rowday4")]//input[@class="hourCell"]', 2);
        $I->clickWithRetry('.saveTimesheetBtn');
        $I->waitForElement('.growl', 60);

        $I->wait(10);

        $I->seeInField('//*[contains(@class, "rowday1")]//input[@class="hourCell"]', '1');
        $I->seeInField('//*[contains(@class, "rowday2")]//input[@class="hourCell"]', '2');
        $I->seeInField('//*[contains(@class, "rowday3")]//input[@class="hourCell"]', '1');
        $I->seeInField('//*[contains(@class, "rowday4")]//input[@class="hourCell"]', '2');

        $I->seeInSource('<td id="finalSum">6</td>');

    }

    #[Group('timesheet')]
    #[Depends('createMyTimesheet')]
    public function sameTicketTimesheet(AcceptanceTester $I): void
    {
        $I->wantTo('Test timesheet updated with data one same ticket');

        $I->amOnPage('/timesheets/showMy');

        // Set hours in active
        $I->fillField('//*[contains(@class, "rowday1")]//input[@class="hourCell"]', 1);
        $I->fillField('//*[contains(@class, "rowday2")]//input[@class="hourCell"]', 2);
        $I->clickWithRetry('.saveTimesheetBtn');
        $I->waitForElement('.growl', 60);

        $I->seeInSource('<td id="finalSum">6</td>');
    }

    /**
     * Save the timesheet once more to ensure number do not change.
     *
     * If the cell IDs are not correct, this will break the registrations.
     */
    #[Group('timesheet')]
    #[Depends('createMyTimesheet')]
    public function saveOnceMoreTimezone(AcceptanceTester $I): void
    {
        $I->wantTo('Save the timesheet once more to ensure number do not change');

        $I->amOnPage('/timesheets/showMy');
        $I->clickWithRetry('.saveTimesheetBtn');
        $I->waitForElement('.growl', 120);
        $I->seeInSource('Timesheet saved successfully');

        // An page reload will trigger an "resend submission popup".
        $I->amOnPage('/timesheets/showMy');

        $I->waitForElementVisible('//*[contains(@class, "rowday1")]//input[@class="hourCell"]');
        $I->seeInField('//*[contains(@class, "rowday1")]//input[@class="hourCell"]', '1');
        $I->seeInField('//*[contains(@class, "rowday2")]//input[@class="hourCell"]', '2');

        $I->seeInSource('<td id="finalSum">6</td>');
    }

    #[Group('timesheet')]
    #[Depends('createMyTimesheet')]
    public function changeTimezone(AcceptanceTester $I): void
    {
        $I->wantTo('Change timezone and see the correct timesheet');

        // The hours were entered on Monday and Tuesday of the current Los Angeles week. Copenhagen's
        // current week is a different one between Sunday ~23:00 UTC and Monday ~08:00 UTC (Monday in
        // Copenhagen, still Sunday in Los Angeles), so open the Copenhagen week that holds the first
        // entry instead of the current one. Los Angeles midnight is 08:00–10:00 in Copenhagen, so the
        // entry stays on the same weekday. (#4086)
        $firstEntryWorkDate = $I->grabEntryFromDatabase('zp_timesheets', ['id' => 1])['workDate'];
        $entryWeekStartInCopenhagen = (new \DateTimeImmutable($firstEntryWorkDate, new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone('Europe/Copenhagen'))
            ->modify('monday this week')
            ->format('m/d/Y'); // The test user's date format (en-US).

        $this->changeUsersTimeZone($I, 'Europe/Copenhagen');

        // Switch back even when an assertion fails, so editTimesheet and deleteTimesheet
        // don't run in Copenhagen's week.
        try {
            $this->openTimesheetWeek($I, $entryWeekStartInCopenhagen);

            $I->seeInField('//*[contains(@class, "rowday1")]//input[@class="hourCell"]', '1');
            $I->seeInField('//*[contains(@class, "rowday2")]//input[@class="hourCell"]', '2');

            $I->seeInSource('<td id="finalSum">6</td>');
        } finally {
            $this->changeUsersTimeZone($I);
        }
    }

    #[Group('timesheet')]
    #[Depends('createMyTimesheet')]
    public function editTimesheet(AcceptanceTester $I): void
    {
        $I->wantTo('Edit timesheet');

        $I->amOnPage('/timesheets/showMyList');
        $I->waitForElementVisible('#allTimesheetsTable');
        $I->see('#1 - Edit');

        $I->clickWithRetry('#editTimesheet-1');
        $I->waitForElementVisible('#hours');
        $I->fillField('#hours', 2);
        $I->clickWithRetry('.stdformbutton input[type=submit]');
        $I->waitForElement('.growl', 120);

        $I->seeInDatabase('zp_timesheets', [
            'id' => '1',
            'hours' => 2,
        ]);

        // Close modal.
        // The dialog header (actions.modal-header) brings its own close X.
        $I->waitForElementVisible('.lt-modal-close');
        $I->clickWithRetry('.lt-modal-close');

        // Check that data have been updated.
        $I->wait(5);
        $I->waitForElementVisible('#allTimesheetsTable');
        $I->see('2', '//*//tr[@class="odd"]//td', '2');
        $I->see('2', '//*//tr[@class="odd"]//td', '-2');
    }

    #[Group('timesheet')]
    #[Depends('createMyTimesheet', 'editTimesheet')]
    public function logTimeOnTicketTimesheet(AcceptanceTester $I): void
    {
        $I->wantTo('Open ticket and add time');

        // Look the to-do up by headline: its id depends on what earlier tests created.
        $ticketId = $I->grabFromDatabase('zp_tickets', 'id', ['headline' => 'Test Ticket']);
        $I->amOnPage('/#/tickets/showTicket/'.$ticketId);
        // Select the Time Tracking tab by its link, not by jQuery UI's generated #ui-id-N:
        // those numbers shift whenever another jQuery UI widget is created first.
        $I->waitForElementVisible('.ticketTabs a[href="#timesheet"]');
        $I->clickWithRetry('.ticketTabs a[href="#timesheet"]');
        $I->waitForElementVisible('#hours');
        $I->fillField('#hours', 4);

        $I->clickWithRetry('.formModal input[type=submit][name=saveTimes]');
        $I->wait(1);

        // Go and see if the total is correct.
        $I->amOnPage('/timesheets/showMy');
        $I->waitForElementVisible('#finalSum');
        $I->seeInSource('<td id="finalSum">11</td>');
    }

    #[Group('timesheet')]
    #[Depends('createMyTimesheet', 'editTimesheet', 'logTimeOnTicketTimesheet')]
    public function showAllTimesheet(AcceptanceTester $I): void
    {
        $I->wantTo('Show all timesheet list');
        $I->amOnPage('/timesheets/showAll');

        $I->waitForElementVisible('#allTimesheetsTable');
        $I->see('2', '//*//tr[@class="odd"]//td', '2');
        $I->see('2', '//*//tr[@class="odd"]//td', '-2');
    }

    #[Group('timesheet')]
    #[Depends('createMyTimesheet')]
    public function showAllSaveWithHiddenColumn(AcceptanceTester $I): void
    {
        $I->wantTo('Mark a timesheet as invoiced with the Description column hidden');
        $I->amOnPage('/timesheets/showAll');
        // The wrapper exists once DataTables has set the table up.
        $I->waitForElementVisible('#allTimesheetsTable_wrapper');

        // What the Columns menu does (12 = Description). DataTables keeps the choice for the next visit (stateSave).
        $I->executeJS('jQuery("#allTimesheetsTable").DataTable().column(12).visible(false);');

        $id = null;
        try {
            $I->amOnPage('/timesheets/showAll');
            $I->waitForElementVisible('#allTimesheetsTable_wrapper');
            $I->dontSee('Description', '#allTimesheetsTable thead');

            $id = $I->grabValueFrom('#allTimesheetsTable input.invoicedEmpl');
            $I->checkOption('#allTimesheetsTable input.invoicedEmpl[value="'.$id.'"]');
            $I->clickWithRetry('#form input[name=saveInvoice]');
            // Save is a full form post. The table wrapper is still on the old page while the post runs,
            // so wait for the reloaded page, where the invoiced entry shows its date instead of a checkbox.
            $I->waitForElementNotVisible('#allTimesheetsTable input.invoicedEmpl[value="'.$id.'"]', 30);
            $I->waitForElementVisible('#allTimesheetsTable_wrapper');
            $I->seeInDatabase('zp_timesheets', ['id' => $id, 'invoicedEmpl' => 1]);
        } finally {
            // Drop the saved table state, so the next tests see all columns; works without a table too.
            $I->executeJS('Object.keys(localStorage).filter(k => k.startsWith("DataTables_allTimesheetsTable_")).forEach(k => localStorage.removeItem(k));');
            // showAllEditsTimesheet marks the entries itself.
            if ($id !== null) {
                $I->updateInDatabase('zp_timesheets', ['invoicedEmpl' => null, 'invoicedEmplDate' => null], ['id' => $id]);
            }
        }
    }

    #[Group('timesheet')]
    #[Depends('createMyTimesheet')]
    public function showAllEditsTimesheet(AcceptanceTester $I): void
    {
        $I->wantTo('Show all timesheet list');
        $I->amOnPage('/timesheets/showAll');
        $I->waitForElementVisible('#allTimesheetsTable');

        // Maker paid
        $I->checkOption('//*//input[@id="checkAllPaid"]');
        $I->clickWithRetry('#form input[name=saveInvoice]');
        $I->waitForElementVisible('#allTimesheetsTable_wrapper');
        $I->wait(2);
        $I->cantSeeElement('//*//input[@class="paid"]');

        // Make Invoiced
        $I->checkOption('//*/input[@id="checkAllEmpl"]');
        $I->clickWithRetry('#form input[name=saveInvoice]');
        $I->waitForElementVisible('#allTimesheetsTable_wrapper');
        $I->wait(2);
        $I->cantSeeElement('//*//input[@class="invoicedEmpl"]');

        // Make MGR Approval
        $I->checkOption('//*//input[@id="checkAllComp"]');
        $I->clickWithRetry('#form input[name=saveInvoice]');
        $I->waitForElementVisible('#allTimesheetsTable_wrapper');
        $I->wait(2);
        $I->cantSeeElement('//*//input[@class="invoicedComp"]');
    }

    #[Group('timesheet')]
    #[Depends('createMyTimesheet')]
    public function deleteTimesheet(AcceptanceTester $I): void
    {
        $I->wantTo('Delete timesheet');

        $I->amOnPage('/timesheets/showMyList');
        $I->waitForElementVisible('#allTimesheetsTable');
        $I->see('#1 - Edit');

        $I->clickWithRetry('#editTimesheet-1');
        // Delete lives in the dialog header's ⋮ menu.
        $I->waitForElementVisible('.lt-modal-header .ticketDropDown');
        $I->clickWithRetry('.lt-modal-header .ticketDropDown');
        $I->waitForElementVisible('.lt-modal-header .delete');
        $I->clickWithRetry('.lt-modal-header .delete');

        $I->wait(5);
        $I->see('Should the timesheet really be deleted?');

        $I->clickWithRetry('.nyroModalLink input[type=submit]');

        $I->waitForElementVisible('#allTimesheetsTable');
        $I->wait(5);
        $I->cantSee('#1 - Edit');
    }

    /**
     * Open the weekly timesheet for the week that starts on the given date.
     *
     * Uses the week range form, the same request the previous/next week arrows send.
     *
     * @param  AcceptanceTester  $I  The AcceptanceTester object representing the test runner.
     * @param  string  $weekStart  The Monday of the week, in the user's date format.
     */
    private function openTimesheetWeek(AcceptanceTester $I, string $weekStart): void
    {
        $I->amOnPage('/timesheets/showMy');
        $I->waitForElementVisible('#startDate');
        // The marker only lives on the current page: once it's gone, the requested week has loaded.
        $I->executeJS(
            'window.__ltTimesheetWeekPending = true; jQuery("#startDate").val(arguments[0]); jQuery("#timesheetList").submit();',
            [$weekStart]
        );
        $I->waitForJS('return window.__ltTimesheetWeekPending === undefined && document.readyState === "complete";', 60);
        $I->waitForElementVisible('//*[contains(@class, "rowday1")]//input[@class="hourCell"]');
        $I->seeInField('#startDate', $weekStart);
    }

    /**
     * Change the timezone for the logged-in user.
     *
     * @param  AcceptanceTester  $I  The AcceptanceTester object representing the test runner.
     * @param  string  $timezone  The timezone to be set. Defaults to 'America/Los_Angeles'.
     */
    private function changeUsersTimeZone(AcceptanceTester $I, string $timezone = 'America/Los_Angeles'): void
    {
        $I->amOnPage('/users/editOwn#settings');
        $I->waitForElementVisible('#timezone');
        $I->selectOption('#timezone', $timezone);
        $I->waitForElementClickable('#saveSettings');
        $I->clickWithRetry('#saveSettings', 90);
        $I->waitForText($timezone, 20);
        $I->wait(5);

    }
}
