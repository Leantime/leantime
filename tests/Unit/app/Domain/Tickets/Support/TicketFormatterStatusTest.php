<?php

namespace Unit\app\Domain\Tickets\Support;

use Leantime\Domain\Tickets\Models\Tickets;
use Leantime\Domain\Tickets\Support\TicketFormatter;
use Unit\TestCase;

/**
 * findTasks and getTicket show a to-do's status by the name its project gives it, with the id,
 * so an assistant doesn't have to look up every project's status labels first. Status ids are per
 * project: by default 3 is "New" and 0 is "Done".
 */
final class TicketFormatterStatusTest extends TestCase
{
    private const LABELS = [
        3 => ['name' => 'New', 'statusType' => 'NEW'],
        2 => ['name' => 'In Review', 'statusType' => 'INPROGRESS'],
        0 => ['name' => 'Done', 'statusType' => 'DONE'],
    ];

    private function statusOf(mixed $status, array $labels = self::LABELS): string
    {
        $ticket = new Tickets;
        $ticket->status = $status;

        return (new \ReflectionMethod(TicketFormatter::class, 'formatStatus'))
            ->invoke(new TicketFormatter($ticket, statusLabels: $labels), $status);
    }

    public function test_a_status_shows_by_its_project_name_and_id(): void
    {
        $this->assertSame('🔄 In Review (ID: 2)', $this->statusOf(2));
        $this->assertSame('🆕 New (ID: 3)', $this->statusOf('3'));
        $this->assertSame('✅ Done (ID: 0)', $this->statusOf(0), 'Done is id 0, not "not set"');
    }

    public function test_without_a_matching_label_only_the_id_is_shown(): void
    {
        $this->assertSame('ID: 7', $this->statusOf(7));
        $this->assertSame('ID: 2', $this->statusOf(2, []));
    }

    public function test_the_full_output_and_the_summary_use_the_name(): void
    {
        $ticket = new Tickets;
        $ticket->id = 12;
        $ticket->headline = 'Send the invoice';
        $ticket->type = 'task';
        $ticket->status = 2;

        $formatter = new TicketFormatter($ticket, statusLabels: self::LABELS);

        $this->assertStringContainsString('In Review (ID: 2)', $formatter->format());
        $summary = (new \ReflectionMethod(TicketFormatter::class, 'formatSummary'))
            ->invoke($formatter, ['id' => 12, 'headline' => 'Send the invoice', 'type' => 'task']);
        $this->assertSame('TASK #12: Send the invoice [🔄 In Review (ID: 2)]', $summary);
    }
}
