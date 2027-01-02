<?php

namespace Acceptance;

use Codeception\Attribute\Depends;
use Codeception\Attribute\Group;
use Tests\Support\AcceptanceTester;
use Tests\Support\Page\Acceptance\Login;

/**
 * The import's Check step: one question at a time with "Skip for now", then "Ready to import"
 * with its previews, and the skipped to-do listed under "To finish" on Done.
 *
 * The file (tests/Support/Data/import-check.csv) has a person no one in Leantime is called
 * (Zed Nobody) and a status no project has (Waiting on legal).
 */
class ImportCheckCest
{
    public function _before(AcceptanceTester $I, Login $loginPage): void
    {
        $loginPage->login('test@leantime.io', 'Test123456!');
    }

    #[Group('import')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function askSkipAndImport(AcceptanceTester $I): void
    {
        $I->wantTo('Answer the import questions one at a time, skip one, and import');

        // File: the upload field is styled; WebDriver needs it visible to attach the file.
        $I->amOnPage('/csvImport/upload');
        $I->waitForElement('.file-upload-input input[type=file]', 60);
        $I->executeJS("document.querySelectorAll('.file-upload-input input[type=file]').forEach(el => { el.style.display = 'block'; el.style.opacity = 1; el.style.visibility = 'visible'; });");
        $I->attachFile('.file-upload-input input[type=file]', 'import-check.csv');
        $I->waitForElement('#leantimeEntities', 60);
        $I->selectOption('#leantimeEntities', 'tickets');
        $I->click('.lt-form-actions button[type=submit]');

        // Match: Leantime matches the columns; the rows go into the first project.
        $I->waitForElement('a[href*="suggest=1"]', 60);
        $I->click('a[href*="suggest=1"]');
        $I->waitForElement('#import-fields-form', 60);
        $I->click('#importProjectId + .ss-main');
        $I->waitForElementVisible('.ss-content.ss-open-below .ss-option:not(.ss-disabled), .ss-content.ss-open-above .ss-option:not(.ss-disabled)', 15);
        $I->click('.ss-content.ss-open-below .ss-option:not(.ss-disabled):not(.ss-selected), .ss-content.ss-open-above .ss-option:not(.ss-disabled):not(.ss-selected)');
        $I->click('#import-fields-form .lt-form-actions button[type=submit]');

        // Question 1: the person. Skip it. (The eyebrow is shown in capitals, so it's checked in the source.)
        $I->waitForText('Who is “Zed Nobody” in Leantime?', 60);
        $I->seeInSource('Question 1 of');
        $I->see('No one in Leantime has this name.');
        $this->clickAndWaitForNextPage($I, 'button[form="import-skip"]');

        // Then the statuses the project doesn't have (how many depends on its statuses): answer each.
        for ($screen = 0; $screen < 3 && count($I->grabMultiple('#import-question')) > 0; $screen++) {
            $I->seeInSource('Waiting on legal');
            $I->executeJS("document.querySelectorAll('#import-question select').forEach(s => { s.value = [...s.options].find(o => o.value).value; });");
            $this->clickAndWaitForNextPage($I, '#import-question .lt-form-actions .btn-primary');
        }

        // Ready: a line opens on how it will look.
        $I->waitForText('Ready to import 2 rows', 60);
        $I->click('.lt-import-ready details > summary');
        $I->see('In Leantime it will look like this:');
        $I->see('1 value skipped for now');

        // Import: the skipped to-do waits under "To finish".
        $I->click('.lt-import-inline-form button[type=submit]');
        $I->waitForText('To finish', 60);
        $I->see('Import check: Receipts by email', '.lt-list');
        $I->see('Person to check');

        $I->seeInDatabase('zp_tickets', ['headline' => 'Import check: Payment form']);
        $I->seeInDatabase('zp_tickets', ['headline' => 'Import check: Receipts by email']);
    }

    /**
     * Clicks a button that posts the page, then waits for the next page to finish loading, so
     * the next step doesn't read the page that is going away.
     */
    private function clickAndWaitForNextPage(AcceptanceTester $I, string $button): void
    {
        $I->executeJS("document.body.dataset.ltLeaving = '1';");
        $I->click($button);
        $I->waitForJS("return document.readyState === 'complete' && document.body !== null && document.body.dataset.ltLeaving === undefined;", 60);
    }
}
