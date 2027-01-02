<?php

namespace Unit\app\Domain\Tickets\Controllers;

use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\UI\Template;
use Leantime\Domain\Tickets\Controllers\ShowList;
use Leantime\Domain\Tickets\Services\Tickets as TicketsService;
use Unit\TestCase;

/**
 * On a phone, the table page sends people to the list (showAll adds fromTable=1 and sets a
 * one-time handoff in the session). The list page then leaves the remembered to-do view alone,
 * so the menu still opens the table. Opening the list any other way, also from a saved link that
 * still has fromTable=1, remembers the list, as before.
 */
final class ShowListRemembersViewTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('CURRENT_URL')) {
            define('CURRENT_URL', 'http://localhost/tickets/showList');
        }

        $this->app->instance(TicketsService::class, $this->createMock(TicketsService::class));

        session([
            'lastTicketView' => 'table',
            'lastFilterdTicketTableView' => 'http://localhost/tickets/showAll?groupBy=priority',
            'lastFilterdTicketListView' => '',
        ]);
    }

    private function openList(string $uri): void
    {
        new ShowList(
            IncomingRequest::create($uri),
            $this->createMock(Template::class),
            $this->createMock(LanguageCore::class),
        );
    }

    public function test_list_opened_from_the_table_on_a_phone_keeps_the_table_remembered(): void
    {
        session(['ticketTableSentToList' => true]);

        $this->openList('/tickets/showList?groupBy=priority&fromTable=1');

        $this->assertSame('table', session('lastTicketView'));
        $this->assertSame('', session('lastFilterdTicketListView'));
        $this->assertSame('http://localhost/tickets/showAll?groupBy=priority', session('lastFilterdTicketTableView'));
        $this->assertFalse(session()->has('ticketTableSentToList'));
    }

    public function test_same_list_address_loaded_again_keeps_the_table_remembered(): void
    {
        session(['ticketTableSentToList' => true]);
        $this->openList('/tickets/showList?groupBy=priority&fromTable=1');

        // The page refreshing itself after a to-do is saved in its dialog: same address, no handoff.
        $this->openList('/tickets/showList?groupBy=priority&fromTable=1');

        $this->assertSame('table', session('lastTicketView'));
        $this->assertSame('', session('lastFilterdTicketListView'));
    }

    public function test_list_opened_directly_ends_the_table_handoff(): void
    {
        session(['ticketTableSentToList' => true]);
        $this->openList('/tickets/showList?groupBy=priority&fromTable=1');
        $this->openList('/tickets/showList?groupBy=priority');
        session(['lastTicketView' => 'table']);

        // Back on the earlier address (for example from a saved link): the list is remembered.
        $this->openList('/tickets/showList?groupBy=priority&fromTable=1');

        $this->assertSame('list', session('lastTicketView'));
    }

    public function test_saved_link_with_from_table_but_no_handoff_is_remembered(): void
    {
        $this->openList('/tickets/showList?groupBy=priority&fromTable=1');

        $this->assertSame('list', session('lastTicketView'));
        $this->assertSame(CURRENT_URL, session('lastFilterdTicketListView'));
    }

    public function test_list_opened_directly_is_remembered(): void
    {
        $this->openList('/tickets/showList?groupBy=priority');

        $this->assertSame('list', session('lastTicketView'));
        $this->assertSame(CURRENT_URL, session('lastFilterdTicketListView'));
    }
}
