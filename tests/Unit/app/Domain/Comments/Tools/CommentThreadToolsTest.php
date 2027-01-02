<?php

namespace Unit\app\Domain\Comments\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Comments\Services\Comments;
use Leantime\Domain\Comments\Tools\AddCommentTool;
use Leantime\Domain\Comments\Tools\GetCommentsTool;
use Unit\TestCase;

/**
 * An assistant reads a whole discussion, replies included, and can answer in a thread. The
 * service decides where a reply may go; the tools only map arguments and format the result.
 */
final class CommentThreadToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private function comment(int $id, int $parent, string $text, string $date): array
    {
        return [
            'id' => $id, 'commentParent' => $parent, 'text' => $text, 'date' => $date,
            'userId' => 1, 'firstname' => 'Ana', 'lastname' => 'B', 'status' => '',
        ];
    }

    public function test_get_comments_lists_each_reply_under_the_comment_it_answers(): void
    {
        $asked = null;
        $comments = $this->make(Comments::class, [
            'getComments' => function ($module, $entityId, $order, $parent) use (&$asked): array {
                $asked = $parent;

                return [
                    $this->comment(12, 10, 'Second answer', '2026-12-09 11:00:00'),
                    $this->comment(11, 10, 'First answer', '2026-12-09 10:30:00'),
                    $this->comment(10, 0, 'Can we ship Friday?', '2026-12-09 10:00:00'),
                    $this->comment(9, 0, 'Kickoff notes', '2026-12-08 09:00:00'),
                ];
            },
        ]);

        $text = (string) (new GetCommentsTool($comments))
            ->handle(new Request(['module' => 'ticket', 'entityId' => 5]))->content();

        $this->assertSame(-1, $asked, 'replies are read in the same call');
        $this->assertStringContainsString('### Replies to comment #10', $text);
        $this->assertLessThan(strpos($text, 'Second answer'), strpos($text, 'First answer'), 'replies run oldest first');
        $this->assertLessThan(strpos($text, 'Kickoff notes'), strpos($text, 'Second answer'), 'replies sit under their comment');
        $this->assertStringNotContainsString('Replies to comment #9', $text);
    }

    public function test_replies_to_a_deleted_comment_also_run_oldest_first(): void
    {
        $comments = $this->make(Comments::class, [
            'getComments' => fn (): array => [
                $this->comment(22, 20, 'Later reply', '2026-12-09 12:00:00'),
                $this->comment(21, 20, 'Earlier reply', '2026-12-09 11:00:00'),
                $this->comment(9, 0, 'Kickoff notes', '2026-12-08 09:00:00'),
            ],
        ]);

        $text = (string) (new GetCommentsTool($comments))
            ->handle(new Request(['module' => 'ticket', 'entityId' => 5]))->content();

        $this->assertStringContainsString('### Replies to deleted comment #20', $text);
        $this->assertLessThan(strpos($text, 'Later reply'), strpos($text, 'Earlier reply'));
    }

    public function test_add_comment_replies_in_a_thread_and_returns_the_new_id(): void
    {
        $sent = null;
        $comments = $this->make(Comments::class, [
            'addComment' => function ($values) use (&$sent): int {
                $sent = $values;

                return 321;
            },
        ]);

        $result = (new AddCommentTool($comments))
            ->handle(new Request(['module' => 'ticket', 'entityId' => 5, 'text' => 'Yes, Friday works.', 'parentId' => 10]));

        $this->assertFalse($result->isError());
        $this->assertSame(10, $sent['father']);
        $this->assertSame('Comment #321 is a reply in the thread of comment #10 on ticket #5.', (string) $result->content());

        $result = (new AddCommentTool($comments))
            ->handle(new Request(['module' => 'ticket', 'entityId' => 5, 'text' => 'New topic']));
        $this->assertSame(0, $sent['father']);
        $this->assertSame('Comment #321 is added to ticket #5.', (string) $result->content());

        (new AddCommentTool($comments))
            ->handle(new Request(['module' => 'ticket', 'entityId' => 5, 'text' => 'Hi', 'parentId' => 'abc']));
        $this->assertSame('abc', $sent['father'], 'the service, not the tool, decides an id that is not a number');
    }

    public function test_add_comment_asks_a_person_a_question(): void
    {
        $sent = null;
        $comments = $this->make(Comments::class, [
            'addComment' => function ($values) use (&$sent) {
                $sent = $values;

                return 321;
            },
        ]);
        $ask = fn (array $more): string => (string) (new AddCommentTool($comments))
            ->handle(new Request(['module' => 'ticket', 'entityId' => 5, 'text' => 'Which room?', ...$more]))->content();

        $this->assertSame('Comment #321 is added to ticket #5, as a question for user #7.', $ask(['questionFor' => 7]));
        $this->assertSame(7, $sent['questionFor']);
        $this->assertSame('', $sent['status'], 'the service sets the label');

        $ask(['questionFor' => 'Sam']);
        $this->assertSame('Sam', $sent['questionFor'], 'the service, not the tool, decides who can be asked');

        $this->assertSame('Comment #321 is added to ticket #5.', $ask([]));
        $this->assertNull($sent['questionFor'], 'a plain comment asks nobody');
    }

    public function test_a_person_who_cant_be_asked_is_a_tool_error(): void
    {
        $message = 'questionFor must be the id of another active person who can comment in this project.';
        $comments = $this->make(Comments::class, [
            'addComment' => function () use ($message): void {
                throw new ValidationException(['questionFor' => [$message]], $message);
            },
        ]);

        $result = (new AddCommentTool($comments))
            ->handle(new Request(['module' => 'ticket', 'entityId' => 5, 'text' => 'Which room?', 'questionFor' => 99]));

        $this->assertTrue($result->isError());
        $this->assertSame($message, (string) $result->content());
    }

    public function test_a_reply_the_service_refuses_is_a_tool_error(): void
    {
        $comments = $this->make(Comments::class, [
            'addComment' => function (): never {
                throw new ValidationException(['father' => ['x']], "Comment #50 isn't a comment on this ticket, so the reply can't be added to its thread.");
            },
        ]);

        $result = (new AddCommentTool($comments))
            ->handle(new Request(['module' => 'ticket', 'entityId' => 5, 'text' => 'Hi', 'parentId' => 50]));

        $this->assertTrue($result->isError());
        $this->assertStringContainsString("isn't a comment on this ticket", (string) $result->content());
    }
}
