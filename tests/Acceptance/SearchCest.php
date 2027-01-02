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
 * Uses the starter project the install creates for the first user ("My Project"). That project
 * starts empty, so the to-do searches add their own to-do first.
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
        $this->addSearchableTodo($I);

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
            // Login lands on the dashboard before the timer row is seeded; force a reload so
            // the header is rendered with the running timer even when the URL did not change.
            $I->reloadPage();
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
    public function compactHeaderSearchReservesToggleInTightSpace(AcceptanceTester $I): void
    {
        $I->wantTo('Keep the compact header search usable when header space is very tight');

        $userId = (int) $I->grabFromDatabase('zp_user', 'id', ['username' => 'test@leantime.io']);
        $ticketId = (int) $I->grabFromDatabase('zp_tickets', 'id', []);
        $I->haveInDatabase('zp_punch_clock', [
            'id' => $ticketId,
            'userId' => $userId,
            'punchIn' => time() - 5,
        ]);

        $I->resizeWindow(1280, 900);
        $I->amOnPage('/dashboard/home');
        // Login lands on the dashboard before the timer row is seeded; force a reload so
        // the header is rendered with the running timer even when the URL did not change.
        $I->reloadPage();
        $I->waitForElementVisible('#timerHeadMenu a', 30);
        $I->waitForElementVisible('#globalSearch', 30);
        $I->waitForJS('return document.readyState === "complete" && document.querySelector("#globalSearch").style.width !== "";', 30);

        // A long timer label is representative of translations and ticket names that leave
        // little or no physical room between the work-mode links and the right icon list.
        $layout = $I->executeJS(<<<'JS'
            var timerLink = document.querySelector('#timerHeadMenu a');
            timerLink.style.width = '600px';
            timerLink.style.minWidth = '600px';

            var modesElement = document.querySelector('.headmenu.work-modes');
            var timer = document.querySelector('#timerHeadMenu').getBoundingClientRect();
            var modes = modesElement.getBoundingClientRect();
            var naturalGap = timer.left - modes.right;

            window.dispatchEvent(new Event('resize'));

            var searchElement = document.querySelector('#globalSearch');
            var search = searchElement.getBoundingClientRect();
            modes = modesElement.getBoundingClientRect();
            var toggle = document.querySelector('#globalSearch .globalSearch__toggle');
            return {
                naturalGap: naturalGap,
                overlap: search.left < modes.right && search.right > modes.left,
                compact: searchElement.classList.contains('globalSearch--compact'),
                searchWidth: search.width,
                toggleVisible: !!(toggle && toggle.offsetWidth > 0 && toggle.offsetHeight > 0),
                toggleWidth: toggle ? toggle.getBoundingClientRect().width : 0,
                searchLeft: search.left,
                modesRight: modes.right
            };
        JS);

        Assert::assertLessThanOrEqual(
            32.0,
            (float) $layout['naturalGap'],
            'The test did not create tight header space: '.json_encode($layout)
        );
        Assert::assertFalse(
            (bool) $layout['overlap'],
            'Search overlaps the work-mode links in tight header space: '.json_encode($layout)
        );
        Assert::assertTrue(
            (bool) $layout['compact'] && (bool) $layout['toggleVisible'],
            'Compact search is unavailable in tight header space: '.json_encode($layout)
        );
        Assert::assertGreaterThanOrEqual(
            39.5,
            (float) $layout['searchWidth'],
            'Compact search was not given a usable width: '.json_encode($layout)
        );
        Assert::assertGreaterThanOrEqual(
            39.5,
            (float) $layout['toggleWidth'],
            'Compact search toggle collapsed in tight header space: '.json_encode($layout)
        );

        // Even when other header items still leave less than the compact width after both
        // reclamation steps, the fixed-size toggle must not collapse.
        $floorLayout = $I->executeJS(<<<'JS'
            var searchElement = document.querySelector('#globalSearch');
            var rightList = searchElement.parentElement;
            var spacer = document.createElement('li');
            spacer.style.width = '1000px';
            spacer.style.height = '50px';
            spacer.style.display = 'block';
            rightList.insertBefore(spacer, rightList.firstElementChild);

            window.dispatchEvent(new Event('resize'));

            var headerInner = document.querySelector('.headerinner');
            var headerRect = headerInner.getBoundingClientRect();
            var rightEdge = headerRect.right - 16;
            Array.prototype.forEach.call(rightList.children, function (item) {
                if (item === searchElement) {
                    return;
                }
                var rect = item.getBoundingClientRect();
                if (rect.width > 0 && rect.left < rightEdge) {
                    rightEdge = rect.left;
                }
            });
            var modesRight = document.querySelector('.headmenu.work-modes').getBoundingClientRect().right;
            var search = searchElement.getBoundingClientRect();
            var toggle = document.querySelector('#globalSearch .globalSearch__toggle');
            return {
                reclaimedWidth: Math.min(300, Math.floor(rightEdge - modesRight - 32)),
                searchWidth: search.width,
                toggleVisible: !!(toggle && toggle.offsetWidth > 0 && toggle.offsetHeight > 0),
                toggleWidth: toggle ? toggle.getBoundingClientRect().width : 0,
                compactTimer: headerInner.classList.contains('headerinner--compact-timer'),
                compactWorkModes: headerInner.classList.contains('headerinner--compact-work-modes')
            };
        JS);

        Assert::assertLessThan(
            40.0,
            (float) $floorLayout['reclaimedWidth'],
            'The test did not exhaust the header reclamation fallback: '.json_encode($floorLayout)
        );
        Assert::assertTrue(
            (bool) $floorLayout['compactTimer'] && (bool) $floorLayout['compactWorkModes'],
            'The test did not exercise both header reclamation steps: '.json_encode($floorLayout)
        );
        Assert::assertTrue(
            (bool) $floorLayout['toggleVisible'],
            'Compact search toggle is unavailable after header reclamation: '.json_encode($floorLayout)
        );
        Assert::assertGreaterThanOrEqual(
            39.5,
            (float) $floorLayout['searchWidth'],
            'Compact search collapsed below its fixed width: '.json_encode($floorLayout)
        );
        Assert::assertGreaterThanOrEqual(
            39.5,
            (float) $floorLayout['toggleWidth'],
            'Compact search toggle collapsed below its fixed width: '.json_encode($floorLayout)
        );

        $I->resizeWindow(2560, 1440);
    }

    #[Group('search')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function resultsPageLoadsEveryPanel(AcceptanceTester $I): void
    {
        $I->wantTo('Open the full results page and see per-type panels load');
        $this->addSearchableTodo($I);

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

    #[Group('search', 'ticket')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function boardSearchIgnoresCapitalLetters(AcceptanceTester $I): void
    {
        $I->wantTo('Search the to-do board without typing the capital letters of the title or tag');

        $userId = $I->grabFromDatabase('zp_user', 'id', ['username' => 'test@leantime.io']);
        $ticketId = (int) $I->haveInDatabase('zp_tickets', [
            'headline' => 'Call Families on the Waitlist',
            'type' => 'task',
            'tags' => 'Reading,Phone',
            'projectId' => $I->grabFromDatabase('zp_projects', 'id', []),
            'userId' => $userId,
            'editorId' => $userId,
            'status' => 3,
            'date' => '2026-10-01 00:00:00',
        ]);

        foreach (['Call Families', 'call families', 'WAITLIST', 'phone'] as $term) {
            $I->amOnPage('/tickets/showKanban?term='.urlencode($term));
            $I->waitForElementVisible('#ticket_'.$ticketId, 30);
        }

        $I->amOnPage('/tickets/showKanban?term=nothing-has-this-name');
        $I->waitForElement('.kanbanBoard', 30);
        $I->dontSeeElement('#ticket_'.$ticketId);
    }

    private function addSearchableTodo(AcceptanceTester $I): void
    {
        $projectId = $I->grabFromDatabase('zp_projects', 'id', ['name' => 'My Project']);
        $userId = $I->grabFromDatabase('zp_user', 'id', ['username' => 'test@leantime.io']);
        $I->haveInDatabase('zp_tickets', [
            'headline' => 'Getting Started search test',
            'type' => 'task',
            'projectId' => $projectId,
            'userId' => $userId,
            'editorId' => $userId,
            'status' => 3,
            'date' => '2026-10-01 00:00:00',
        ]);
    }
}
