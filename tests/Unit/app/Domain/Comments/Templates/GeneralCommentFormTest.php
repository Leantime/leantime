<?php

namespace Unit\app\Domain\Comments\Templates;

use Illuminate\Contracts\Auth\Access\Gate;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\Template;
use Leantime\Domain\Comments\Enums\CommentKind;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Unit\TestCase;

/**
 * An item window that renders its comments inside its own <form> must not post the comment
 * fields with the item: the browser drops a <form> nested in another, so the comment fields
 * used to join the item form, and posting a comment saved the whole item too.
 *
 * The page is parsed with the HTML5 parser (as a browser does) and each comment field's
 * form owner is worked out the way the browser does it.
 */
final class GeneralCommentFormTest extends TestCase
{
    private const COMMENT_FIELDS = ['text', 'comment', 'father', 'edit-comment-helper'];

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(\Dom\HTMLDocument::class)) {
            $this->markTestSkipped('Needs PHP 8.4 (Dom\\HTMLDocument parses HTML the way browsers do).');
        }

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }
        if (! defined('CURRENT_URL')) {
            define('CURRENT_URL', 'http://localhost/tickets/showTicket/7');
        }

        session([
            'userdata.id' => 1,
            'userdata.modified' => '2026-01-01 00:00:00',
            'usersettings.timezone' => 'UTC',
            'usersettings.language' => 'en-US',
        ]);

        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('isManagedPermission')->willReturn(true);
        $permissions->method('currentUserCan')->willReturn(true);
        app()->instance(PermissionService::class, $permissions);
        app()->instance(Gate::class, app(Gate::class)->forUser((object) ['id' => 1]));

        $comments = $this->createMock(CommentRepository::class);
        $comments->method('getRepliesOf')->willReturn([]);
        app()->instance(CommentRepository::class, $comments);
    }

    private function template(): Template
    {
        $tpl = $this->createMock(Template::class);
        $tpl->method('escape')->willReturnCallback(fn (?string $value): string => htmlspecialchars((string) $value));
        $tpl->method('escapeMinimal')->willReturnCallback(fn (?string $value): string => (string) $value);

        return $tpl;
    }

    /**
     * The to-do window's shape: the comments inside the item form, the comment form after it.
     */
    private function itemWindow(bool $insideItemForm): \Dom\HTMLDocument
    {
        $comments = view('comments::submodules.generalComment', [
            'comments' => [[
                'id' => 3,
                'userId' => 1,
                'userModified' => '2026-01-01 00:00:00',
                'date' => '2026-01-02 10:00:00',
                'firstname' => 'Ada',
                'lastname' => 'Lovelace',
                'text' => '<p>First</p>',
                'status' => '',
            ]],
            'tpl' => $this->template(),
            'commentProjectId' => 4,
            'insideItemForm' => $insideItemForm,
        ])->render();

        $html = '<!DOCTYPE html><html><body><div id="window">'
            .'<form id="itemForm" class="formModal" method="post" action="/tickets/showTicket/7">'
            .'<input name="headline" value="Item"><input type="hidden" name="saveTicket" value="1">'
            .$comments
            .'<select name="milestoneid"><option value="1">M</option></select>'
            .'</form>'
            .($insideItemForm ? view('comments::submodules.commentForm')->render() : '')
            .'</div></body></html>';

        return \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
    }

    /** The form a control submits with, the way the browser decides it. */
    private function formOwner(\Dom\Element $control): ?\Dom\Element
    {
        if ($control->hasAttribute('form')) {
            $owner = $control->ownerDocument->getElementById($control->getAttribute('form'));

            return $owner !== null && $owner->localName === 'form' ? $owner : null;
        }

        return $control->closest('form');
    }

    /**
     * @return array<int, \Dom\Element>
     */
    private function controlsNamed(\Dom\HTMLDocument $doc, string $name): array
    {
        return iterator_to_array($doc->querySelectorAll('[name="'.$name.'"]'));
    }

    public function test_comment_fields_belong_to_the_comment_form_not_the_item_form(): void
    {
        $doc = $this->itemWindow(insideItemForm: true);
        $commentFormId = 'commentForm-'.md5(CURRENT_URL);

        foreach (self::COMMENT_FIELDS as $name) {
            $controls = $this->controlsNamed($doc, $name);
            $this->assertNotEmpty($controls, "No $name field rendered.");

            foreach ($controls as $control) {
                $owner = $this->formOwner($control);
                $this->assertInstanceOf(\Dom\Element::class, $owner, "The $name field has no form.");
                $this->assertSame($commentFormId, $owner->getAttribute('id'), "The $name field must post with the comment form.");
            }
        }
    }

    public function test_item_fields_stay_in_the_item_form(): void
    {
        $doc = $this->itemWindow(insideItemForm: true);

        foreach (['headline', 'saveTicket', 'milestoneid'] as $name) {
            $this->assertSame('itemForm', $this->formOwner($this->controlsNamed($doc, $name)[0])?->getAttribute('id'));
        }
    }

    public function test_comment_form_sits_outside_the_item_form_and_posts_like_before(): void
    {
        $doc = $this->itemWindow(insideItemForm: true);

        $commentForm = $doc->getElementById('commentForm-'.md5(CURRENT_URL));
        $this->assertInstanceOf(\Dom\Element::class, $commentForm);
        $this->assertNull($commentForm->parentElement->closest('form'), 'The comment form must not be inside another form.');
        $this->assertSame(CURRENT_URL, $commentForm->getAttribute('action'));
        $this->assertSame('post', $commentForm->getAttribute('method'));
        $this->assertStringContainsString('formModal', $commentForm->getAttribute('class'));
    }

    public function test_delete_comment_links_post_the_comment_form(): void
    {
        $doc = $this->itemWindow(insideItemForm: true);

        $links = iterator_to_array($doc->querySelectorAll('.deleteComment[data-post-field="delComment"]'));
        $this->assertNotEmpty($links);
        foreach ($links as $link) {
            $this->assertSame('commentForm-'.md5(CURRENT_URL), $link->getAttribute('data-post-form'));
        }
    }

    /**
     * commentsController.js replaces this section after a comment action and leaves the rest of the
     * window alone, so it must hold every comment field and nothing of the item.
     */
    public function test_the_section_refreshed_after_a_comment_holds_the_comments_only(): void
    {
        $doc = $this->itemWindow(insideItemForm: true);

        $sections = iterator_to_array($doc->querySelectorAll('[data-comments-section]'));
        $this->assertCount(1, $sections);
        $section = $sections[0];
        $this->assertSame('commentForm-'.md5(CURRENT_URL), $section->getAttribute('data-comments-section'));

        foreach (self::COMMENT_FIELDS as $name) {
            foreach ($this->controlsNamed($doc, $name) as $control) {
                $this->assertTrue($section->contains($control), "The $name field must be refreshed with the comments.");
            }
        }
        $this->assertCount(1, iterator_to_array($section->querySelectorAll('.commentContent')));

        foreach (['headline', 'saveTicket', 'milestoneid'] as $name) {
            $this->assertFalse($section->contains($this->controlsNamed($doc, $name)[0]), "$name belongs to the item.");
        }
        $this->assertSame(0, $section->querySelectorAll('script')->length, 'The section is inserted without running scripts.');
    }

    public function test_comments_on_their_own_keep_their_own_form(): void
    {
        $doc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.view('comments::submodules.generalComment', [
            'comments' => [],
            'tpl' => $this->template(),
            'commentProjectId' => 4,
        ])->render().'</body></html>', LIBXML_NOERROR);

        $commentForm = $doc->getElementById('commentForm-'.md5(CURRENT_URL));
        $this->assertInstanceOf(\Dom\Element::class, $commentForm);
        foreach (self::COMMENT_FIELDS as $name) {
            foreach ($this->controlsNamed($doc, $name) as $control) {
                $this->assertFalse($control->hasAttribute('form'));
                $this->assertSame($commentForm, $control->closest('form'));
            }
        }
        $this->assertInstanceOf(\Dom\Element::class, $commentForm->closest('[data-comments-section]'));
    }

    /** Questions are asked through the API: people see the label, but the comment box has nothing to ask one with. */
    public function test_a_question_has_a_label_but_no_field_in_the_comment_box(): void
    {
        $person = ['userId' => 1, 'userModified' => '2026-01-01 00:00:00', 'date' => '2026-01-02 10:00:00', 'firstname' => 'Ada', 'lastname' => 'Lovelace', 'text' => 'Text'];

        $doc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.view('comments::submodules.generalComment', [
            'comments' => [['id' => 3, 'status' => 'decision'] + $person, ['id' => 4, 'status' => 'question'] + $person, ['id' => 5, 'status' => 'answered'] + $person],
            'tpl' => $this->template(),
            'commentProjectId' => 4,
        ])->render().'</body></html>', LIBXML_NOERROR);

        $labels = array_map(
            fn (\Dom\Element $name): string => trim(preg_replace('/\s+/', ' ', $name->textContent)),
            iterator_to_array($doc->querySelectorAll('.commentContent .name')),
        );
        foreach ([CommentKind::Decision, CommentKind::Question, CommentKind::Answered] as $i => $kind) {
            $this->assertStringEndsWith(__($kind->labelKey()), $labels[$i]);
        }
        $this->assertSame([], $this->controlsNamed($doc, 'questionFor'));
    }

    /** A discussion of 30 comments read its replies 60 times, twice for each comment. */
    public function test_the_replies_of_a_discussion_are_read_once(): void
    {
        $person = ['userId' => 1, 'userModified' => '2026-01-01 00:00:00', 'date' => '2026-01-02 10:00:00', 'firstname' => 'Ada', 'lastname' => 'Lovelace', 'status' => ''];
        $repository = $this->createMock(CommentRepository::class);
        $repository->expects($this->never())->method('getReplies');
        $repository->expects($this->once())->method('getRepliesOf')->with([3, 4])
            ->willReturn([4 => [['id' => 5, 'text' => 'A reply to four'] + $person]]);
        app()->instance(CommentRepository::class, $repository);

        $doc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.view('comments::submodules.generalComment', [
            'comments' => [['id' => 3, 'text' => 'Three'] + $person, ['id' => 4, 'text' => 'Four'] + $person],
            'tpl' => $this->template(),
            'commentProjectId' => 4,
        ])->render().'</body></html>', LIBXML_NOERROR);

        $replies = array_map(fn ($element): string => trim($element->textContent), iterator_to_array($doc->querySelectorAll('.replies')));
        $this->assertCount(2, $replies);
        $this->assertSame('', $replies[0]);
        $this->assertStringContainsString('A reply to four', $replies[1]);

        // Each comment and reply asks for its own reactions, but only once it is near the screen.
        $reactions = iterator_to_array($doc->querySelectorAll('.comment-reactions'));
        $this->assertCount(3, $reactions);
        foreach ($reactions as $element) {
            $this->assertSame('intersect once', $element->getAttribute('hx-trigger'));
            $this->assertTrue($element->hasAttribute('data-lt-load-near'));
        }
    }
}
