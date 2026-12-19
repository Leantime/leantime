<?php

namespace Acceptance;

use Codeception\Attribute\Depends;
use Codeception\Attribute\Group;
use PHPUnit\Framework\Assert;
use Tests\Support\AcceptanceTester;
use Tests\Support\Page\Acceptance\Login;

/**
 * Global search: the header bar's quick results and the full results page.
 *
 * Relies on the onboarding data the install creates for the first user ("My Project" with
 * its "Getting Started" to-dos), so nothing has to be seeded here.
 */
class SearchCest
{
    public function _before(AcceptanceTester $I, Login $loginPage): void
    {
        $loginPage->login('test@leantime.io', 'Test123456!');
    }

    #[Group('search')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function quickSearchShowsGroupedHits(AcceptanceTester $I): void
    {
        $I->wantTo('Type in the header search and see grouped quick results');

        $I->amOnPage('/dashboard/home');
        $I->waitForElementVisible('#globalSearchInput', 30);

        $I->fillField('#globalSearchInput', 'Getting Started');
        $I->waitForElementVisible('#globalSearchResults .searchResult', 15);

        $I->see('Getting Started', '#globalSearchResults');
        $I->seeElement('#globalSearchResults .globalSearch__footer');
    }

    #[Group('search')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function headerSearchStaysClearOfWorkModesWhileTimerRuns(AcceptanceTester $I): void
    {
        $I->wantTo('Keep the header search clear of My Work and Company while a timer runs');

        $userId = (int) $I->grabFromDatabase('zp_user', 'id', ['username' => 'test@leantime.io']);
        $ticketId = (int) $I->grabFromDatabase('zp_tickets', 'id', []);
        $I->haveInDatabase('zp_punch_clock', [
            'id' => $ticketId,
            'userId' => $userId,
            'punchIn' => time() - 5,
        ]);

        foreach ([1280, 1440] as $width) {
            $I->resizeWindow($width, 900);
            $I->amOnPage('/dashboard/home');
            $I->waitForElementVisible('#timerHeadMenu a', 30);
            $I->waitForElementVisible('#globalSearch', 30);
            $I->waitForJS('return document.readyState === "complete" && document.querySelector("#globalSearch").style.width !== "";', 30);

            $layout = $I->executeJS(<<<'JS'
                var searchElement = document.querySelector('#globalSearch');
                var modesElement = document.querySelector('.headmenu.work-modes');
                var search = searchElement.getBoundingClientRect();
                var modes = modesElement.getBoundingClientRect();
                var input = document.querySelector('#globalSearchInput');
                var toggle = document.querySelector('#globalSearch .globalSearch__toggle');
                return {
                    overlap: search.left < modes.right && search.right > modes.left,
                    gap: search.left - modes.right,
                    searchWidth: search.width,
                    inputVisible: !!(input && input.offsetWidth > 0 && input.offsetHeight > 0),
                    toggleVisible: !!(toggle && toggle.offsetWidth > 0 && toggle.offsetHeight > 0),
                    searchLeft: search.left,
                    modesRight: modes.right
                };
            JS);

            Assert::assertFalse(
                (bool) $layout['overlap'],
                "Search overlaps the work-mode links at {$width}px: ".json_encode($layout)
            );
            Assert::assertTrue(
                (bool) $layout['inputVisible'] || (bool) $layout['toggleVisible'],
                "Search is unavailable at {$width}px: ".json_encode($layout)
            );

            if ((bool) $layout['toggleVisible']) {
                $I->click('#globalSearch .globalSearch__toggle');
                $I->waitForElementVisible('#globalSearchInput', 15);
                $I->pressKey('#globalSearchInput', \Facebook\WebDriver\WebDriverKeys::ESCAPE);
            }
        }

        $I->resizeWindow(2560, 1440);
    }

    #[Group('search')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function resultsPageLoadsEveryPanel(AcceptanceTester $I): void
    {
        $I->wantTo('Open the full results page and see per-type panels load');

        $I->amOnPage('/search/show?q=Getting+Started');
        $I->waitForElementVisible('.searchPage__panels', 30);
        $I->waitForElementVisible('#searchPanel-tickets', 30);
        $I->waitForElementVisible('.searchPage__panel .searchPage__list .searchResult', 30);

        $I->see('Getting Started', '.searchPage__panels');
        $I->dontSee('Whoops');
        $I->dontSee('Fatal error');
    }

    #[Group('search')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function resultsPageHonoursTypeFilter(AcceptanceTester $I): void
    {
        $I->wantTo('Restrict the results page to projects only');

        $I->amOnPage('/search/show?q=My+Project&types[]=projects');
        $I->waitForElementVisible('#searchPanel-projects', 30);
        $I->dontSeeElement('#searchPanel-tickets');

        $I->waitForElementVisible('.searchPage__panel .searchResult', 30);
        $I->see('My Project', '.searchPage__panels');
    }
}
