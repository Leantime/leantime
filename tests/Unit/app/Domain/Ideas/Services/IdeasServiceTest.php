<?php

namespace Unit\app\Domain\Ideas\Services;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Modules\Contracts\StoresProjectModules;
use Leantime\Core\Modules\Module;
use Leantime\Core\Modules\ModuleRegistry;
use Leantime\Core\Modules\ProjectModules;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Ideas\Repositories\Ideas as IdeasRepository;
use Leantime\Domain\Ideas\Services\Ideas as IdeaService;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Unit\TestCase;

/**
 * Unit tests for the Ideas service: board/item helpers plus the project-scoped authorization
 * fences. Idea boards (zp_canvas type 'idea') and items (zp_canvas_items) are project-scoped; reads
 * and mutations fence against the entity's REAL project (item -> board -> project), failing closed
 * on the shared canvas tables. The pre-existing userCanAccessCanvasItem checks are migrated onto the
 * permission engine.
 */
final class IdeasServiceTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const SESSION_USER = 5;

    /** Project 9's column names: the defaults, with In Review renamed. */
    private const STAGE_NAMES = [
        'idea' => 'New Idea',
        'research' => 'Discovery',
        'prototype' => 'Delivering',
        'validation' => 'Board review',
        'implemented' => 'Accepted',
        'deferred' => 'Deferred',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        session(['userdata.id' => self::SESSION_USER]);
    }

    private function makeService(
        ?IdeasRepository $ideasRepo = null,
        ?CommentRepository $commentsRepo = null,
        ?LanguageCore $language = null,
        ?PermissionService $perms = null,
        ?ProjectService $projects = null,
    ): IdeaService {
        $service = new IdeaService(
            $ideasRepo ?? $this->make(IdeasRepository::class),
            $commentsRepo ?? $this->make(CommentRepository::class),
            $projects ?? $this->make(ProjectService::class),
            $this->make(TicketService::class),
            $language ?? $this->make(LanguageCore::class),
            $this->allModulesOn(),
        );
        $service->setPermissionService($perms ?? $this->allowingPermissions());

        return $service;
    }

    /** A repo whose board #3 / item #5 both resolve to project 9. */
    private function ideaRepoInProject9(array $overrides = []): IdeasRepository
    {
        return $this->make(IdeasRepository::class, array_merge([
            'getSingleCanvas' => fn (): array => [['id' => 3, 'projectId' => 9, 'title' => 'Board']],
            'getSingleCanvasItem' => fn (): array => ['id' => 5, 'canvasId' => 3, 'box' => 'idea'],
        ], $overrides));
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

    // ---------------------------------------------------------------------
    // Item factory / normalization (behavioural).
    // ---------------------------------------------------------------------

    public function test_idea_details_keep_line_breaks_and_lists(): void
    {
        $stored = [];
        $repo = $this->ideaRepoInProject9([
            'addCanvasItem' => function (array $item) use (&$stored): string {
                $stored[] = $item['data'];

                return '77';
            },
        ]);
        $service = $this->makeService(
            ideasRepo: $repo,
            language: $this->make(LanguageCore::class, ['__' => fn ($key) => $key]),
            projects: $this->make(ProjectService::class, ['notifyProjectUsers' => fn (): null => null]),
        );

        $service->createIdeaItem(['canvasId' => 3, 'box' => 'idea', 'description' => 'Newsletter', 'status' => '', 'data' => "Monthly.\n- short\n- useful"], 9, self::SESSION_USER);
        $service->createIdeaItem(['canvasId' => 3, 'box' => 'idea', 'description' => 'Podcast', 'status' => '', 'data' => '<p>From the editor</p>'], 9, self::SESSION_USER);

        $this->assertStringContainsString('<li>short</li>', $stored[0]);
        $this->assertSame('<p>From the editor</p>', $stored[1]);
    }

    public function test_get_idea_item_returns_empty_default_for_null_id(): void
    {
        $item = $this->makeService()->getIdeaItem(null, 'research');

        $this->assertSame('', $item['id']);
        $this->assertSame('research', $item['box']);
        $this->assertSame('idea', $item['status']);
        $this->assertSame('', $item['milestoneId']);
    }

    public function test_get_idea_item_defaults_type_to_idea(): void
    {
        $this->assertSame('idea', $this->makeService()->getIdeaItem(null)['box']);
    }

    public function test_get_idea_item_normalizes_zero_box_to_idea(): void
    {
        $repo = $this->ideaRepoInProject9([
            'getSingleCanvasItem' => fn (): array => ['id' => 5, 'box' => '0', 'canvasId' => 3, 'description' => 'x'],
        ]);

        $item = $this->makeService(ideasRepo: $repo)->getIdeaItem(5);

        $this->assertSame('idea', $item['box']);
        $this->assertSame(5, $item['id']);
    }

    public function test_get_idea_item_keeps_non_zero_box(): void
    {
        $repo = $this->ideaRepoInProject9([
            'getSingleCanvasItem' => fn (): array => ['id' => 7, 'box' => 'prototype', 'canvasId' => 3],
        ]);

        $this->assertSame('prototype', $this->makeService(ideasRepo: $repo)->getIdeaItem(7)['box']);
    }

    public function test_get_idea_item_carries_the_boards_project(): void
    {
        // The dialog checks edit/comment rights against this, not the session project.
        $this->assertSame(9, $this->makeService(ideasRepo: $this->ideaRepoInProject9())->getIdeaItem(5)['projectId']);
    }

    public function test_ensure_board_exists_returns_zero_when_boards_present(): void
    {
        $addCalls = 0;
        $repo = $this->make(IdeasRepository::class, [
            'addCanvas' => function () use (&$addCalls): string {
                $addCalls++;

                return '99';
            },
        ]);

        $this->assertSame(0, $this->makeService(ideasRepo: $repo)->ensureBoardExists(1, 2, [['id' => 10]]));
        $this->assertSame(0, $addCalls, 'No board should be created when one already exists');
    }

    public function test_ensure_board_exists_creates_default_when_none(): void
    {
        $repo = $this->make(IdeasRepository::class, ['addCanvas' => fn (): string => '99']);
        $language = $this->make(LanguageCore::class, ['__' => fn (): string => 'Board']);

        $this->assertSame(99, $this->makeService(ideasRepo: $repo, language: $language)->ensureBoardExists(1, 2, []));
    }

    public function test_get_all_boards_normalizes_false_to_empty_array(): void
    {
        $repo = $this->make(IdeasRepository::class, ['getAllCanvas' => fn (): bool => false]);

        $this->assertSame([], $this->makeService(ideasRepo: $repo)->getAllBoards(1));
    }

    public function test_get_board_items_normalizes_false_to_empty_array(): void
    {
        $repo = $this->ideaRepoInProject9(['getCanvasItemsById' => fn (): bool => false]);

        $this->assertSame([], $this->makeService(ideasRepo: $repo)->getBoardItems(3));
    }

    public function test_get_board_title_returns_empty_when_not_found(): void
    {
        $repo = $this->make(IdeasRepository::class, ['getSingleCanvas' => fn (): bool => false]);

        $this->assertSame('', $this->makeService(ideasRepo: $repo)->getBoardTitle(123));
    }

    public function test_get_board_title_returns_first_row_title(): void
    {
        $repo = $this->make(IdeasRepository::class, [
            'getSingleCanvas' => fn (): array => [['id' => 1, 'title' => 'My Board', 'projectId' => 9]],
        ]);

        $this->assertSame('My Board', $this->makeService(ideasRepo: $repo)->getBoardTitle(1));
    }

    // ---------------------------------------------------------------------
    // Read fences (single-entity-by-id).
    // ---------------------------------------------------------------------

    public function test_get_board_is_denied_for_a_foreign_project(): void
    {
        $service = $this->makeService(ideasRepo: $this->ideaRepoInProject9(), perms: $this->denyingPermissions());

        $this->expectException(AuthorizationException::class);

        $service->getBoard(3);
    }

    public function test_get_board_items_is_denied_for_a_foreign_project(): void
    {
        $service = $this->makeService(ideasRepo: $this->ideaRepoInProject9(), perms: $this->denyingPermissions());

        $this->expectException(AuthorizationException::class);

        $service->getBoardItems(3);
    }

    // ---------------------------------------------------------------------
    // Mutation fences (fail closed + project-scoped).
    // ---------------------------------------------------------------------

    public function test_patch_idea_item_is_denied_without_edit(): void
    {
        $service = $this->makeService(ideasRepo: $this->ideaRepoInProject9(), perms: $this->denyingPermissions());

        $this->expectException(AuthorizationException::class);

        $service->patchIdeaItem(5, ['box' => 'done']);
    }

    public function test_patch_idea_item_allowed_with_edit(): void
    {
        $repo = $this->ideaRepoInProject9(['patchCanvasItem' => fn (): bool => true]);

        $this->assertTrue($this->makeService(ideasRepo: $repo)->patchIdeaItem(5, ['box' => 'implemented']));
    }

    public function test_a_patched_idea_keeps_line_breaks_and_lists(): void
    {
        $patched = [];
        $repo = $this->ideaRepoInProject9(['patchCanvasItem' => function (int $id, array $params) use (&$patched): bool {
            $patched[] = $params;

            return true;
        }]);
        $service = $this->makeService(ideasRepo: $repo);

        $service->patchIdeaItem(5, ['data' => "Monthly.\n- short"]);
        $service->patchIdeaItem(5, ['box' => 'implemented']);

        $this->assertStringContainsString('<li>short</li>', $patched[0]['data']);
        $this->assertArrayNotHasKey('data', $patched[1], 'details not sent stay as they are');
    }

    public function test_a_board_needs_a_project_that_exists(): void
    {
        $repo = $this->make(IdeasRepository::class, ['addCanvas' => fn (): never => throw new \LogicException('must not write')]);
        $projects = $this->make(ProjectService::class, ['getProject' => fn (): bool => false]);

        $this->expectException(ValidationException::class);
        $this->makeService(ideasRepo: $repo, projects: $projects)->createBoard('Party inspiration', 999, self::SESSION_USER);
    }

    /**
     * The stage is the board column ("box"). An unknown one would put the idea in no column, so
     * create and patch refuse it, for JSON-RPC and the MCP tools alike.
     */
    public function test_an_unknown_stage_is_refused(): void
    {
        $patched = false;
        $repo = $this->ideaRepoInProject9([
            'patchCanvasItem' => function () use (&$patched): bool {
                $patched = true;

                return true;
            },
            'addCanvasItem' => fn (): never => throw new \LogicException('must not write'),
            'getStageNames' => fn (): array => self::STAGE_NAMES,
        ]);
        $service = $this->makeService(ideasRepo: $repo);

        foreach ([fn (): bool => $service->patchIdeaItem(5, ['box' => 'done']), fn (): int => $service->createIdeaItem(['canvasId' => 3, 'box' => 'someday', 'description' => 'Taco bar', 'status' => '', 'data' => ''], 9, self::SESSION_USER)] as $call) {
            try {
                $call();
                $this->fail('Expected the stage to be refused.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('New Idea (idea), Discovery (research), Delivering (prototype), Board review (validation), Accepted (implemented), Deferred (deferred)', $e->getMessage());
            }
        }

        $this->assertFalse($patched);
        $this->assertSame(['idea', 'research', 'prototype', 'validation', 'implemented', 'deferred'], $service->getStages());
    }

    /**
     * People name the columns as their board shows them ("move it to Accepted"), and a project can
     * rename them. Create and patch take that name as well as the key, and store the key.
     */
    public function test_a_stage_can_be_given_by_the_name_the_board_shows(): void
    {
        $patched = [];
        $added = [];
        $asked = [];
        $repo = $this->ideaRepoInProject9([
            'getStageNames' => function (int $projectId) use (&$asked): array {
                $asked[] = $projectId;

                return self::STAGE_NAMES;
            },
            'patchCanvasItem' => function (int $id, array $params) use (&$patched): bool {
                $patched[] = $params['box'];

                return true;
            },
            'addCanvasItem' => function (array $item) use (&$added): string {
                $added[] = $item['box'];

                return '41';
            },
        ]);
        $service = $this->makeService(ideasRepo: $repo, projects: $this->make(ProjectService::class, ['notifyProjectUsers' => fn (): null => null]));

        $service->patchIdeaItem(5, ['box' => ' board REVIEW ']);
        $service->patchIdeaItem(5, ['box' => 'Implemented']);
        $service->createIdeaItem(['canvasId' => 3, 'box' => 'Discovery', 'description' => 'Taco bar', 'status' => '', 'data' => ''], 1, self::SESSION_USER);

        $this->assertSame(['validation', 'implemented'], $patched, 'a renamed column by its name; a key in any case');
        $this->assertSame(['research'], $added);
        $this->assertSame([9, 9], $asked, 'names are read for the idea\'s own project; a key needs no lookup');
    }

    /**
     * A key wins over a column name, so a key always means the same column. Two columns with the
     * same name can only be told apart by key.
     */
    public function test_a_key_wins_and_a_shared_name_needs_the_key(): void
    {
        $patched = [];
        $names = array_merge(self::STAGE_NAMES, ['deferred' => 'research', 'prototype' => 'Later', 'implemented' => 'later']);
        $repo = $this->ideaRepoInProject9([
            'getStageNames' => fn (): array => $names,
            'patchCanvasItem' => function (int $id, array $params) use (&$patched): bool {
                $patched[] = $params['box'];

                return true;
            },
        ]);
        $service = $this->makeService(ideasRepo: $repo);

        $service->patchIdeaItem(5, ['box' => 'research']);
        $this->assertSame(['research'], $patched);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('More than one column is named Later. Use its key: prototype or implemented.');

        $service->patchIdeaItem(5, ['box' => 'Later']);
    }

    public function test_ideas_carry_the_name_their_column_shows(): void
    {
        $repo = $this->ideaRepoInProject9([
            'getCanvasItemsById' => fn (): array => [['id' => 41, 'box' => 'validation'], ['id' => 42, 'box' => '0']],
            'getStageNames' => fn (int $projectId): array => $projectId === 9 ? self::STAGE_NAMES : [],
        ]);

        $items = $this->makeService(ideasRepo: $repo)->getBoardItems(3);

        $this->assertSame(['validation', 'idea'], array_column($items, 'stage'), 'older ideas stored the first column as 0');
        $this->assertSame(['Board review', 'New Idea'], array_column($items, 'stageName'));
        $this->assertSame(['validation', '0'], array_column($items, 'box'), 'the stored stage stays as it is');
    }

    public function test_stage_names_need_view_rights_in_the_project(): void
    {
        $repo = $this->make(IdeasRepository::class, ['getStageNames' => fn (): array => self::STAGE_NAMES]);

        $this->assertSame(self::STAGE_NAMES, $this->makeService(ideasRepo: $repo)->getStageNames(9));

        $this->expectException(AuthorizationException::class);
        $this->makeService(ideasRepo: $repo, perms: $this->denyingPermissions())->getStageNames(9);
    }

    public function test_patch_idea_item_fails_closed_for_unknown_item(): void
    {
        $patched = false;
        $repo = $this->make(IdeasRepository::class, [
            'getSingleCanvasItem' => fn (): bool => false,
            'patchCanvasItem' => function () use (&$patched): bool {
                $patched = true;

                return true;
            },
        ]);

        $this->assertFalse($this->makeService(ideasRepo: $repo)->patchIdeaItem(999, ['box' => 'done']));
        $this->assertFalse($patched, 'A non-idea/unknown id must never reach the repo patch');
    }

    public function test_update_idea_item_fails_closed_for_unknown_item(): void
    {
        $edited = false;
        $repo = $this->make(IdeasRepository::class, [
            'getSingleCanvasItem' => fn (): bool => false,
            'editCanvasItem' => function () use (&$edited): void {
                $edited = true;
            },
        ]);

        $input = ['itemId' => 999, 'box' => 'idea', 'description' => 'x', 'status' => 'idea', 'data' => '', 'tags' => '', 'canvasId' => 3, 'milestoneId' => ''];

        $this->assertSame(0, $this->makeService(ideasRepo: $repo)->updateIdeaItem($input, 9, self::SESSION_USER));
        $this->assertFalse($edited, 'A non-idea/unknown id must never reach the repo edit');
    }

    public function test_update_idea_item_is_denied_without_edit(): void
    {
        $service = $this->makeService(ideasRepo: $this->ideaRepoInProject9(), perms: $this->denyingPermissions());
        $input = ['itemId' => 5, 'box' => 'idea', 'description' => 'x', 'status' => 'idea', 'data' => '', 'tags' => '', 'canvasId' => 3, 'milestoneId' => ''];

        $this->expectException(AuthorizationException::class);

        $service->updateIdeaItem($input, 9, self::SESSION_USER);
    }

    public function test_update_idea_item_creates_a_new_milestone_in_the_ideas_project(): void
    {
        // Session on project 4; the idea's board lives in project 9. The quick-added milestone
        // must land in 9, where the dialog checked tickets.create.
        session(['currentProject' => 4]);
        $quickAdded = null;
        $tickets = $this->make(TicketService::class, [
            'quickAddMilestone' => function (array $milestone) use (&$quickAdded): int {
                $quickAdded = $milestone;

                return 77;
            },
        ]);
        $service = new IdeaService(
            $this->ideaRepoInProject9(['editCanvasItem' => fn (): null => null]),
            $this->make(CommentRepository::class),
            $this->make(ProjectService::class, ['notifyProjectUsers' => fn (): null => null]),
            $tickets,
            $this->make(LanguageCore::class),
            $this->allModulesOn(),
        );
        $service->setPermissionService($this->allowingPermissions());

        $service->updateIdeaItem(['itemId' => 5, 'box' => 'idea', 'description' => 'x', 'status' => 'idea', 'data' => '', 'tags' => '', 'canvasId' => 3, 'milestoneId' => '', 'newMilestone' => 'Launch'], 4, self::SESSION_USER);

        $this->assertSame(9, $quickAdded['projectId'] ?? null);
    }

    public function test_an_idea_is_saved_before_a_refused_milestone_is_reported(): void
    {
        // A strategy or program refuses the new milestone (#4015); the person's edits still save.
        $saved = null;
        $tickets = $this->make(TicketService::class, [
            'quickAddMilestone' => fn (): never => throw new ValidationException(['projectId' => ['refused']], 'refused'),
        ]);
        $service = new IdeaService(
            $this->ideaRepoInProject9(['editCanvasItem' => function ($item) use (&$saved): void {
                $saved = $item;
            }]),
            $this->make(CommentRepository::class),
            $this->make(ProjectService::class, ['notifyProjectUsers' => fn (): null => null]),
            $tickets,
            $this->make(LanguageCore::class),
            $this->allModulesOn(),
        );
        $service->setPermissionService($this->allowingPermissions());

        try {
            $service->updateIdeaItem(['itemId' => 5, 'box' => 'idea', 'description' => 'Edited', 'status' => 'idea', 'data' => '', 'tags' => '', 'canvasId' => 3, 'milestoneId' => '', 'newMilestone' => 'Launch'], 9, self::SESSION_USER);
            $this->fail('Expected the refused milestone to be reported.');
        } catch (ValidationException $e) {
            $this->assertSame('refused', $e->getClientMessage());
        }

        $this->assertSame('Edited', $saved['description'] ?? null);
    }

    public function test_an_updated_idea_keeps_line_breaks_and_lists(): void
    {
        $edited = [];
        $service = $this->makeService(
            ideasRepo: $this->ideaRepoInProject9(['editCanvasItem' => function (array $item) use (&$edited): void {
                $edited[] = $item['data'];
            }]),
            language: $this->make(LanguageCore::class, ['__' => fn ($key) => $key]),
            projects: $this->make(ProjectService::class, ['notifyProjectUsers' => fn (): null => null]),
        );
        $update = fn (string $data): int => $service->updateIdeaItem(['itemId' => 5, 'box' => 'idea', 'description' => 'x', 'status' => 'idea', 'data' => $data, 'tags' => '', 'canvasId' => 3, 'milestoneId' => ''], 9, self::SESSION_USER);

        $update("Monthly.\n- short\n- useful");
        $update('<p>From the editor</p>');
        $update('');

        $this->assertStringContainsString('<li>short</li>', $edited[0]);
        $this->assertStringContainsString('<li>useful</li>', $edited[0]);
        $this->assertSame('<p>From the editor</p>', $edited[1], 'editor HTML is kept as is');
        $this->assertSame('', $edited[2]);
    }

    public function test_a_comment_on_someone_elses_idea_names_the_ideas_author_as_involved(): void
    {
        // The notification's entity is the comment; push and "My work" need the idea's author.
        $sent = null;
        $service = $this->makeService(
            ideasRepo: $this->ideaRepoInProject9([
                'getSingleCanvasItem' => fn (): array => ['id' => 5, 'canvasId' => 3, 'box' => 'idea', 'author' => 8],
            ]),
            commentsRepo: $this->make(CommentRepository::class, ['addComment' => fn (): string => '41']),
            language: $this->make(LanguageCore::class, ['__' => fn ($key): string => '%s '.$key]),
            projects: $this->make(ProjectService::class, [
                'notifyProjectUsers' => function ($notification) use (&$sent): void {
                    $sent = $notification;
                },
            ]),
        );

        $service->addIdeaComment('Love it', 5, 0, 9, self::SESSION_USER);

        $this->assertSame([8], $sent?->involvedUserIds);
    }

    public function test_create_idea_item_is_denied_without_create(): void
    {
        $service = $this->makeService(ideasRepo: $this->ideaRepoInProject9(), perms: $this->denyingPermissions());

        $this->expectException(AuthorizationException::class);

        $service->createIdeaItem(['box' => 'idea', 'description' => 'x', 'status' => 'idea', 'data' => '', 'canvasId' => 3], 9, self::SESSION_USER);
    }

    public function test_create_board_is_denied_without_create(): void
    {
        $service = $this->makeService(perms: $this->denyingPermissions());

        $this->expectException(AuthorizationException::class);

        $service->createBoard('New board', 9, self::SESSION_USER);
    }

    public function test_update_board_is_denied_without_edit(): void
    {
        $service = $this->makeService(ideasRepo: $this->ideaRepoInProject9(), perms: $this->denyingPermissions());

        $this->expectException(AuthorizationException::class);

        $service->updateBoard(3, 'Renamed');
    }

    public function test_update_board_fails_closed_for_unknown_board(): void
    {
        $updated = false;
        $repo = $this->make(IdeasRepository::class, [
            'getSingleCanvas' => fn (): array => [],
            'updateCanvas' => function () use (&$updated): int {
                $updated = true;

                return 1;
            },
        ]);

        $this->assertFalse($this->makeService(ideasRepo: $repo)->updateBoard(999, 'Renamed'));
        $this->assertFalse($updated, 'A non-idea/unknown board id must never reach the repo update');
    }

    public function test_delete_canvas_is_denied_and_does_not_delete(): void
    {
        $repo = $this->ideaRepoInProject9([
            'deleteCanvas' => function (): never {
                throw new \RuntimeException('delete must not run when denied');
            },
        ]);
        $service = $this->makeService(ideasRepo: $repo, perms: $this->denyingPermissions());

        $this->expectException(AuthorizationException::class);

        $service->deleteCanvas(3);
    }

    public function test_delete_canvas_item_is_denied_and_does_not_delete(): void
    {
        $repo = $this->ideaRepoInProject9([
            'delCanvasItem' => function (): never {
                throw new \RuntimeException('delete must not run when denied');
            },
        ]);
        $service = $this->makeService(ideasRepo: $repo, perms: $this->denyingPermissions());

        $this->expectException(AuthorizationException::class);

        $service->deleteCanvasItem(5);
    }

    // ---------------------------------------------------------------------
    // Batch mutators reject (return false) without writing.
    // ---------------------------------------------------------------------

    public function test_reorder_ideas_rejects_batch_when_cannot_edit(): void
    {
        $sorted = false;
        $repo = $this->ideaRepoInProject9([
            'updateIdeaSorting' => function () use (&$sorted): bool {
                $sorted = true;

                return true;
            },
        ]);
        $service = $this->makeService(ideasRepo: $repo, perms: $this->denyingPermissions());

        $this->assertFalse($service->reorderIdeas([['id' => 5, 'sortIndex' => 1]]));
        $this->assertFalse($sorted, 'A denied batch must never reach the repo sort');
    }

    public function test_bulk_update_status_rejects_batch_when_cannot_edit(): void
    {
        $repo = $this->ideaRepoInProject9(['bulkUpdateIdeaStatus' => fn (): bool => true]);
        $service = $this->makeService(ideasRepo: $repo, perms: $this->denyingPermissions());

        $this->assertFalse($service->bulkUpdateStatus(['done' => 'item[]=5']));
    }

    // ---------------------------------------------------------------------
    // Comment delete: author allowed; non-author requires moderation.
    // ---------------------------------------------------------------------

    public function test_remove_idea_comment_allows_the_author_without_moderation(): void
    {
        $deleted = null;
        $commentsRepo = $this->make(CommentRepository::class, [
            'getComment' => fn (): array => ['id' => 1, 'userId' => self::SESSION_USER, 'moduleId' => 5],
            'deleteComment' => function ($id) use (&$deleted): bool {
                $deleted = $id;

                return true;
            },
        ]);
        // Denying engine proves the author path does NOT require comments.moderate.
        $service = $this->makeService(ideasRepo: $this->ideaRepoInProject9(), commentsRepo: $commentsRepo, perms: $this->denyingPermissions());

        $service->removeIdeaComment(1);

        $this->assertSame(1, $deleted);
    }

    public function test_remove_idea_comment_denies_non_author_without_moderation(): void
    {
        $commentsRepo = $this->make(CommentRepository::class, [
            'getComment' => fn (): array => ['id' => 1, 'userId' => 7, 'moduleId' => 5],
            'deleteComment' => function (): bool {
                throw new \RuntimeException('delete must not run when moderation is denied');
            },
        ]);
        $service = $this->makeService(ideasRepo: $this->ideaRepoInProject9(), commentsRepo: $commentsRepo, perms: $this->denyingPermissions());

        $this->expectException(AuthorizationException::class);

        $service->removeIdeaComment(1);
    }

    // ---------------------------------------------------------------------
    // Fail-closed on a non-resolving (non-idea) id: never authorize against a null project, never
    // fall back to the caller-supplied project. (A null project here means "not an idea entity".)
    // ---------------------------------------------------------------------

    public function test_get_idea_comments_fails_closed_for_non_idea_entity(): void
    {
        $fetched = false;
        $repo = $this->make(IdeasRepository::class, ['getSingleCanvasItem' => fn (): bool => false]);
        $commentsRepo = $this->make(CommentRepository::class, [
            'getComments' => function () use (&$fetched): array {
                $fetched = true;

                return [];
            },
        ]);
        // Denying engine: if it reached authorize(VIEW, null) it would throw; fail-closed returns [] first.
        $service = $this->makeService(ideasRepo: $repo, commentsRepo: $commentsRepo, perms: $this->denyingPermissions());

        $this->assertSame([], $service->getIdeaComments('ticket', 123));
        $this->assertFalse($fetched, 'A non-idea entity must short-circuit before the comment read');
    }

    public function test_create_idea_item_fails_closed_for_non_idea_board(): void
    {
        $created = false;
        $repo = $this->make(IdeasRepository::class, [
            'getSingleCanvas' => fn (): array => [], // canvasId is not an idea board
            'addCanvasItem' => function () use (&$created): string {
                $created = true;

                return '1';
            },
        ]);
        $service = $this->makeService(ideasRepo: $repo);

        $this->assertSame(0, $service->createIdeaItem(['box' => 'idea', 'description' => 'x', 'status' => 'idea', 'data' => '', 'canvasId' => 999], 9, self::SESSION_USER));
        $this->assertFalse($created, 'A non-idea board canvasId must never create an item against the caller project');
    }

    public function test_add_idea_comment_fails_closed_for_non_idea_item(): void
    {
        $added = false;
        $repo = $this->make(IdeasRepository::class, ['getSingleCanvasItem' => fn (): bool => false]);
        $commentsRepo = $this->make(CommentRepository::class, [
            'addComment' => function () use (&$added): string {
                $added = true;

                return '1';
            },
        ]);
        $service = $this->makeService(ideasRepo: $repo, commentsRepo: $commentsRepo);

        $this->assertFalse($service->addIdeaComment('hi', 999, 0, 9, self::SESSION_USER));
        $this->assertFalse($added, 'A non-idea item must never receive a comment against the caller project');
    }

    /**
     * addIdeaComment became reachable over JSON-RPC with the union-type fix (#3754), so the
     * caller-supplied author and project must not be used: the comment is the session user's and
     * notifications go to the idea's real project.
     */
    public function test_add_idea_comment_uses_the_session_author_and_the_items_real_project(): void
    {
        $writtenAuthor = null;
        $notifiedProject = null;
        $commentsRepo = $this->make(CommentRepository::class, [
            'addComment' => function ($values) use (&$writtenAuthor): string {
                $writtenAuthor = $values['userId'];

                return '7';
            },
        ]);
        $projects = $this->make(ProjectService::class, [
            'notifyProjectUsers' => function ($notification) use (&$notifiedProject): void {
                $notifiedProject = $notification->projectId;
            },
        ]);
        $service = $this->makeService(ideasRepo: $this->ideaRepoInProject9(), commentsRepo: $commentsRepo, projects: $projects);

        $service->addIdeaComment('hi', 5, 0, 1234, 999);

        $this->assertSame(self::SESSION_USER, $writtenAuthor);
        $this->assertSame(9, $notifiedProject);
    }

    public function test_remove_idea_comment_fails_closed_for_non_author_non_idea_comment(): void
    {
        $deleted = false;
        $repo = $this->make(IdeasRepository::class, ['getSingleCanvasItem' => fn (): bool => false]);
        $commentsRepo = $this->make(CommentRepository::class, [
            'getComment' => fn (): array => ['id' => 1, 'userId' => 7, 'moduleId' => 999],
            'deleteComment' => function () use (&$deleted): bool {
                $deleted = true;

                return true;
            },
        ]);
        // Allowing engine: proves the refusal is the fail-closed null guard, not a denied authorize.
        $service = $this->makeService(ideasRepo: $repo, commentsRepo: $commentsRepo, perms: $this->allowingPermissions());

        $service->removeIdeaComment(1);

        $this->assertFalse($deleted, 'A non-author comment on a non-idea item must not be deleted');
    }

    // ---------------------------------------------------------------------
    // Relocation / mass-assignment fences (Copilot review): the incoming canvasId/params can move
    // an item to another board, so the target board's project must also be authorized.
    // ---------------------------------------------------------------------

    public function test_patch_idea_item_strips_relocation_and_identity_fields(): void
    {
        // patchCanvasItem updates any column it receives; canvasId/id/author must be stripped so a
        // caller can't relocate the item to another board/project or rewrite its identity.
        $patched = null;
        $repo = $this->ideaRepoInProject9([
            'patchCanvasItem' => function ($id, $params) use (&$patched): bool {
                $patched = $params;

                return true;
            },
        ]);
        $service = $this->makeService(ideasRepo: $repo);

        $service->patchIdeaItem(5, ['status' => 'done', 'canvasId' => 999, 'id' => 1, 'author' => 7]);

        $this->assertArrayNotHasKey('canvasId', $patched);
        $this->assertArrayNotHasKey('id', $patched);
        $this->assertArrayNotHasKey('author', $patched);
        $this->assertSame('done', $patched['status'], 'Legitimate fields still pass through');
    }

    public function test_update_idea_item_denies_relocation_to_a_foreign_board(): void
    {
        // Item lives in project 9 (board 3); the edit's canvasId points at board 99 in project 7.
        // The user may edit project 9 but NOT project 7 -> the relocation is denied before the write.
        $repo = $this->make(IdeasRepository::class, [
            'getSingleCanvasItem' => fn (): array => ['id' => 5, 'canvasId' => 3, 'box' => 'idea'],
            'getSingleCanvas' => fn ($id): array => $id === 99 ? [['projectId' => 7]] : [['projectId' => 9]],
            'editCanvasItem' => function (): never {
                throw new \RuntimeException('relocation must be blocked before the write');
            },
        ]);
        $perms = $this->make(PermissionService::class, [
            'authorize' => function (string $p, ?int $projectId = null): void {
                if ($projectId === 7) {
                    throw new AuthorizationException;
                }
            },
            'currentUserCan' => fn (): bool => true,
        ]);
        $service = $this->makeService(ideasRepo: $repo, perms: $perms);

        $this->expectException(AuthorizationException::class);

        $service->updateIdeaItem(['itemId' => 5, 'box' => 'idea', 'description' => 'x', 'status' => 'idea', 'data' => '', 'tags' => '', 'canvasId' => 99, 'milestoneId' => ''], 9, self::SESSION_USER);
    }

    public function test_update_idea_item_fails_closed_when_target_board_is_not_an_idea_board(): void
    {
        $edited = false;
        $repo = $this->make(IdeasRepository::class, [
            'getSingleCanvasItem' => fn (): array => ['id' => 5, 'canvasId' => 3, 'box' => 'idea'],
            'getSingleCanvas' => fn ($id): array => $id === 3 ? [['projectId' => 9]] : [], // target 99 -> not an idea board
            'editCanvasItem' => function () use (&$edited): void {
                $edited = true;
            },
        ]);
        $service = $this->makeService(ideasRepo: $repo);

        $this->assertSame(0, $service->updateIdeaItem(['itemId' => 5, 'box' => 'idea', 'description' => 'x', 'status' => 'idea', 'data' => '', 'tags' => '', 'canvasId' => 99, 'milestoneId' => ''], 9, self::SESSION_USER));
        $this->assertFalse($edited, 'A non-idea target board must never receive the relocated item');
    }

    public function test_idea_polling_skips_projects_with_ideas_switched_off(): void
    {
        // Polling without a projectId authorizes against the session project, so the service
        // filters by each idea's own project.
        $registry = new ModuleRegistry;
        $registry->register(new Module(id: 'ideas', title: 'Ideas', routes: ['ideas'], permissionDomain: 'ideas'));
        $store = $this->makeEmpty(StoresProjectModules::class, [
            'getModuleOverrides' => fn (int $projectId): array => $projectId === 5 ? ['ideas' => false] : [],
        ]);

        $repo = $this->make(IdeasRepository::class, [
            'getAllIdeas' => fn (): array => [
                ['id' => 1, 'projectId' => 5, 'created' => null, 'modified' => '2026-10-17 10:00:00'],
                ['id' => 2, 'projectId' => 6, 'created' => null, 'modified' => '2026-10-17 10:00:00'],
            ],
        ]);

        $service = new IdeaService(
            $repo,
            $this->make(CommentRepository::class),
            $this->make(ProjectService::class),
            $this->make(TicketService::class),
            $this->make(LanguageCore::class),
            new ProjectModules($registry, $store),
        );
        $service->setPermissionService($this->allowingPermissions());

        $ideas = $service->pollForNewIdeas();

        $this->assertSame([0], array_keys($ideas), 'stays a list, so JSON-RPC returns an array');
        $this->assertSame(2, $ideas[0]['id']);
        $this->assertSame(['2-2026-10-17 10:00:00'], array_column($service->pollForUpdatedIdeas(), 'id'));
    }
}
