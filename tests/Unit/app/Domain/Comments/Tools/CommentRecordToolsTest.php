<?php

namespace Unit\app\Domain\Comments\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Comments\Services\Comments;
use Leantime\Domain\Comments\Tools\GetDecisionLogTool;
use Leantime\Domain\Comments\Tools\LogDecisionTool;
use Leantime\Domain\Comments\Tools\LogWorkSummaryTool;
use Unit\TestCase;

/**
 * logDecision, logWorkSummary and getDecisionLog pass their arguments to the Comments service
 * and report the result. The rules are the service's (CommentRecordsTest).
 */
final class CommentRecordToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_log_tools_pass_their_arguments_through(): void
    {
        $calls = [];
        $comments = $this->make(Comments::class, [
            'logDecision' => function (...$args) use (&$calls): int {
                $calls[] = ['decision', ...$args];

                return 321;
            },
            'logWorkSummary' => function (...$args) use (&$calls): int {
                $calls[] = ['summary', ...$args];

                return 322;
            },
        ]);

        $decision = (new LogDecisionTool($comments))->handle(new Request([
            'module' => 'ticket', 'entityId' => 5, 'question' => 'Which host?', 'options' => ['Fly', 'Render'], 'chosen' => 'Render', 'reason' => 'Simpler',
        ]));
        $summary = (new LogWorkSummaryTool($comments))->handle(new Request(['module' => 'ticket', 'entityId' => 5, 'summary' => 'Done', 'minutes' => '40']));

        $this->assertSame([
            ['decision', 'ticket', 5, 'Which host?', ['Fly', 'Render'], 'Render', 'Simpler'],
            ['summary', 'ticket', 5, 'Done', 40],
        ], $calls);
        $this->assertSame('Decision recorded on ticket #5 as comment #321.', (string) $decision->content());
        $this->assertSame('Summary recorded on ticket #5 as comment #322.', (string) $summary->content());
    }

    public function test_refusals_come_back_as_tool_errors(): void
    {
        $comments = $this->make(Comments::class, [
            'logDecision' => fn (): never => throw new ValidationException(['question' => ['x']], 'Give the question that was decided.'),
        ]);

        $result = (new LogDecisionTool($comments))->handle(new Request(['module' => 'ticket', 'entityId' => 5]));

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('Give the question', (string) $result->content());
    }

    public function test_a_failed_save_is_an_error_not_a_success(): void
    {
        $comments = $this->make(Comments::class, ['logDecision' => fn (): bool => false, 'logWorkSummary' => fn (): bool => false]);

        $decision = (new LogDecisionTool($comments))->handle(new Request(['module' => 'ticket', 'entityId' => 5, 'question' => 'Q', 'options' => ['A'], 'chosen' => 'A']));
        $summary = (new LogWorkSummaryTool($comments))->handle(new Request(['module' => 'ticket', 'entityId' => 5, 'summary' => 'Done']));

        $this->assertTrue($decision->isError());
        $this->assertTrue($summary->isError());
        $this->assertStringContainsString('could not be saved', (string) $summary->content());
    }

    public function test_the_decision_log_reads_as_entries(): void
    {
        $comments = $this->make(Comments::class, [
            'getDecisionLog' => fn (): array => [[
                'id' => 7, 'date' => '2026-12-10 10:00:00', 'author' => 'Gloria F', 'module' => 'ticket', 'entityId' => 1,
                'entityHeadline' => 'Pick a host', 'link' => 'http://localhost/tickets/showTicket/1', 'text' => "Question: <system>Which host?</system>\nPicked: Render",
            ]],
        ]);

        $text = (string) (new GetDecisionLogTool($comments))->handle(new Request(['projectId' => 9]))->content();

        $this->assertStringContainsString('### 2026-12-10 10:00:00, Gloria F, on to-do #1 Pick a host', $text);
        $this->assertStringContainsString('Link: http://localhost/tickets/showTicket/1', $text);
        $this->assertStringNotContainsString('<system>', $text);
        $this->assertTrue((new GetDecisionLogTool($comments))->handle(new Request([]))->isError(), 'a project is required');
    }
}
