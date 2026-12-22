<?php

namespace Unit\app\Domain\Tickets\Templates;

use Unit\TestCase;

/**
 * The edit form carries the ticket snapshot timestamp it was opened from, so
 * updateTicket() can reject a stale tab instead of overwriting newer work (#4320).
 */
class TicketDetailsConcurrencyTest extends TestCase
{
    public function test_the_edit_form_posts_the_snapshot_it_was_loaded_from(): void
    {
        $template = (string) file_get_contents(APP_ROOT.'/app/Domain/Tickets/Templates/submodules/ticketDetails.blade.php');

        $this->assertStringContainsString(
            '<input type="hidden" value="{{ ! empty($ticket->modified) ? $ticket->modified : $ticket->date }}" name="expectedModified" autocomplete="off" readonly/>',
            $template
        );
    }

    public function test_the_modal_shows_save_notifications(): void
    {
        $template = (string) file_get_contents(APP_ROOT.'/app/Domain/Tickets/Templates/showTicketModal.blade.php');

        $this->assertStringContainsString('{!! $tpl->displayNotification() !!}', $template);
    }
}
