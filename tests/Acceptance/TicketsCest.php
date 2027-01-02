<?php

namespace Acceptance;

use Codeception\Attribute\Depends;
use Codeception\Attribute\Group;
use PHPUnit\Framework\Assert;
use Tests\Support\AcceptanceTester;
use Tests\Support\Page\Acceptance\Login;

class TicketsCest
{
    public function _before(AcceptanceTester $I, Login $loginPage): void
    {
        $loginPage->login('test@leantime.io', 'Test123456!');
    }

    #[Group('timesheet', 'ticket')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function createTicket(AcceptanceTester $I): void
    {
        $I->wantTo('Create a ticket');

        $I->amOnPage('/tickets/showKanban#/tickets/newTicket');
        $I->waitForElementVisible('.main-title-input', 120);
        $I->fillField(['class' => 'main-title-input'], 'Test Ticket');

        // Tags (forms.tags): "+ Tags" shows the field and opens it. Type a new tag, Enter adds it.
        $I->clickWithRetry('.nyroModalCont [data-todo-add="tags"]');
        $I->waitForElementVisible('.ss-content.ss-open-below .ss-search input, .ss-content.ss-open-above .ss-search input', 15);
        $I->fillField('.ss-content.ss-open-below .ss-search input, .ss-content.ss-open-above .ss-search input', 'test-tag');
        $I->wait(1);
        $I->pressKey('.ss-content.ss-open-below .ss-search input, .ss-content.ss-open-above .ss-search input', \Facebook\WebDriver\WebDriverKeys::ENTER);
        $I->wait(1);
        $I->waitForElementClickable('[data-tiptap-editor] .ProseMirror', 120);
        $I->wait(2);
        $I->clickWithRetry('[data-tiptap-editor] .ProseMirror');
        $I->type('Test Description');
        $I->waitForElementClickable('.saveTicketBtn', 120);
        $I->clickWithRetry('.saveTicketBtn');
        $I->waitForElement('.growl', 120);
        // Match by headline, not a hardcoded auto-increment id: the id depends on how many
        // tickets earlier Cests created, so any change in suite composition (e.g. BearerApiCest
        // creating a ticket) would shift it. Headline keeps this order-independent.
        $I->seeInDatabase('zp_tickets', [
            'headline' => 'Test Ticket',
            'description like' => '%<p>Test Description</p>%',
            'tags' => 'test-tag',
        ]);
    }

    #[Group('ticket')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function reminderMenuOnFirstKanbanColumnIsClickable(AcceptanceTester $I): void
    {
        $I->wantTo('Pick a reminder from a card in the first Kanban column');

        $projectId = $I->grabFromDatabase('zp_projects', 'id', []);
        $userId = $I->grabFromDatabase('zp_user', 'id', ['username' => 'test@leantime.io']);
        $ticketId = (int) $I->haveInDatabase('zp_tickets', [
            'headline' => 'First column reminder test',
            'type' => 'task',
            'projectId' => $projectId,
            'userId' => $userId,
            'editorId' => $userId,
            'status' => 3,
            'date' => '2026-10-01 00:00:00',
            'dateToFinish' => '2027-01-15 00:00:00',
        ]);

        $I->resizeWindow(1280, 800);
        $I->amOnPage('/tickets/showKanban');
        $I->waitForElementVisible('#ticket_'.$ticketId.' .ticketDropDown', 60);
        $I->click('#ticket_'.$ticketId.' .ticketDropDown');
        $I->waitForElementVisible('#ticket_'.$ticketId.' .lt-reminder-top', 30);

        // Drilling into the choices is not the blocked click: scripted clicks save successfully
        // even when the rendered choices sit under the left sidebar. The hit test below checks
        // what a real click near the choice's left edge would hit.
        $I->executeJS('document.querySelector(\'#ticket_'.$ticketId.' .lt-reminder-top\').click();');
        $I->waitForElementVisible('#ticket_'.$ticketId.' .lt-reminder-panel:not([hidden]) [role="radio"]', 30);

        $hitTest = $I->executeJS(<<<'JS'
            var ticket = document.querySelector('.kanbanBoard .ticketBox .lt-reminder-panel:not([hidden])')
                ? document.querySelector('.kanbanBoard .ticketBox .lt-reminder-panel:not([hidden])').closest('.ticketBox')
                : null;
            var choice = ticket && ticket.querySelector('.lt-reminder-panel:not([hidden]) [role="radio"]');
            if (!choice) {
                return { hitInside: false, reason: 'no visible reminder choice' };
            }
            var rect = choice.getBoundingClientRect();
            var hit = document.elementFromPoint(rect.left + 8, rect.top + rect.height / 2);
            var menu = choice.closest('.dropdown-menu');
            var sidebar = document.querySelector('.leftpanel');
            return {
                hitInside: hit === choice || choice.contains(hit),
                hit: hit ? hit.tagName + '.' + hit.className : 'none',
                choice: { left: rect.left, right: rect.right, top: rect.top, bottom: rect.bottom },
                menu: menu ? { left: menu.getBoundingClientRect().left, right: menu.getBoundingClientRect().right } : null,
                sidebar: sidebar ? { left: sidebar.getBoundingClientRect().left, right: sidebar.getBoundingClientRect().right } : null
            };
        JS);

        Assert::assertTrue($hitTest['hitInside'], 'The reminder choice is covered by another element: '.json_encode($hitTest));

        $clampTest = $I->executeJS(<<<'JS'
            var wrapper = document.createElement('div');
            wrapper.className = 'dropdown open';
            wrapper.setAttribute('data-lt-dropdown-float', '');
            var toggle = document.createElement('a');
            toggle.setAttribute('data-toggle', 'dropdown');
            toggle.style.cssText = 'position:fixed;left:300px;top:20px;width:20px;height:20px;';
            var menu = document.createElement('ul');
            menu.className = 'dropdown-menu';
            menu.style.width = '1100px';
            wrapper.appendChild(toggle);
            wrapper.appendChild(menu);
            document.body.appendChild(wrapper);
            leantime.menus.place(wrapper);
            var rect = menu.getBoundingClientRect();
            var result = { left: rect.left, right: rect.right, viewport: window.innerWidth };
            wrapper.remove();
            return result;
        JS);

        Assert::assertLessThanOrEqual($clampTest['viewport'], $clampTest['right'], 'A wide menu is clipped by the viewport: '.json_encode($clampTest));

        $I->resizeWindow(375, 800);
        $narrowClampTest = $I->executeJS(<<<'JS'
            var wrapper = document.createElement('div');
            wrapper.className = 'dropdown open';
            wrapper.setAttribute('data-lt-dropdown-float', '');
            var toggle = document.createElement('a');
            toggle.setAttribute('data-toggle', 'dropdown');
            toggle.style.cssText = 'position:fixed;left:300px;top:20px;width:20px;height:20px;';
            var menu = document.createElement('ul');
            menu.className = 'dropdown-menu';
            menu.style.width = '400px';
            wrapper.appendChild(toggle);
            wrapper.appendChild(menu);
            document.body.appendChild(wrapper);
            leantime.menus.place(wrapper);
            var rect = menu.getBoundingClientRect();
            var result = { left: rect.left, right: rect.right, viewport: window.innerWidth };
            wrapper.remove();
            return result;
        JS);

        Assert::assertGreaterThanOrEqual(0, $narrowClampTest['left'], 'A menu wider than the viewport is hidden at its left edge: '.json_encode($narrowClampTest));
    }

