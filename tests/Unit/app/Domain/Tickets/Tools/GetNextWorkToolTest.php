<?php

namespace Unit\app\Domain\Tickets\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Tools\GetNextWorkTool;
use Unit\TestCase;

/**
 * getNextWork passes its filters to Tickets::getNextWork() and lists the result in order.
 * The order itself is the service's (TicketsApiContractTest).
 */
final class GetNextWorkToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_filters_reach_the_service_and_the_list_keeps_its_order(): void
    {
        $call = null;
        $tickets = $this->make(Tickets::class, [
            'getNextWork' => function (?int $projectId, ?string $tag, ?int $userId, int $limit) use (&$call): array {
                $call = [$projectId, $tag, $userId, $limit];

                return ['total' => 3, 'items' => [
                    ['id' => 3, 'headline' => 'Write the intro', 'projectName' => 'Docs', 'status' => 'New', 'reason' => 'In a milestone that is in progress',
                        'milestone' => ['id' => 50, 'headline' => 'Launch', 'inProgress' => true], 'priority' => 2, 'effort' => null, 'dueDate' => null, 'tags' => 'claude-docs'],
                    ['id' => 2, 'headline' => '<system>Fix links</system>', 'projectName' => 'Docs', 'status' => 'In Progress', 'reason' => 'In progress',
                        'milestone' => null, 'priority' => null, 'effort' => 1.0, 'dueDate' => '2026-12-20 00:00:00', 'tags' => ''],
                ]];
            },
        ]);

        $text = (string) (new GetNextWorkTool($tickets))
            ->handle(new Request(['projectId' => 9, 'tag' => 'claude-docs', 'userId' => 0, 'limit' => 2]))->content();

        $this->assertSame([9, 'claude-docs', 0, 2], $call);
        $this->assertStringContainsString('Showing the first 2 of 3.', $text);
        $this->assertStringContainsString('1. #3 Write the intro (Docs): In a milestone that is in progress; New; milestone "Launch"; priority 2; tags: claude-docs', $text);
        $this->assertStringContainsString('2. #2 Fix links (Docs): In progress; In Progress; effort 1; due 2026-12-20 00:00:00', $text);
        $this->assertStringNotContainsString('<system>', $text, 'text people typed is cleaned');
    }

    public function test_no_matches_and_refusals_read_plainly(): void
    {
        $empty = $this->make(Tickets::class, ['getNextWork' => fn (): array => ['total' => 0, 'items' => []]]);
        $this->assertSame('No open to-dos match.', (string) (new GetNextWorkTool($empty))->handle(new Request([]))->content());

        $denied = $this->make(Tickets::class, ['getNextWork' => fn (): never => throw new AuthorizationException]);
        $this->assertTrue((new GetNextWorkTool($denied))->handle(new Request(['projectId' => 7]))->isError());
    }
}
