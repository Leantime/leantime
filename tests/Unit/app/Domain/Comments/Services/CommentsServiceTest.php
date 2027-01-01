<?php

namespace Unit\app\Domain\Comments\Services;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Language as LanguageCore;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Comments\Services\Comments;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Reactions\Services\Reactions as ReactionsService;
use Leantime\Domain\Tickets\Models\Tickets;
use Leantime\Domain\Wiki\Services\Wiki as WikiService;
use Unit\TestCase;

/**
 * Unit tests for the Comments service: reaction orchestration plus the project-scoped
 * authorization fences (comments are read/moderated against the host entity's REAL project).
 */
final class CommentsServiceTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** The session user used across the reaction tests. */
    private const SESSION_USER = 5;

    protected function setUp(): void
    {
        parent::setUp();
        session(['userdata.id' => self::SESSION_USER]);

        // Article comments ask the wiki service whether the article is visible; by default it is.
        $this->articlesAreVisible(true);
    }

    /**
     * Bind a wiki service that reports every article as visible (published or the user's own
     * draft) or hidden (another user's draft).
     */
    private function articlesAreVisible(bool $visible): void
    {
        $this->app->instance(WikiService::class, $this->make(WikiService::class, [
            'isArticleVisibleToCurrentUser' => fn (): bool => $visible,
        ]));
    }

    /**
     * Build the service. By default the comment repository resolves a real (ticket) comment in
     * project 9 and the permission engine allows everything; pass overrides to exercise denials.
     */
    private function makeService(
        ReactionsService $reactionsService,
        ?CommentRepository $repo = null,
        ?PermissionService $permissions = null,
        ?ProjectService $projects = null,
    ): Comments {
        $service = new Comments(
            $repo ?? $this->defaultRepo(),
            $projects ?? $this->make(ProjectService::class),
            $this->make(LanguageCore::class),
            $reactionsService,
        );
        $service->setPermissionService($permissions ?? $this->allowingPermissions());

        return $service;
    }

    private function defaultRepo(): CommentRepository
    {
        return $this->make(CommentRepository::class, [
            'getComment' => fn (): array => ['id' => 99, 'userId' => self::SESSION_USER, 'module' => 'ticket', 'moduleId' => 1],
            'resolveModuleProjectId' => fn (): int => 9,
        ]);
    }

    private function allowingPermissions(): PermissionService
    {
        return $this->make(PermissionService::class, [
            'authorize' => fn (): null => null,
            'currentUserCan' => fn (): bool => true,
        ]);
    }

    private function denyingPermissions(): PermissionService
    {
        return $this->make(PermissionService::class, [
            'authorize' => function (): never {
                throw new AuthorizationException;
            },
            'currentUserCan' => fn (): bool => false,
        ]);
    }

    private function noopReactions(): ReactionsService
    {
        return $this->make(ReactionsService::class, []);
    }

    // ---------------------------------------------------------------------
    // Reaction orchestration (existing behaviour, now session-pinned).
    // ---------------------------------------------------------------------

    /**
     * #3756: a comment on a canvas-family target (wiki article, idea, *canvasitem) was
     * permission-checked and then silently discarded, because only tickets and projects were
     * loaded as the host entity. It must now be written.
     */
    public function test_add_comment_writes_for_canvas_family_modules(): void
    {
        session(['userdata.id' => self::SESSION_USER, 'userdata.name' => 'Tester', 'currentProject' => 9]);

        foreach (['article', 'idea', 'leancanvasitem'] as $module) {
            $written = null;
            $repo = $this->make(CommentRepository::class, [
                'resolveModuleProjectId' => fn (): int => 9,
                'addComment' => function ($mapper, $writtenModule) use (&$written): string {
                    $written = [$writtenModule, $mapper['moduleId']];

                    return '501';
                },
            ]);

            $projects = $this->make(ProjectService::class, ['notifyProjectUsers' => fn (): null => null]);

            $result = $this->makeService($this->noopReactions(), $repo, null, $projects)->addComment(['text' => 'hello'], $module, 140);

            $this->assertSame(501, $result, "$module comment must be written, and its id returned");
            $this->assertSame([$module, 140], $written);
        }
    }

    /**
     * Plain text from JSON-RPC, MCP or the mobile app keeps its line breaks once stored as HTML;
     * a comment from the editor is stored as it came.
     */
    public function test_add_comment_keeps_line_breaks_of_plain_text(): void
    {
        session(['userdata.id' => self::SESSION_USER, 'userdata.name' => 'Tester', 'currentProject' => 9]);

        $written = [];
        $repo = $this->make(CommentRepository::class, [
            'resolveModuleProjectId' => fn (): int => 9,
            'addComment' => function ($mapper) use (&$written): string {
                $written[] = $mapper['text'];

                return '501';
            },
        ]);
        $service = $this->makeService($this->noopReactions(), $repo, null, $this->make(ProjectService::class, ['notifyProjectUsers' => fn (): null => null]));

        $service->addComment(['text' => "Blocked on:\n- the venue\n- the budget"], 'idea', 140);
        $service->addComment(['text' => '<p>From the <b>editor</b></p>'], 'idea', 140);

        $this->assertSame('<p>Blocked on:</p><ul><li>the venue</li><li>the budget</li></ul>', preg_replace('/>\s+</', '><', $written[0]));
        $this->assertSame('<p>From the <b>editor</b></p>', $written[1]);
    }

    /**
     * #3067 / #2164: over JSON-RPC the entity arrives as an array (or a string), and the ticket
     * notification path read ->type off it ("Attempt to read property on string/array"). The
     * real ticket must be loaded instead of trusting the caller-supplied shape.
     */
    public function test_add_comment_on_a_ticket_loads_the_ticket_when_the_entity_is_not_an_object(): void
    {
        session(['userdata.id' => self::SESSION_USER, 'userdata.name' => 'Tester', 'currentProject' => 9]);

        $ticket = new \Leantime\Domain\Tickets\Models\Tickets(['id' => 1, 'projectId' => 9, 'type' => 'task', 'headline' => 'H']);
        $this->app->instance(\Leantime\Domain\Tickets\Services\Tickets::class, $this->make(\Leantime\Domain\Tickets\Services\Tickets::class, [
            'getTicket' => fn (): Tickets => $ticket,
        ]));

        $repo = $this->make(CommentRepository::class, [
            'resolveModuleProjectId' => fn (): int => 9,
            'addComment' => fn (): string => '502',
        ]);
        $projects = $this->make(ProjectService::class, ['notifyProjectUsers' => fn (): null => null]);
        $service = $this->makeService($this->noopReactions(), $repo, null, $projects);

        $this->assertSame(502, $service->addComment(['text' => 'hi'], 'ticket', 1, ['id' => 1, 'type' => 'task']));
        $this->assertSame(502, $service->addComment(['text' => 'hi'], 'ticket', 1, 'a string'));
    }

    /**
     * The notification's entity names the host module so push can open a task comment's task.
     * Milestones are commented through the 'ticket' module too (Tickets::addMilestoneComment),
     * but the app has no task to open for them, so they are marked 'milestone' instead.
     *
     * @dataProvider ticketCommentHostProvider
     */
    public function test_add_comment_marks_the_host_module_on_the_notification(string $ticketType, string $expectedModule): void
    {
        session(['userdata.id' => self::SESSION_USER, 'userdata.name' => 'Tester', 'currentProject' => 9]);

        $notified = null;
        $repo = $this->make(CommentRepository::class, [
            'resolveModuleProjectId' => fn (): int => 9,
            'addComment' => fn (): string => '504',
        ]);
        $projects = $this->make(ProjectService::class, [
            'notifyProjectUsers' => function ($notification) use (&$notified): void {
                $notified = $notification;
            },
        ]);
        // addComment() loads the host itself (the caller-supplied entity is never trusted).
        $host = new \Leantime\Domain\Tickets\Models\Tickets(['id' => 31, 'projectId' => 9, 'type' => $ticketType, 'headline' => 'H']);
        $this->app->instance(\Leantime\Domain\Tickets\Services\Tickets::class, $this->make(\Leantime\Domain\Tickets\Services\Tickets::class, [
            'getTicket' => fn (): Tickets => $host,
        ]));

        $this->makeService($this->noopReactions(), $repo, null, $projects)->addComment(['text' => 'hi'], 'ticket', 31);

        $this->assertSame($expectedModule, $notified->entity['module']);
        $this->assertSame(31, $notified->entity['moduleId']);
    }

    /**
     * "My work" decides on the task's people, so a task comment names them apart from the
     * comment (whose own userId is the commenter). The entity push uses stays as it was.
     */
    public function test_add_comment_names_the_tasks_people_as_involved(): void
    {
        session(['userdata.id' => self::SESSION_USER, 'userdata.name' => 'Tester', 'currentProject' => 9]);

        $notified = null;
        $repo = $this->make(CommentRepository::class, [
            'resolveModuleProjectId' => fn (): int => 9,
            'addComment' => fn (): string => '505',
        ]);
        $projects = $this->make(ProjectService::class, [
            'notifyProjectUsers' => function ($notification) use (&$notified): void {
                $notified = $notification;
            },
        ]);
        $host = new \Leantime\Domain\Tickets\Models\Tickets(['id' => 31, 'projectId' => 9, 'type' => 'task', 'headline' => 'H', 'editorId' => '7', 'userId' => '8']);
        $host->collaborators = [7, 11, '12'];
        $this->app->instance(\Leantime\Domain\Tickets\Services\Tickets::class, $this->make(\Leantime\Domain\Tickets\Services\Tickets::class, [
            'getTicket' => fn (): Tickets => $host,
        ]));

        $this->makeService($this->noopReactions(), $repo, null, $projects)->addComment(['text' => 'hi'], 'ticket', 31);

        $this->assertSame([7, 8, 11, 12], $notified->involvedUserIds);
        $this->assertSame(self::SESSION_USER, $notified->entity['userId'], 'The entity still names the commenter');
        $this->assertSame(31, $notified->entity['moduleId']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function ticketCommentHostProvider(): array
    {
        return [
            'task' => ['task', 'ticket'],
            'bug' => ['bug', 'ticket'],
            'milestone' => ['milestone', 'milestone'],
            'milestone, mixed case' => ['Milestone', 'milestone'],
        ];
    }

    /**
     * The notification goes to the project the comment was authorized against, not the ambient
     * session project (a browser session can be "in" project A while commenting on B over RPC).
     */
    public function test_add_comment_notifies_the_items_project_not_the_session_project(): void
    {
        session(['userdata.id' => self::SESSION_USER, 'userdata.name' => 'Tester', 'currentProject' => 1]);

        $notified = null;
        $repo = $this->make(CommentRepository::class, [
            'resolveModuleProjectId' => fn (): int => 9,
            'addComment' => fn (): string => '503',
        ]);
        $projects = $this->make(ProjectService::class, [
            'notifyProjectUsers' => function ($notification) use (&$notified): void {
                $notified = $notification;
            },
        ]);

        $this->makeService($this->noopReactions(), $repo, null, $projects)->addComment(['text' => 'hi'], 'idea', 140);

        $this->assertSame(9, $notified->projectId);
        $this->assertStringContainsString('projectId=9', $notified->url['url']);
    }

    public function test_add_comment_on_a_missing_canvas_item_writes_nothing(): void
    {
        $repo = $this->make(CommentRepository::class, [
            'resolveModuleProjectId' => fn (): null => null,
            'addComment' => function (): void {
                $this->fail('nothing may be written for an item that does not exist');
            },
        ]);

        // A missing item is reported as not found (#3704) rather than a silent false. A
        // caller-supplied entity must not stand in for an item that doesn't resolve (or belongs to
        // a different canvas type): canvas-family entities are always resolved server-side.
        foreach ([null, ['id' => 404, 'projectId' => 9]] as $suppliedEntity) {
            try {
                $this->makeService($this->noopReactions(), $repo)->addComment(['text' => 'hello'], 'article', 404, $suppliedEntity);
                $this->fail('a comment on a missing item must raise NotFoundException');
            } catch (\Leantime\Core\Exceptions\NotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_toggle_rejects_unknown_reaction_type(): void
    {
        $added = false;
        $removed = false;

        $reactionsService = $this->make(ReactionsService::class, [
            'getReactionType' => fn (): bool => false,
            'addReaction' => function () use (&$added): bool {
                $added = true;

                return true;
            },
            'removeReaction' => function () use (&$removed): bool {
                $removed = true;

                return true;
            },
        ]);

        $result = $this->makeService($reactionsService)->toggleCommentReaction(self::SESSION_USER, 99, 'bogus');

        $this->assertFalse($result);
        $this->assertFalse($added, 'No reaction should be added for an unknown type');
        $this->assertFalse($removed, 'No reaction should be removed for an unknown type');
    }

    public function test_toggle_off_removes_existing_same_reaction(): void
    {
        $removeCalls = [];
        $added = false;

        $reactionsService = $this->make(ReactionsService::class, [
            'getReactionType' => fn (): string => 'positive',
            'getUserReactions' => fn (): array => [['reaction' => 'thumbsup']],
            'removeReaction' => function ($userId, $module, $moduleId, $reaction) use (&$removeCalls): bool {
                $removeCalls[] = [$userId, $module, $moduleId, $reaction];

                return true;
            },
            'addReaction' => function () use (&$added): bool {
                $added = true;

                return true;
            },
        ]);

        $result = $this->makeService($reactionsService)->toggleCommentReaction(self::SESSION_USER, 99, 'thumbsup');

        $this->assertTrue($result);
        $this->assertFalse($added, 'Toggling off should not add a reaction');
        $this->assertSame([[self::SESSION_USER, 'comment', 99, 'thumbsup']], $removeCalls);
    }

    public function test_toggle_on_replaces_existing_sentiment(): void
    {
        $removeCalls = [];
        $addCalls = [];

        $reactionsService = $this->make(ReactionsService::class, [
            'getReactionType' => fn (): string => 'positive',
            'getUserReactions' => function ($userId, $module, $moduleId, $reaction = ''): array {
                if ($reaction !== '') {
                    return [];
                }

                return [['reaction' => 'thumbsdown']];
            },
            'removeReaction' => function ($userId, $module, $moduleId, $reaction) use (&$removeCalls): bool {
                $removeCalls[] = [$userId, $module, $moduleId, $reaction];

                return true;
            },
            'addReaction' => function ($userId, $module, $moduleId, $reaction) use (&$addCalls): bool {
                $addCalls[] = [$userId, $module, $moduleId, $reaction];

                return true;
            },
        ]);

        $result = $this->makeService($reactionsService)->toggleCommentReaction(self::SESSION_USER, 99, 'thumbsup');

        $this->assertTrue($result);
        $this->assertSame([[self::SESSION_USER, 'comment', 99, 'thumbsdown']], $removeCalls);
        $this->assertSame([[self::SESSION_USER, 'comment', 99, 'thumbsup']], $addCalls);
    }

    public function test_toggle_on_with_no_existing_reactions_just_adds(): void
    {
        $removeCalls = [];
        $addCalls = [];

        $reactionsService = $this->make(ReactionsService::class, [
            'getReactionType' => fn (): string => 'positive',
            'getUserReactions' => fn (): bool => false,
            'removeReaction' => function (...$args) use (&$removeCalls): bool {
                $removeCalls[] = $args;

                return true;
            },
            'addReaction' => function ($userId, $module, $moduleId, $reaction) use (&$addCalls): bool {
                $addCalls[] = [$userId, $module, $moduleId, $reaction];

                return true;
            },
        ]);

        $result = $this->makeService($reactionsService)->toggleCommentReaction(self::SESSION_USER, 99, 'thumbsup');

        $this->assertTrue($result);
        $this->assertSame([], $removeCalls, 'Nothing to remove when there are no existing reactions');
        $this->assertSame([[self::SESSION_USER, 'comment', 99, 'thumbsup']], $addCalls);
    }

    public function test_get_comment_reactions_flattens_user_reaction_codes(): void
    {
        $reactionsService = $this->make(ReactionsService::class, [
            'getEntityReactionsWithUsers' => fn (): array => ['thumbsup' => ['count' => 2]],
            'getUserReactions' => fn (): array => [
                ['reaction' => 'thumbsup'],
                ['reaction' => 'heart'],
            ],
        ]);

        $result = $this->makeService($reactionsService)->getCommentReactions(99, 5);

        $this->assertSame(['thumbsup' => ['count' => 2]], $result['reactions']);
        $this->assertSame(['thumbsup', 'heart'], $result['userReactions']);
    }

    public function test_get_comment_reactions_handles_anonymous_user(): void
    {
        $reactionsService = $this->make(ReactionsService::class, [
            'getEntityReactionsWithUsers' => fn (): array => [],
            'getUserReactions' => fn (): array => [['reaction' => 'thumbsup']],
        ]);

        $result = $this->makeService($reactionsService)->getCommentReactions(99, 0);

        $this->assertSame([], $result['reactions']);
        $this->assertSame([], $result['userReactions']);
    }

    // ---------------------------------------------------------------------
    // Project-scoped authorization fences (the IDOR hardening).
    // ---------------------------------------------------------------------

    public function test_toggle_reaction_uses_session_user_not_caller_supplied_id(): void
    {
        // A caller passes someone else's id; the service must react as the SESSION user only.
        $addCalls = [];
        $reactionsService = $this->make(ReactionsService::class, [
            'getReactionType' => fn (): string => 'positive',
            'getUserReactions' => fn (): bool => false,
            'addReaction' => function ($userId, $module, $moduleId, $reaction) use (&$addCalls): bool {
                $addCalls[] = [$userId, $module, $moduleId, $reaction];

                return true;
            },
        ]);

        $this->makeService($reactionsService)->toggleCommentReaction(999, 99, 'thumbsup');

        $this->assertSame([[self::SESSION_USER, 'comment', 99, 'thumbsup']], $addCalls, 'Reaction must use the session user, not the caller-supplied id');
    }

    public function test_toggle_reaction_is_denied_for_a_foreign_project(): void
    {
        // Valid reaction type so the method reaches the project fence (not the type guard). A denied
        // cross-project comment returns false — same as a missing comment, so no existence oracle.
        $reactions = $this->make(ReactionsService::class, ['getReactionType' => fn (): string => 'positive']);
        $service = $this->makeService($reactions, $this->defaultRepo(), $this->denyingPermissions());

        $this->assertFalse($service->toggleCommentReaction(self::SESSION_USER, 99, 'thumbsup'));
    }

    public function test_get_comments_is_denied_for_a_foreign_project(): void
    {
        // getComments resolves the host entity's project and authorizes VIEW there; a denying
        // engine must throw before any comment data is returned.
        $service = $this->makeService($this->noopReactions(), $this->defaultRepo(), $this->denyingPermissions());

        $this->expectException(AuthorizationException::class);

        $service->getComments('ticket', 123);
    }

    public function test_delete_comment_denies_non_author_moderation_cross_project(): void
    {
        // Comment belongs to another user; the session user may comment but is NOT a moderator in
        // the comment's project -> deleteComment must refuse and never reach the repo delete.
        $repo = $this->make(CommentRepository::class, [
            'getComment' => fn (): array => ['id' => 99, 'userId' => 7, 'module' => 'ticket', 'moduleId' => 1],
            'resolveModuleProjectId' => fn (): int => 9,
            'deleteComment' => function (): bool {
                throw new \RuntimeException('delete must not run when moderation is denied');
            },
        ]);
        $checks = [];
        $service = $this->makeService($this->noopReactions(), $repo, $this->grantingOnly(['comments.create'], $checks));

        $this->assertFalse($service->deleteComment(99));
        $this->assertContains(['comments.moderate', 9], $checks, 'refused by the moderation check, not before it');
    }

    public function test_delete_comment_allows_the_author_without_moderation(): void
    {
        $deleted = null;
        $repo = $this->make(CommentRepository::class, [
            // Authored by the session user -> author branch, no moderation check needed.
            'getComment' => fn (): array => ['id' => 99, 'userId' => self::SESSION_USER, 'module' => 'ticket', 'moduleId' => 1],
            'resolveModuleProjectId' => fn (): int => 9,
            'deleteComment' => function ($id) use (&$deleted): bool {
                $deleted = $id;

                return true;
            },
        ]);
        // Only comments.create granted: the author path does NOT depend on comments.moderate.
        $service = $this->makeService($this->noopReactions(), $repo, $this->grantingOnly(['comments.create']));

        $this->assertTrue($service->deleteComment(99));
        $this->assertSame(99, $deleted);
    }

    /**
     * An edit keeps plain text's line breaks, as adding a comment does; editor HTML is stored as sent.
     */
    public function test_edit_comment_keeps_plain_text_line_breaks_and_editor_html(): void
    {
        $stored = [];
        $repo = $this->make(CommentRepository::class, [
            'getComment' => fn (): array => ['id' => 99, 'userId' => self::SESSION_USER, 'module' => 'ticket', 'moduleId' => 1],
            'resolveModuleProjectId' => fn (): int => 9,
            'editComment' => function (string $text, int $id) use (&$stored): bool {
                $stored[] = [$text, $id];

                return true;
            },
        ]);
        $service = $this->makeService($this->noopReactions(), $repo, $this->grantingOnly(['comments.create']));

        $this->assertTrue($service->editComment(['text' => 'Moved to Friday.
See the plan.'], '99'));
        $this->assertTrue($service->editComment(['text' => '<p>From the <strong>editor</strong></p>'], 99));

        $this->assertSame(['<p>Moved to Friday.<br>See the plan.</p>', 99], $stored[0]);
        $this->assertSame(['<p>From the <strong>editor</strong></p>', 99], $stored[1]);
    }

    /**
     * Only a positive whole number is a comment ID: "99abc", 0, true or 4.5 never reach comment 99.
     */
    public function test_a_malformed_comment_id_edits_and_deletes_nothing(): void
    {
        $repo = $this->make(CommentRepository::class, [
            'getComment' => fn (): never => $this->fail('no comment may be read'),
            'editComment' => fn (): never => $this->fail('nothing may be written'),
            'deleteComment' => fn (): never => $this->fail('nothing may be deleted'),
        ]);
        $service = $this->makeService($this->noopReactions(), $repo, $this->grantingOnly(['comments.create']));

        foreach (['99abc', '', 0, -99, '0', true, 99.0, null, [99]] as $id) {
            $this->assertFalse($service->editComment(['text' => 'changed'], $id), var_export($id, true));
            $this->assertFalse($service->deleteComment($id), var_export($id, true));
        }
    }

    /**
     * An edit can't empty a comment: missing, null, non-string or blank text leaves it unchanged.
     */
    public function test_edit_comment_without_text_changes_nothing(): void
    {
        $repo = $this->make(CommentRepository::class, [
            'getComment' => fn (): array => ['id' => 99, 'userId' => self::SESSION_USER, 'module' => 'ticket', 'moduleId' => 1],
            'resolveModuleProjectId' => fn (): int => 9,
            'editComment' => fn (): never => $this->fail('nothing may be written'),
        ]);
        $service = $this->makeService($this->noopReactions(), $repo, $this->grantingOnly(['comments.create']));

        foreach ([[], ['text' => null], ['text' => ['x']], ['text' => 42], ['text' => " \n "]] as $values) {
            $this->assertFalse($service->editComment($values, 99), var_export($values, true));
        }
    }

    public function test_delete_comment_refuses_an_author_who_can_no_longer_comment(): void
    {
        // deleteComment/editComment declare comments.create; an author whose role lost it in the
        // comment's project can't change the comment any more.
        $repo = $this->make(CommentRepository::class, [
            'getComment' => fn (): array => ['id' => 99, 'userId' => self::SESSION_USER, 'module' => 'ticket', 'moduleId' => 1],
            'resolveModuleProjectId' => fn (): int => 9,
            'deleteComment' => function (): bool {
                throw new \RuntimeException('delete must not run without comments.create');
            },
        ]);
        $checks = [];
        $service = $this->makeService($this->noopReactions(), $repo, $this->grantingOnly(['comments.moderate'], $checks));

        $this->assertFalse($service->deleteComment(99));
        $this->assertContains(['comments.create', 9], $checks);
    }

    /**
     * Permission stub granting exactly $grantedKeys and recording each check.
     *
     * @param  array<int, string>  $grantedKeys
     * @param  array<int, array{0: string, 1: int|null}>  $checks
     */
    private function grantingOnly(array $grantedKeys, array &$checks = []): PermissionService
    {
        $decide = function (string $key, ?int $projectId = null) use ($grantedKeys, &$checks): bool {
            $checks[] = [$key, $projectId];

            return in_array($key, $grantedKeys, true);
        };

        return $this->make(PermissionService::class, [
            'currentUserCan' => $decide,
            'authorize' => function (string $key, ?int $projectId = null) use ($decide): void {
                if (! $decide($key, $projectId)) {
                    throw new AuthorizationException;
                }
            },
        ]);
    }

    public function test_get_comment_reactions_is_denied_for_a_foreign_project(): void
    {
        // A denied cross-project comment returns the SAME empty payload as a missing comment
        // (soft-deny), so reactor identities/sentiment never leak AND missing vs unauthorized are
        // indistinguishable — no commentId existence oracle.
        $service = $this->makeService($this->noopReactions(), $this->defaultRepo(), $this->denyingPermissions());

        $this->assertSame(['reactions' => [], 'userReactions' => []], $service->getCommentReactions(99, self::SESSION_USER));
    }

    public function test_get_comment_reactions_returns_empty_for_missing_comment(): void
    {
        // A missing comment yields the same empty payload a DENIED comment does (see above), so the
        // two are indistinguishable — no commentId existence oracle.
        $repo = $this->make(CommentRepository::class, [
            'getComment' => fn (): bool => false,
            'resolveModuleProjectId' => fn (): int => 9,
        ]);
        $service = $this->makeService($this->noopReactions(), $repo, $this->denyingPermissions());

        $this->assertSame(['reactions' => [], 'userReactions' => []], $service->getCommentReactions(404, self::SESSION_USER));
    }

    // ---------------------------------------------------------------------
    // #3704: structured errors instead of a silent false
    // ---------------------------------------------------------------------

    public function test_add_comment_accepts_the_plural_ticket_module(): void
    {
        session(['userdata.id' => self::SESSION_USER, 'userdata.name' => 'Tester', 'currentProject' => 9]);

        $ticket = new \Leantime\Domain\Tickets\Models\Tickets(['id' => 1, 'projectId' => 9, 'type' => 'task', 'headline' => 'H']);
        $this->app->instance(\Leantime\Domain\Tickets\Services\Tickets::class, $this->make(\Leantime\Domain\Tickets\Services\Tickets::class, [
            'getTicket' => fn (): Tickets => $ticket,
        ]));

        $writtenModule = null;
        $repo = $this->make(CommentRepository::class, [
            'resolveModuleProjectId' => fn (): int => 9,
            'addComment' => function ($mapper, $module) use (&$writtenModule): string {
                $writtenModule = $module;

                return '503';
            },
        ]);
        $projects = $this->make(ProjectService::class, ['notifyProjectUsers' => fn (): null => null]);

        $this->assertSame(503, $this->makeService($this->noopReactions(), $repo, null, $projects)->addComment(['text' => 'hi'], 'tickets', 1));
        $this->assertSame('ticket', $writtenModule);
    }

    public function test_add_comment_rejects_an_unknown_module_with_a_validation_error(): void
    {
        $repo = $this->make(CommentRepository::class, [
            'addComment' => function (): never {
                throw new \RuntimeException('must not write a comment for an unknown module');
            },
        ]);

        try {
            $this->makeService($this->noopReactions(), $repo)->addComment(['text' => 'hi'], 'bogus', 1);
            $this->fail('an unknown module must not fail silently');
        } catch (\Leantime\Core\Exceptions\ValidationException $e) {
            $this->assertArrayHasKey('module', $e->getErrorData());
            $this->assertStringContainsString('bogus', $e->getClientMessage());
        }
    }

    public function test_add_comment_on_a_missing_ticket_is_not_found(): void
    {
        $this->app->instance(\Leantime\Domain\Tickets\Services\Tickets::class, $this->make(\Leantime\Domain\Tickets\Services\Tickets::class, [
            'getTicket' => fn (): bool => false,
        ]));

        $this->expectException(\Leantime\Core\Exceptions\NotFoundException::class);

        $this->makeService($this->noopReactions())->addComment(['text' => 'hi'], 'ticket', 404);
    }

    public function test_get_comments_accepts_the_same_module_aliases_as_add_comment(): void
    {
        $seen = [];
        $repo = $this->make(CommentRepository::class, [
            'resolveModuleProjectId' => function ($module) use (&$seen): int {
                $seen[] = $module;

                return 9;
            },
            'getComments' => function ($module) use (&$seen): array {
                $seen[] = $module;

                return [];
            },
        ]);

        $this->makeService($this->noopReactions(), $repo)->getComments('tickets', 1);

        $this->assertSame(['ticket', 'ticket'], $seen);
    }

    public function test_get_comments_reports_a_missing_entity_instead_of_an_empty_thread(): void
    {
        $repo = $this->make(CommentRepository::class, [
            'resolveModuleProjectId' => fn (): null => null,
            'getComments' => function (): never {
                throw new \RuntimeException('must not query comments of a missing entity');
            },
        ]);

        $this->expectException(\Leantime\Core\Exceptions\NotFoundException::class);

        $this->makeService($this->noopReactions(), $repo)->getComments('ticket', 404);
    }

    public function test_get_comments_strict_mode_rejects_an_unknown_module(): void
    {
        $this->expectException(\Leantime\Core\Exceptions\ValidationException::class);

        $this->makeService($this->noopReactions())->getComments('bogus', 1, strict: true);
    }

    public function test_get_comments_still_reads_client_and_plugin_modules_for_web_callers(): void
    {
        $repo = $this->make(CommentRepository::class, [
            'resolveModuleProjectId' => fn (): null => null,
            'getComments' => fn (): array => [['id' => 1]],
        ]);

        $this->assertSame([['id' => 1]], $this->makeService($this->noopReactions(), $repo)->getComments('client', 3));
    }

    public function test_add_comment_ignores_a_caller_supplied_entity_for_an_unknown_module(): void
    {
        $repo = $this->make(CommentRepository::class, [
            'addComment' => function (): never {
                throw new \RuntimeException('a fake entity must not unlock writes to an arbitrary module');
            },
        ]);

        $this->expectException(\Leantime\Core\Exceptions\ValidationException::class);

        $this->makeService($this->noopReactions(), $repo)->addComment(['text' => 'hi'], 'secretmodule', 5, ['id' => 5, 'projectId' => 9]);
    }

    public function test_add_comment_to_loaded_entity_keeps_client_comments_working(): void
    {
        session(['userdata.id' => self::SESSION_USER, 'userdata.name' => 'Tester', 'currentProject' => 9]);

        $written = null;
        $repo = $this->make(CommentRepository::class, [
            'resolveModuleProjectId' => fn (): null => null,
            'addComment' => function ($mapper, $module) use (&$written): string {
                $written = [$module, $mapper['moduleId']];

                return '504';
            },
        ]);
        $projects = $this->make(ProjectService::class, ['notifyProjectUsers' => fn (): null => null]);

        $this->assertSame(504, $this->makeService($this->noopReactions(), $repo, null, $projects)
            ->addCommentToLoadedEntity(['text' => 'hi'], 'client', 3, ['id' => 3, 'name' => 'ACME']));
        $this->assertSame(['client', 3], $written);
    }

    public function test_strict_get_comments_checks_that_the_project_exists(): void
    {
        $repo = $this->make(CommentRepository::class, [
            'getComments' => function (): never {
                throw new \RuntimeException('must not query comments of a missing project');
            },
        ]);
        $projects = $this->make(ProjectService::class, ['getProject' => fn (): bool => false]);

        $this->expectException(\Leantime\Core\Exceptions\NotFoundException::class);

        $this->makeService($this->noopReactions(), $repo, null, $projects)->getComments('project', 404, strict: true);
    }

    public function test_goalcanvas_module_alias_maps_to_goal_canvas_items(): void
    {
        $seen = [];
        $repo = $this->make(CommentRepository::class, [
            'resolveModuleProjectId' => function ($module) use (&$seen): int {
                $seen[] = $module;

                return 9;
            },
            'getComments' => fn (): array => [],
        ]);

        $this->makeService($this->noopReactions(), $repo)->getComments('goalcanvas', 1);

        $this->assertSame(['goalcanvasitem'], $seen);
    }

    // ---------------------------------------------------------------------
    // Drafts (#4056): the comments of another user's draft article are as private as the draft.
    // ---------------------------------------------------------------------

    /**
     * A repository with one comment (99) by the session user on article 140 in project 9.
     *
     * @param  array<string, callable>  $overrides
     */
    private function articleCommentRepo(array $overrides = []): CommentRepository
    {
        return $this->make(CommentRepository::class, array_merge([
            'getComment' => fn (): array => ['id' => 99, 'userId' => self::SESSION_USER, 'module' => 'article', 'moduleId' => 140],
            'resolveModuleProjectId' => fn (): int => 9,
            'getComments' => fn (): array => [['id' => 99, 'text' => 'secret']],
        ], $overrides));
    }

    public function test_get_comments_of_another_users_draft_is_not_found(): void
    {
        $this->articlesAreVisible(false);
        $service = $this->makeService($this->noopReactions(), $this->articleCommentRepo());

        $this->expectException(\Leantime\Core\Exceptions\NotFoundException::class);

        $service->getComments('article', 140, strict: true);
    }

    public function test_get_comments_of_another_users_draft_is_not_found_whatever_the_module_spelling(): void
    {
        // A case-insensitive collation still matches the stored 'article' rows for "ARTICLE".
        $this->articlesAreVisible(false);
        $service = $this->makeService($this->noopReactions(), $this->articleCommentRepo());

        foreach (['ARTICLE', ' Article ', 'Articles'] as $module) {
            try {
                $service->getComments($module, 140);
                $this->fail("'$module' must not expose another user's draft thread");
            } catch (\Leantime\Core\Exceptions\NotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_repository_reads_only_comments_stored_under_the_exact_module(): void
    {
        // The collation may match "árticle" to stored 'article' rows; the repository drops them.
        $rows = collect([
            (object) ['id' => 1, 'module' => 'article', 'text' => 'draft thread'],
        ]);
        $builder = null;
        $chain = function () use (&$builder) {
            return $builder;
        };
        $builder = $this->make(\Illuminate\Database\Query\Builder::class, [
            'select' => $chain,
            'addSelect' => $chain,
            'join' => $chain,
            'where' => $chain,
            'orderBy' => $chain,
            'get' => fn () => $rows,
        ]);
        $connection = $this->make(\Illuminate\Database\Connection::class, ['table' => fn () => $builder]);
        $repo = new CommentRepository($this->make(\Leantime\Core\Db\Db::class, ['getConnection' => fn () => $connection]));

        $this->assertSame([], $repo->getComments('árticle', 140));
        $this->assertCount(1, $repo->getComments('article', 140));
    }

    public function test_get_comments_of_a_visible_article_are_returned(): void
    {
        $service = $this->makeService($this->noopReactions(), $this->articleCommentRepo());

        $this->assertSame([['id' => 99, 'text' => 'secret']], $service->getComments('article', 140));
    }

    public function test_add_comment_to_another_users_draft_is_not_found_and_writes_nothing(): void
    {
        $this->articlesAreVisible(false);
        $repo = $this->articleCommentRepo([
            'addComment' => function (): void {
                $this->fail('nothing may be written on another user\'s draft');
            },
        ]);

        $this->expectException(\Leantime\Core\Exceptions\NotFoundException::class);

        $this->makeService($this->noopReactions(), $repo)->addComment(['text' => 'hello'], 'article', 140);
    }

    public function test_comments_on_another_users_draft_cannot_be_edited_deleted_or_reacted_to(): void
    {
        $this->articlesAreVisible(false);
        $repo = $this->articleCommentRepo([
            'editComment' => fn (): never => $this->fail('edit must not run'),
            'deleteComment' => fn (): never => $this->fail('delete must not run'),
        ]);
        $reactions = $this->make(ReactionsService::class, [
            'getReactionType' => fn (): string => 'positive',
            'addReaction' => fn (): never => $this->fail('reaction must not be added'),
            'getEntityReactionsWithUsers' => fn (): never => $this->fail('reactions must not be read'),
        ]);
        $service = $this->makeService($reactions, $repo);

        $this->assertFalse($service->editComment(['text' => 'changed'], 99));
        $this->assertFalse($service->deleteComment(99));
        $this->assertFalse($service->toggleCommentReaction(self::SESSION_USER, 99, 'thumbsup'));
        $this->assertSame(['reactions' => [], 'userReactions' => []], $service->getCommentReactions(99, self::SESSION_USER));
    }

    /**
     * A reply goes into the thread of the comment it answers. Threads are one level deep, as in the
     * web app, so answering a reply attaches to that reply's thread. The comment answered has to be
     * on the same to-do: a reply can't land in another to-do's thread.
     */
    public function test_a_reply_goes_into_the_thread_of_a_comment_on_the_same_to_do(): void
    {
        $ticket = new \Leantime\Domain\Tickets\Models\Tickets(['id' => 1, 'projectId' => 9, 'type' => 'task', 'headline' => 'H']);
        $this->app->instance(\Leantime\Domain\Tickets\Services\Tickets::class, $this->make(\Leantime\Domain\Tickets\Services\Tickets::class, [
            'getTicket' => fn (): Tickets => $ticket,
        ]));

        $parents = [];
        $repo = $this->make(CommentRepository::class, [
            'resolveModuleProjectId' => fn (): int => 9,
            'getComment' => fn (int $id): array|false => match ($id) {
                40 => ['id' => 40, 'module' => 'ticket', 'moduleId' => 1, 'commentParent' => 0],
                41 => ['id' => 41, 'module' => 'ticket', 'moduleId' => 1, 'commentParent' => 40],
                50 => ['id' => 50, 'module' => 'ticket', 'moduleId' => 2, 'commentParent' => 0],
                60 => ['id' => 60, 'module' => 'idea', 'moduleId' => 1, 'commentParent' => 0],
                // Older rows whose thread starts elsewhere: on another to-do, or under another reply.
                42 => ['id' => 42, 'module' => 'ticket', 'moduleId' => 1, 'commentParent' => 50],
                43 => ['id' => 43, 'module' => 'ticket', 'moduleId' => 1, 'commentParent' => 41],
                default => false,
            },
            'addComment' => function ($mapper) use (&$parents): string {
                $parents[] = $mapper['commentParent'];

                return '700';
            },
        ]);
        $projects = $this->make(ProjectService::class, ['notifyProjectUsers' => fn (): null => null]);
        $service = $this->makeService($this->noopReactions(), $repo, null, $projects);

        $this->assertSame(700, $service->addComment(['text' => 'answer', 'parentId' => 40], 'ticket', 1));
        $this->assertSame(700, $service->addComment(['text' => 'answer to a reply', 'father' => 41], 'ticket', 1));
        $this->assertSame(700, $service->addComment(['text' => 'new thread', 'father' => '0'], 'ticket', 1));
        $this->assertSame([40, 40, 0], $parents, 'answering reply #41 joins the thread of #40');

        // 40.9 / '40.9' are not comment #40: a fractional id is refused, not cut down.
        foreach ([50, 60, 999, 'abc', 40.9, '40.9', true] as $wrongParent) {
            try {
                $service->addComment(['text' => 'misplaced', 'parentId' => $wrongParent], 'ticket', 1);
                $this->fail('Expected parent '.var_export($wrongParent, true).' to be refused.');
            } catch (\Leantime\Core\Exceptions\ValidationException $e) {
                $this->assertStringContainsString("isn't a comment on this ticket", $e->getMessage());
            }
        }
        foreach ([42, 43] as $legacyReply) {
            try {
                $service->addComment(['text' => 'misplaced', 'father' => $legacyReply], 'ticket', 1);
                $this->fail("Expected reply {$legacyReply} to be refused: its thread isn't a top-level comment on this to-do.");
            } catch (\Leantime\Core\Exceptions\ValidationException $e) {
                $this->assertStringContainsString("belongs to a thread that isn't on this ticket", $e->getMessage());
            }
        }
        $this->assertCount(3, $parents, 'nothing is written for a misplaced reply');
    }
}