    #[Group('ticket')]
    #[Depends('createTicket')]
    public function editTicket(AcceptanceTester $I): void
    {
        $I->wantTo('Edit a ticket');

        // Resolve the ticket created by createTicket() by headline rather than a hardcoded id,
        // so this is independent of how many tickets other Cests created.
        $ticketId = $I->grabFromDatabase('zp_tickets', 'id', ['headline' => 'Test Ticket']);

        $I->amOnPage('/tickets/showKanban#/tickets/showTicket/'.$ticketId);
        // Currently (and only in tests) the editor is not loaded when clicked on less the page is reloaded first.
        $I->reloadPage();
        $I->waitForElementVisible('.main-title-input', 120);
        $I->waitForElementClickable('[data-tiptap-editor] .ProseMirror', 120);
        $I->wait(2);
        $I->clickWithRetry('[data-tiptap-editor] .ProseMirror');
        $I->type('Test Description Edited');
        $I->waitForElementClickable('.saveTicketBtn', 120);
        $I->clickWithRetry('.saveTicketBtn');
        $I->waitForElement('.growl', 120);
        $I->wait(2);
        $I->seeInDatabase('zp_tickets', [
            'id' => $ticketId,
            'headline' => 'Test Ticket',
            'description like' => '%Test Description Edited%',
        ]);
    }

    #[Group('ticket')]
    #[Depends('editTicket')]
    public function anOpenToDoChangesOnlyOnSave(AcceptanceTester $I): void
    {
        $I->wantTo('Close a to-do without saving, then change it and save');

        $ticketId = $I->grabFromDatabase('zp_tickets', 'id', ['headline' => 'Test Ticket']);
        $date = '[data-todo-date="dateToFinish"] input[data-lt-datepicker]';
        $open = function () use ($I, $ticketId, $date): void {
            $I->amOnPage('/tickets/showKanban#/tickets/showTicket/'.$ticketId);
            $I->reloadPage();
            $I->waitForElementClickable($date, 120);
            $I->wait(2);
        };
        $change = fn () => $I->executeJS('document.querySelector("[data-todo-title]").value = "Changed title"; const date = document.querySelector(arguments[0]); date.value = "01/20/2027"; jQuery(date).trigger("change"); document.querySelector("[data-todo-date=dateToFinish] [data-todo-add-time]").click(); const time = document.querySelector("#dueTime"); time.value = "17:00"; jQuery(time).trigger("change"); document.querySelector(".nyroModalCont [data-lt-chip][data-field=priority]").closest(".dropdown, [data-lt-chip]").querySelector("a[data-value=\'1\']").click();', [$date]);

        $open();
        $change();
        $I->wait(2);
        $I->seeInDatabase('zp_tickets', ['id' => $ticketId, 'headline' => 'Test Ticket']);

        $open();
        $I->dontSeeInField('#dueTime', '17:00');
        $change();
        $I->click('.nyroModalCont .saveTicketBtn');
        $I->waitForJS('return document.querySelector("[data-todo-title-text]").textContent === "Changed title";', 30);
        $I->seeInDatabase('zp_tickets', ['id' => $ticketId, 'headline' => 'Changed title', 'priority' => 1]);

        $open();
        $I->seeInField('#dueTime', '17:00');

        // Other tests look this to-do up by its name.
        $I->updateInDatabase('zp_tickets', ['headline' => 'Test Ticket'], ['id' => $ticketId]);
    }
}
