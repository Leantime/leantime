<?php

namespace Unit\app\Domain\Comments\Tools;

use Laravel\Mcp\Request;
use Leantime\Domain\Comments\Services\Comments;
use Leantime\Domain\Comments\Tools\DeleteCommentTool;
use Leantime\Domain\Comments\Tools\EditCommentTool;
use Unit\TestCase;

/**
 * An assistant can correct or remove a comment it posted. Who may change which comment is the
 * service's rule (author, or comments.moderate in the comment's project); the tools map arguments,
 * ask for confirm: true before a delete, and say what happened.
 */
final class EditDeleteCommentToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_edit_sends_the_new_text_and_says_it_was_saved(): void
    {
        $sent = null;
        $comments = $this->make(Comments::class, [
            'editComment' => function ($values, $id) use (&$sent): bool {
                $sent = [$values, $id];

                return true;
            },
        ]);

        $result = (new EditCommentTool($comments))->handle(new Request(['id' => '41', 'text' => "Moved to Friday.\nSee the plan."]));

        $this->assertFalse($result->isError());
        $this->assertSame([['text' => "Moved to Friday.\nSee the plan."], 41], $sent);
        $this->assertStringContainsString('Comment #41 now has the new text.', (string) $result->content());
    }

    public function test_edit_refuses_empty_text_and_a_bad_id_before_the_service(): void
    {
        $comments = $this->make(Comments::class, ['editComment' => fn (): never => $this->fail('nothing reaches the service')]);
        $tool = new EditCommentTool($comments);

        $this->assertStringContainsString('The new comment text is empty', (string) $tool->handle(new Request(['id' => 41, 'text' => '  ']))->content());
        foreach ([0, -3, 'abc', 4.5, true] as $id) {
            $result = $tool->handle(new Request(['id' => $id, 'text' => 'x']));
            $this->assertTrue($result->isError());
            $this->assertStringContainsString('Give id', (string) $result->content());
        }
    }

    public function test_a_comment_the_person_cant_change_reads_like_a_missing_one(): void
    {
        $comments = $this->make(Comments::class, ['editComment' => fn (): false => false, 'deleteComment' => fn (): false => false]);

        foreach ([
            (new EditCommentTool($comments))->handle(new Request(['id' => 41, 'text' => 'x'])),
            (new DeleteCommentTool($comments))->handle(new Request(['id' => 41, 'confirm' => true])),
        ] as $result) {
            $this->assertTrue($result->isError());
            $this->assertStringContainsString("There is no comment #41, or you can't change it", (string) $result->content());
        }
    }

    public function test_delete_needs_confirm_true_and_says_replies_go_too(): void
    {
        $deleted = [];
        $comments = $this->make(Comments::class, [
            'deleteComment' => function ($id) use (&$deleted): bool {
                $deleted[] = $id;

                return true;
            },
        ]);
        $tool = new DeleteCommentTool($comments);

        foreach ([[], ['confirm' => false], ['confirm' => 'true'], ['confirm' => 1]] as $extra) {
            $result = $tool->handle(new Request(['id' => 41] + $extra));
            $this->assertTrue($result->isError());
            $this->assertStringContainsString('Nothing was deleted', (string) $result->content());
            $this->assertStringContainsString('every reply in its thread', (string) $result->content());
        }
        $this->assertSame([], $deleted);

        $result = $tool->handle(new Request(['id' => 41, 'confirm' => true]));
        $this->assertStringContainsString('Deleted comment #41 and the replies in its thread.', (string) $result->content());
        $this->assertSame([41], $deleted);
    }
}
