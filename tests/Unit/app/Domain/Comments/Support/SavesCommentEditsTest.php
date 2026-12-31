<?php

declare(strict_types=1);

namespace Unit\app\Domain\Comments\Support;

use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Comments\Services\Comments as CommentService;
use Leantime\Domain\Comments\Support\SavesCommentEdits;
use Unit\TestCase;

/**
 * The comment form posts new comments, replies and edits to the same address. An edit changes the
 * comment it names, and never falls through to adding one.
 */
final class SavesCommentEditsTest extends TestCase
{
    /** @var list<array{0: string, 1: int}> */
    private array $edits = [];

    /** @var list<array{0: string, 1: string}> */
    private array $notifications = [];

    /**
     * Posts to a page that uses the trait.
     *
     * @param  array<string, mixed>  $post
     * @param  bool  $allowed  What the service answers: may this person edit the comment?
     */
    private function save(array $post, bool $allowed = true): bool
    {
        $this->edits = [];
        $this->notifications = [];

        $service = $this->createMock(CommentService::class);
        $service->method('editComment')->willReturnCallback(function (array $values, int $id) use ($allowed): bool {
            $this->edits[] = [$values['text'], $id];

            return $allowed;
        });
        app()->instance(CommentService::class, $service);

        $tpl = $this->createMock(Template::class);
        $tpl->method('setNotification')->willReturnCallback(function (string $message, string $type): void {
            $this->notifications[] = [$message, $type];
        });
        $language = $this->createMock(Language::class);
        $language->method('__')->willReturnArgument(0);

        $page = new class($tpl, $language)
        {
            use SavesCommentEdits;

            public function __construct(protected Template $tpl, protected Language $language) {}

            /** @param array<string, mixed> $post */
            public function save(array $post): bool
            {
                return $this->saveCommentEdit($post);
            }
        };

        return $page->save($post);
    }

    public function test_an_edit_changes_the_comment_it_names(): void
    {
        // As the form posts it: the first comment of the thread is the "father", also for an edit.
        $this->assertTrue($this->save(['comment' => '1', 'text' => '<p>Friday</p>', 'father' => '12', 'edit-comment-helper' => '14']));
        $this->assertSame([['<p>Friday</p>', 14]], $this->edits);
        $this->assertSame([['notifications.comment_edited_success', 'success']], $this->notifications);
    }

    public function test_a_refused_edit_says_so_and_still_counts_as_an_edit(): void
    {
        $this->assertTrue($this->save(['comment' => '1', 'text' => '<p>Friday</p>', 'father' => '12', 'edit-comment-helper' => '14'], false));
        $this->assertSame([['notifications.comment_edit_error', 'error']], $this->notifications);
    }

    public function test_an_edit_without_text_keeps_the_comment(): void
    {
        $this->assertTrue($this->save(['comment' => '1', 'text' => '', 'edit-comment-helper' => '14']));
        $this->assertSame([], $this->edits);
        $this->assertSame([['notifications.comment_edit_error', 'error']], $this->notifications);
    }

    /**
     * @dataProvider postsThatAreNoEdit
     *
     * @param  array<string, mixed>  $post
     */
    public function test_other_posts_are_left_to_the_page(array $post): void
    {
        $this->assertFalse($this->save($post));
        $this->assertSame([], $this->edits);
        $this->assertSame([], $this->notifications);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function postsThatAreNoEdit(): array
    {
        return [
            'a new comment' => [['comment' => '1', 'text' => '<p>Hi</p>', 'father' => '0', 'edit-comment-helper' => '']],
            'a reply' => [['comment' => '1', 'text' => '<p>Hi</p>', 'father' => '12', 'edit-comment-helper' => '']],
            'a form without the field' => [['comment' => '1', 'text' => '<p>Hi</p>', 'father' => '0']],
            'the item itself, saved while a comment is open for editing' => [['title' => 'Menus', 'text' => '<p>Hi</p>', 'edit-comment-helper' => '14']],
        ];
    }
}
