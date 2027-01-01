<?php

namespace Unit\app\Domain\Tickets\Services;

use Leantime\Domain\Notifications\Services\BulkNotifications;
use Leantime\Domain\Tickets\Exceptions\AssigneeCannotSeeProjectException;
use Leantime\Domain\Tickets\Services\Tickets;
use Unit\TestCase;

/**
 * Tickets::bulkAddTickets() adds several to-dos with one summary for the team, for every
 * caller: the MCP tool, JSON-RPC and anything in-process.
 */
final class BulkAddTicketsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_the_batch_is_held_so_the_team_gets_one_summary(): void
    {
        $held = [];
        $tickets = $this->make(Tickets::class, [
            'quickAddTicket' => function () use (&$held): int {
                $held[] = BulkNotifications::isHolding();

                return 7;
            },
        ]);

        $results = $tickets->bulkAddTickets([
            ['headline' => 'One', 'projectId' => 9],
            ['headline' => 'Two', 'projectId' => 9],
        ]);

        $this->assertSame([true, true], $held, 'each to-do is saved while notifications are held');
        $this->assertFalse(BulkNotifications::isHolding(), 'and only during this call');
        $this->assertSame([
            ['headline' => 'One', 'status' => 'success', 'id' => 7],
            ['headline' => 'Two', 'status' => 'success', 'id' => 7],
        ], $results);
    }

    public function test_a_batch_over_the_limit_is_refused_before_anything_is_added(): void
    {
        $added = 0;
        $tickets = $this->make(Tickets::class, [
            'quickAddTicket' => function () use (&$added): int {
                $added++;

                return 7;
            },
        ]);

        try {
            $tickets->bulkAddTickets(array_fill(0, Tickets::MAX_BULK_TICKETS + 1, ['headline' => 'One', 'projectId' => 9]));
            $this->fail('a batch over the limit is refused');
        } catch (\Leantime\Core\Exceptions\ValidationException $e) {
            $this->assertStringContainsString('smaller batches', $e->getMessage());
        }

        $this->assertSame(0, $added, 'nothing is added');
    }

    public function test_a_refusal_without_a_message_still_says_what_happened(): void
    {
        $tickets = $this->make(Tickets::class, ['quickAddTicket' => fn (): array => ['status' => 'error']]);

        $results = $tickets->bulkAddTickets([['headline' => 'One', 'projectId' => 9]]);

        $this->assertSame('Failed to create task', $results[0]['message']);
    }

    public function test_a_to_do_that_cant_be_added_is_reported_and_the_others_are_added(): void
    {
        $tickets = $this->make(Tickets::class, [
            'quickAddTicket' => fn ($params): array|int => match ($params['headline']) {
                '' => ['status' => 'error', 'message' => 'Headline Missing'],
                'Blocked' => throw new AssigneeCannotSeeProjectException(
                    field: 'editorId', userId: 64, userName: 'Marcel H', projectId: 124, projectName: 'Customer Service',
                    message: "Marcel H can't see the Customer Service project.",
                ),
                default => 42,
            },
        ]);

        $results = $tickets->bulkAddTickets([
            ['headline' => '', 'projectId' => 124],
            ['headline' => 'Blocked', 'projectId' => 124, 'editorId' => 64],
            ['headline' => 'Fine', 'projectId' => 124],
        ]);

        $this->assertSame(['headline' => '', 'status' => 'error', 'message' => 'Headline Missing'], $results[0]);
        $this->assertSame('error', $results[1]['status']);
        $this->assertSame("Marcel H can't see the Customer Service project.", $results[1]['message']);
        $this->assertSame(['userId' => 64, 'userName' => 'Marcel H', 'projectId' => 124, 'projectName' => 'Customer Service'], $results[1]['notOnTeam'], 'API callers learn who to add to which team');
        $this->assertSame(['headline' => 'Fine', 'status' => 'success', 'id' => 42], $results[2]);
    }

    public function test_a_to_do_without_a_project_is_refused_instead_of_going_to_the_open_project(): void
    {
        session(['currentProject' => 3]);
        $added = [];
        $tickets = $this->make(Tickets::class, [
            'quickAddTicket' => function ($params) use (&$added): int {
                $added[] = $params['headline'];

                return 42;
            },
        ]);

        $results = $tickets->bulkAddTickets([
            ['headline' => 'No project'],
            ['headline' => 'Null project', 'projectId' => null],
            ['headline' => 'Empty project', 'projectId' => ''],
            ['headline' => 'Project zero', 'projectId' => 0],
            ['headline' => 'Project name', 'projectId' => 'Website'],
            ['headline' => 'Project list', 'projectId' => [9]],
            ['headline' => 'True as project', 'projectId' => true],
            ['headline' => 'Number', 'projectId' => 9],
            ['headline' => 'Number as text', 'projectId' => '9'],
        ]);

        $this->assertSame(['Number', 'Number as text'], $added, 'only the to-dos that name a project are added');
        foreach (array_slice($results, 0, 7) as $result) {
            $this->assertSame('error', $result['status'], $result['headline']);
            $this->assertStringContainsString('projectId', $result['message'], 'and the caller learns what is missing');
        }
        $this->assertSame(['success', 'success'], array_column(array_slice($results, 7), 'status'));
    }

    public function test_a_malformed_to_do_doesnt_stop_the_others(): void
    {
        $tickets = $this->make(Tickets::class, [
            'quickAddTicket' => fn ($params): string|int => is_array($params['dateToFinish'] ?? null) || is_array($params['headline'])
                ? strip_tags($params['dateToFinish'] ?? $params['headline'])
                : 42,
        ]);

        $results = $tickets->bulkAddTickets([
            ['headline' => 'Bad date', 'projectId' => 9, 'dateToFinish' => []],
            ['headline' => 'Fine', 'projectId' => 9],
            'not a to-do',
            ['headline' => [], 'projectId' => 9],
            ['headline' => 'Also fine', 'projectId' => 9],
        ]);

        $this->assertSame(['headline' => 'Bad date', 'status' => 'error', 'message' => 'Failed to create task'], $results[0]);
        $this->assertSame(['headline' => 'Fine', 'status' => 'success', 'id' => 42], $results[1], 'the to-dos after it are still added');
        $this->assertSame('error', $results[2]['status']);
        $this->assertSame('', $results[3]['headline'], 'a list as headline is read as no headline');
        $this->assertSame(['headline' => 'Also fine', 'status' => 'success', 'id' => 42], $results[4], 'and the to-dos after it are still added');
    }

    public function test_a_failed_to_do_is_logged_without_its_text(): void
    {
        $logged = [];
        \Illuminate\Support\Facades\Log::shouldReceive('error')->andReturnUsing(function ($message) use (&$logged): void {
            $logged[] = (string) $message;
        });
        $tickets = $this->make(Tickets::class, [
            'quickAddTicket' => fn (): never => throw new \RuntimeException("insert into zp_tickets (headline) values ('Salary review for Ada')", 23000),
        ]);

        $tickets->bulkAddTickets([['headline' => 'Salary review for Ada', 'projectId' => 9]]);

        $this->assertCount(1, $logged);
        $this->assertStringContainsString('RuntimeException 23000', $logged[0], 'what failed is logged');
        $this->assertStringNotContainsString('Salary review', $logged[0], 'the to-do\'s text is not');
    }
}
