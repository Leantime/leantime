<?php

namespace Unit\app\Domain\Goalcanvas\Services;

use Codeception\Stub\Expected;
use Leantime\Core\Auth\Permissions\GuardedServices;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Modules\Contracts\StoresProjectModules;
use Leantime\Core\Modules\Module;
use Leantime\Core\Modules\ModuleRegistry;
use Leantime\Core\Modules\ProjectModules;
use Leantime\Domain\Goalcanvas\Permissions\GoalcanvasPermissions;
use Leantime\Domain\Goalcanvas\Repositories\Goalcanvas as GoalcanvaRepository;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas as GoalcanvasService;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Unit\TestCase;

/**
 * Unit tests for the Goalcanvas service:
 *  - progress math: goalProgress is (currentValue - startValue) / (endValue - startValue) * 100,
 *    clamped to 0..100, and child-goal value aggregation for linkAndReport goals;
 *  - the fail-closed by-id board/item CRUD chokepoint (every by-id op resolves the entity's real
 *    project via the inherited resolvers, scoped to the "goalcanvas" type, and authorizes a
 *    goals.* verb — reads soft-deny without loading, writes throw without writing).
 */
final class GoalcanvasServiceTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private function allowingPermissions(): PermissionService
    {
        return $this->make(PermissionService::class, [
            'authorize' => fn (): null => null,
            'currentUserCan' => fn (): bool => true,
        ]);
    }

    private function service(GoalcanvaRepository $repo, ?PermissionService $perms = null, ?ProjectService $projects = null): GoalcanvasService
    {
        $service = new GoalcanvasService($repo, $projects ?? $this->projectsWithAccess([]), $this->allModulesOn());
        $service->setPermissionService($perms ?? $this->allowingPermissions());

        return $service;
    }

    /** A Projects service granting access to exactly the given project ids. */
    private function projectsWithAccess(array $projectIds): ProjectService
    {
        return $this->make(ProjectService::class, [
            'getProjectsUserHasAccessTo' => fn (): array => array_map(static fn ($id): array => ['id' => $id], $projectIds),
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

    /**
     * A repo where goal #7 lives in project 9 and returns the given milestone
     * chip rows from getMilestonesForGoals.
     */
    private function goalRepoWithMilestones(array $milestones, int $projectId = 9): GoalcanvaRepository
    {
        return $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (...$args): int => $projectId,
            'getCanvasItemProjectIds' => fn (...$args): array => [7 => (int) $projectId],
            'getMilestonesForGoals' => fn (...$args): array => [7 => $milestones],
        ]);
    }

    private function milestone(int $id, string $statusType, int $percentDone, ?string $from, ?string $to, int $projectId = 9): array
    {
        return [
            'id' => $id, 'headline' => "MS $id", 'color' => '#ccc', 'projectId' => $projectId,
            'editFrom' => $from, 'editTo' => $to, 'status' => 3, 'statusType' => $statusType,
            'percentDone' => $percentDone,
        ];
    }

    public function test_computes_goal_progress_as_percentage_of_range(): void
    {
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasProjectId' => fn (): int => 9,
            'getMilestonesForGoals' => fn (): array => [],
            'getCanvasItemsById' => fn (): array => [
                ['id' => 1, 'setting' => 'linkonly', 'startValue' => 0.0, 'endValue' => 100.0, 'currentValue' => 50.0],
            ],
        ]);

        $goals = $this->service($repo)->getCanvasItemsById(1);

        $this->assertEqualsWithDelta(50, $goals[0]['goalProgress'], 0.01);
    }

    public function test_clamps_progress_between_zero_and_one_hundred(): void
    {
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasProjectId' => fn (): int => 9,
            'getMilestonesForGoals' => fn (): array => [],
            'getCanvasItemsById' => fn (): array => [
                ['id' => 1, 'setting' => 'linkonly', 'startValue' => 0.0, 'endValue' => 100.0, 'currentValue' => 150.0],
                ['id' => 2, 'setting' => 'linkonly', 'startValue' => 0.0, 'endValue' => 100.0, 'currentValue' => -20.0],
            ],
        ]);

        $goals = $this->service($repo)->getCanvasItemsById(1);

        $this->assertSame(100, $goals[0]['goalProgress']);
        $this->assertSame(0, $goals[1]['goalProgress']);
    }

    public function test_zero_range_yields_zero_progress(): void
    {
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasProjectId' => fn (): int => 9,
            'getMilestonesForGoals' => fn (): array => [],
            'getCanvasItemsById' => fn (): array => [
                ['id' => 1, 'setting' => 'linkonly', 'startValue' => 50.0, 'endValue' => 50.0, 'currentValue' => 50.0],
            ],
        ]);

        $goals = $this->service($repo)->getCanvasItemsById(1);

        $this->assertSame(0, $goals[0]['goalProgress']);
    }

    public function test_child_goal_reporting_sums_by_setting(): void
    {
        // linkonly children contribute their own currentValue; linkAndReport
        // children contribute their rolled-up childCurrentValue.
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): int => 9,
            'getCanvasItemsByKPI' => fn (): array => [
                ['id' => 2, 'setting' => 'linkonly', 'currentValue' => 10.0, 'childCurrentValue' => 999.0],
                ['id' => 3, 'setting' => 'linkAndReport', 'currentValue' => 0.0, 'childCurrentValue' => 5.0],
            ],
        ]);

        $sum = $this->service($repo)->getChildGoalsForReporting(1);

        $this->assertEqualsWithDelta(15.0, $sum, 0.01);
    }

    public function test_child_goal_reporting_counts_a_linkonly_goal_once_whatever_its_own_children(): void
    {
        // The KPI query returns one row per (linked goal, goal linked to it). A linkonly goal with
        // two goals under it comes back twice but its own value counts once; a linkAndReport goal
        // contributes each of its children.
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): int => 9,
            'getCanvasItemsByKPI' => fn (): array => [
                ['id' => 2, 'setting' => 'linkonly', 'currentValue' => 10.0, 'childId' => 20, 'childCurrentValue' => 1.0],
                ['id' => 2, 'setting' => 'linkonly', 'currentValue' => 10.0, 'childId' => 21, 'childCurrentValue' => 2.0],
                ['id' => 3, 'setting' => 'linkAndReport', 'currentValue' => 0.0, 'childId' => 30, 'childCurrentValue' => 4.0],
                ['id' => 3, 'setting' => 'linkAndReport', 'currentValue' => 0.0, 'childId' => 31, 'childCurrentValue' => 5.0],
            ],
        ]);

        $sum = $this->service($repo)->getChildGoalsForReporting(1);

        $this->assertEqualsWithDelta(19.0, $sum, 0.01);
    }

    // ---------------------------------------------------------------------
    // Fail-closed by-id board/item CRUD chokepoint.
    // ---------------------------------------------------------------------

    public function test_get_canvas_items_returns_empty_for_foreign_board_without_loading(): void
    {
        $loaded = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasProjectId' => fn (): null => null,
            'getCanvasItemsById' => function () use (&$loaded): array {
                $loaded++;

                return [['id' => 1]];
            },
        ]);

        $this->assertSame([], $this->service($repo)->getCanvasItemsById(999));
        $this->assertSame(0, $loaded, 'A foreign/unknown board must not have its goals read');
    }

    public function test_child_goal_reporting_returns_zero_for_foreign_parent(): void
    {
        $loaded = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): null => null,
            'getCanvasItemsByKPI' => function () use (&$loaded): array {
                $loaded++;

                return [];
            },
        ]);

        $this->assertSame(0, $this->service($repo)->getChildGoalsForReporting(999));
        $this->assertSame(0, $loaded, 'A foreign/unknown parent goal must not have its children read');
    }

    public function test_get_goal_item_soft_denies_when_view_not_permitted(): void
    {
        $loaded = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): int => 9,
            'getSingleCanvasItem' => function () use (&$loaded): array {
                $loaded++;

                return ['id' => 1];
            },
        ]);

        $perms = $this->make(PermissionService::class, ['currentUserCan' => fn (): bool => false]);

        $this->assertFalse($this->service($repo, $perms)->getGoalItem(1));
        $this->assertSame(0, $loaded, 'An unauthorized item returns false without loading (no oracle)');
    }

    public function test_update_goal_item_resolves_project_from_item_id_not_payload_canvas_id(): void
    {
        $resolvedItemId = null;
        $wrote = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => function ($id) use (&$resolvedItemId): int {
                $resolvedItemId = $id;

                return 9;
            },
            'editCanvasItem' => function () use (&$wrote): void {
                $wrote++;
            },
        ]);

        $this->service($repo)->updateGoalItem(['itemId' => 42, 'canvasId' => 9999, 'description' => 'x']);

        $this->assertSame(42, $resolvedItemId, 'Project resolved from itemId, not the payload canvasId');
        $this->assertSame(1, $wrote);
    }

    public function test_update_goal_item_rejects_an_array_item_id_and_writes_the_authorized_id(): void
    {
        $writtenIds = [];
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): int => 9,
            'editCanvasItem' => function ($values) use (&$writtenIds): void {
                $writtenIds[] = [$values['itemId'], $values['id']];
            },
        ]);

        try {
            $this->service($repo)->updateGoalItem(['itemId' => [77], 'description' => 'x']);
            $this->fail('An array item id must be rejected');
        } catch (AuthorizationException) {
            $this->assertSame([], $writtenIds);
        }

        $this->service($repo)->updateGoalItem(['itemId' => '42', 'id' => 77, 'description' => 'x']);
        $this->assertSame([[42, 42]], $writtenIds, 'The write must target exactly the authorized id');
    }

    public function test_patch_goal_item_throws_and_never_writes_for_unresolved_item(): void
    {
        $patched = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): null => null,
            'patchCanvasItem' => function () use (&$patched): bool {
                $patched++;

                return true;
            },
        ]);

        try {
            $this->service($repo)->patchGoalItem(5, ['status' => 'x']);
            $this->fail('Expected AuthorizationException');
        } catch (AuthorizationException) {
        }
        $this->assertSame(0, $patched);
    }

    public function test_delete_goal_item_throws_and_never_deletes_for_unresolved_item(): void
    {
        $deleted = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): null => null,
            'delCanvasItem' => function () use (&$deleted): void {
                $deleted++;
            },
        ]);

        try {
            $this->service($repo)->deleteGoalItem(5);
            $this->fail('Expected AuthorizationException');
        } catch (AuthorizationException) {
        }
        $this->assertSame(0, $deleted);
    }

    public function test_create_goal_item_throws_and_never_inserts_for_unknown_board(): void
    {
        $inserted = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasProjectId' => fn (): null => null,
            'addCanvasItem' => function () use (&$inserted): string {
                $inserted++;

                return '1';
            },
        ]);

        try {
            $this->service($repo)->createGoalItem(['canvasId' => 9999, 'box' => 'goal']);
            $this->fail('Expected AuthorizationException');
        } catch (AuthorizationException) {
        }
        $this->assertSame(0, $inserted);
    }

    public function test_a_new_goal_starts_at_its_start_value_unless_a_current_value_is_given(): void
    {
        $saved = [];
        $save = function (array $values) use (&$saved): string {
            $saved[] = $values['currentValue'];

            return '0';
        };
        $service = $this->service($this->make(GoalcanvaRepository::class, [
            'getCanvasProjectId' => fn (): int => 7,
            'addCanvasItem' => $save,
            'createGoal' => $save,
        ]));

        foreach (['createGoalItem', 'createGoal'] as $create) {
            $service->$create(['canvasId' => 9, 'box' => 'goal', 'startValue' => '40', 'currentValue' => '']);
            $service->$create(['canvasId' => 9, 'box' => 'goal', 'startValue' => '40', 'currentValue' => null]);
            $service->$create(['canvasId' => 9, 'box' => 'goal', 'startValue' => '40', 'currentValue' => '0']);
            $service->$create(['canvasId' => 9, 'box' => 'goal', 'startValue' => '40', 'currentValue' => '55']);
        }

        $this->assertSame(['40', '40', '0', '55', '40', '40', '0', '55'], $saved);
    }

    public function test_create_goal_api_throws_for_unknown_board(): void
    {
        $inserted = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasProjectId' => fn (): null => null,
            'createGoal' => function () use (&$inserted): string {
                $inserted++;

                return '1';
            },
        ]);

        try {
            $this->service($repo)->createGoal(['canvasId' => 9999, 'box' => 'goal']);
            $this->fail('Expected AuthorizationException');
        } catch (AuthorizationException) {
        }
        $this->assertSame(0, $inserted);
    }

    public function test_delete_goal_board_throws_for_unresolved_board(): void
    {
        $deleted = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasProjectId' => fn (): null => null,
            'deleteCanvas' => function () use (&$deleted): void {
                $deleted++;
            },
        ]);

        try {
            $this->service($repo)->deleteGoalBoard(5);
            $this->fail('Expected AuthorizationException');
        } catch (AuthorizationException) {
        }
        $this->assertSame(0, $deleted);
    }

    public function test_update_goalboard_throws_for_unresolved_board(): void
    {
        $updated = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasProjectId' => fn (): null => null,
            'updateCanvas' => function () use (&$updated): int {
                $updated++;

                return 1;
            },
        ]);

        try {
            $this->service($repo)->updateGoalboard(['id' => 5, 'title' => 'x']);
            $this->fail('Expected AuthorizationException');
        } catch (AuthorizationException) {
        }
        $this->assertSame(0, $updated);
    }

    public function test_merge_goal_board_requires_both_boards_to_resolve(): void
    {
        $merged = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasProjectId' => fn ($id): ?int => $id === 1 ? 9 : null,
            'mergeCanvas' => function () use (&$merged): bool {
                $merged++;

                return true;
            },
        ]);

        try {
            $this->service($repo)->mergeGoalBoard(2, 1);
            $this->fail('Expected AuthorizationException');
        } catch (AuthorizationException) {
        }
        $this->assertSame(0, $merged);
    }

    public function test_merge_goal_board_into_itself_changes_nothing(): void
    {
        $merged = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasProjectId' => fn (): int => 5,
            'mergeCanvas' => function () use (&$merged): true {
                $merged++;

                return true;
            },
        ]);

        $this->assertFalse($this->service($repo)->mergeGoalBoard(2, 2));
        $this->assertTrue($this->service($repo)->mergeGoalBoard(2, 1));
        $this->assertSame(1, $merged);
    }

    /**
     * getGoalBoards() answers with an empty list instead of refusing, so copy and merge must refuse
     * on their own: someone who can't see the board, and someone who can only look at it.
     */
    public function test_copy_and_merge_refuse_someone_without_the_right(): void
    {
        $written = 0;
        $write = function () use (&$written): int {
            return ++$written;
        };
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasProjectId' => fn (): int => 5,
            'copyCanvas' => $write,
            'mergeCanvas' => fn (): bool => $write() > 0,
        ]);
        $onlyLooking = $this->make(PermissionService::class, [
            'authorize' => function (string $permission): void {
                if ($permission !== GoalcanvasPermissions::VIEW) {
                    throw new AuthorizationException;
                }
            },
            'currentUserCan' => fn (string $permission): bool => $permission === GoalcanvasPermissions::VIEW,
        ]);

        foreach (['no access' => $this->denyingPermissions(), 'only looking' => $onlyLooking] as $who => $permissions) {
            $service = $this->service($repo, $permissions);
            foreach (['copy' => fn (): int => $service->copyGoalBoard(2, 5, 1, 'Copy'), 'merge' => fn (): bool => $service->mergeGoalBoard(2, 1)] as $what => $action) {
                try {
                    $action();
                    $this->fail("$what should refuse: $who");
                } catch (AuthorizationException) {
                }
            }
        }
        $this->assertSame(0, $written);
    }

    public function test_copy_goal_board_throws_when_source_unresolved(): void
    {
        $copied = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasProjectId' => fn (): null => null,
            'copyCanvas' => function () use (&$copied): int {
                $copied++;

                return 1;
            },
        ]);

        try {
            $this->service($repo)->copyGoalBoard(5, 7, 1, 'Copy');
            $this->fail('Expected AuthorizationException');
        } catch (AuthorizationException) {
        }
        $this->assertSame(0, $copied);
    }

    // ---------------------------------------------------------------------
    // Dual-write: syncing tracked_by edges from a single milestoneId write.
    // ---------------------------------------------------------------------

    /**
     * Build a repo whose edge writers record into $added / $removed (passed by
     * reference), so a test can assert exactly which links were created/removed.
     *
     * @param  array<int, int>  $currentEdges  Milestone ids the goal is already linked to
     * @param  array<string, callable>  $extraStubs  Extra repo method stubs (the write path)
     * @param  array<int, array{0:int,1:int}>  $added  Receives [goalId, milestoneId] per add
     * @param  array<int, int>  $removed  Receives milestoneId per remove
     */
    private function edgeRepo(array $currentEdges, array $extraStubs, array &$added, array &$removed): GoalcanvaRepository
    {
        return $this->make(GoalcanvaRepository::class, array_merge([
            'getCanvasProjectId' => fn (): int => 9,
            'getCanvasItemProjectId' => fn (): int => 9,
            'getMilestoneIdsForGoal' => fn (): array => $currentEdges,
            'addGoalMilestoneLink' => function ($goalId, $milestoneId, $userId) use (&$added): bool {
                // $userId is required (no default) so the tests fail loudly if
                // production ever stops passing the author argument.
                $added[] = [(int) $goalId, (int) $milestoneId];

                return true;
            },
            'removeGoalMilestoneLink' => function ($goalId, $milestoneId) use (&$removed): bool {
                $removed[] = (int) $milestoneId;

                return true;
            },
        ], $extraStubs));
    }

    public function test_create_goal_links_milestone_edge_when_milestone_id_present(): void
    {
        $added = [];
        $removed = [];
        $repo = $this->edgeRepo([], ['createGoal' => fn (): string => '50'], $added, $removed);

        $this->service($repo)->createGoal(['canvasId' => 9, 'milestoneId' => 42]);

        $this->assertSame([[50, 42]], $added, 'The new goal is linked to the given milestone');
        $this->assertSame([], $removed);
    }

    public function test_create_goal_item_links_milestone_edge_when_milestone_id_present(): void
    {
        $added = [];
        $removed = [];
        $repo = $this->edgeRepo([], ['addCanvasItem' => fn (): string => '50'], $added, $removed);

        $this->service($repo)->createGoalItem(['canvasId' => 9, 'box' => 'goal', 'milestoneId' => 42]);

        $this->assertSame([[50, 42]], $added, 'A new goal item is linked to the given milestone');
        $this->assertSame([], $removed);
    }

    public function test_update_goal_item_links_milestone_edge_when_milestone_id_present(): void
    {
        $added = [];
        $removed = [];
        $repo = $this->edgeRepo([], ['editCanvasItem' => fn (): null => null], $added, $removed);

        $this->service($repo)->updateGoalItem(['itemId' => 7, 'milestoneId' => 42]);

        $this->assertSame([[7, 42]], $added);
        $this->assertSame([], $removed);
    }

    public function test_patch_goal_item_links_milestone_edge_when_milestone_id_present(): void
    {
        $added = [];
        $removed = [];
        $repo = $this->edgeRepo([], ['patchCanvasItem' => fn (): bool => true], $added, $removed);

        $this->service($repo)->patchGoalItem(7, ['milestoneId' => 42]);

        $this->assertSame([[7, 42]], $added);
        $this->assertSame([], $removed);
    }

    public function test_patch_goal_item_skips_edge_sync_when_patch_fails(): void
    {
        $added = [];
        $removed = [];
        // patchCanvasItem returns false → the milestoneId edge sync must NOT run,
        // else the tracked_by edges would drift from the (unchanged) column.
        $repo = $this->edgeRepo([], ['patchCanvasItem' => fn (): bool => false], $added, $removed);

        $result = $this->service($repo)->patchGoalItem(7, ['milestoneId' => 42]);

        $this->assertFalse($result);
        $this->assertSame([], $added, 'no edge added when the underlying patch failed');
        $this->assertSame([], $removed);
    }

    public function test_patch_goal_item_ignores_non_numeric_milestone_id(): void
    {
        $added = [];
        $removed = [];
        $repo = $this->edgeRepo([], ['patchCanvasItem' => fn (): bool => true], $added, $removed);

        // '42abc' must not cast to milestone edge 42.
        $this->service($repo)->patchGoalItem(7, ['milestoneId' => '42abc']);

        $this->assertSame([], $added, 'a non-numeric milestoneId creates no edge');
        $this->assertSame([], $removed);
    }

    public function test_delete_goal_item_removes_all_edges_on_successful_delete(): void
    {
        $deleted = 0;
        $cleared = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): int => 9,
            'delCanvasItem' => function () use (&$deleted): void {
                $deleted++;
            },
            'removeAllGoalMilestoneLinks' => function ($goalId) use (&$cleared): bool {
                $cleared = (int) $goalId;

                return true;
            },
        ]);

        $this->service($repo)->deleteGoalItem(5);

        $this->assertSame(1, $deleted);
        $this->assertSame(5, $cleared, 'deleting a goal item clears its tracked_by edges');
    }

    public function test_empty_milestone_id_clears_existing_edges_without_adding(): void
    {
        $added = [];
        $removed = [];
        $repo = $this->edgeRepo([11], ['editCanvasItem' => fn (): null => null], $added, $removed);

        $this->service($repo)->updateGoalItem(['itemId' => 7, 'milestoneId' => '']);

        $this->assertSame([], $added, 'An empty milestoneId adds nothing');
        $this->assertSame([11], $removed, 'It unlinks the existing edge');
    }

    public function test_zero_milestone_id_clears_existing_edges_without_adding(): void
    {
        $added = [];
        $removed = [];
        $repo = $this->edgeRepo([11], ['patchCanvasItem' => fn (): bool => true], $added, $removed);

        $this->service($repo)->patchGoalItem(7, ['milestoneId' => '0']);

        $this->assertSame([], $added, 'A "0" milestoneId adds nothing');
        $this->assertSame([11], $removed, 'It unlinks the existing edge');
    }

    public function test_unchanged_milestone_id_does_not_churn_edges(): void
    {
        $added = [];
        $removed = [];
        $repo = $this->edgeRepo([42], ['editCanvasItem' => fn (): null => null], $added, $removed);

        $this->service($repo)->updateGoalItem(['itemId' => 7, 'milestoneId' => 42]);

        $this->assertSame([], $added, 'Re-saving the same milestone neither adds');
        $this->assertSame([], $removed, 'nor removes an edge');
    }

    public function test_missing_milestone_id_key_leaves_edges_untouched(): void
    {
        // No milestoneId key at all (e.g. a description-only edit) must not
        // touch edges — the sync only runs when the key is present.
        $synced = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): int => 9,
            'editCanvasItem' => fn (): null => null,
            'getMilestoneIdsForGoal' => function () use (&$synced): array {
                $synced++;

                return [];
            },
        ]);

        $this->service($repo)->updateGoalItem(['itemId' => 7, 'description' => 'x']);

        $this->assertSame(0, $synced, 'Edge sync must not run when milestoneId is absent');
    }

    // Multi-milestone chip UI actions + report read (edge model).
    // ---------------------------------------------------------------------

    public function test_add_milestone_to_goal_authorizes_edit_and_links(): void
    {
        $linked = null;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): int => 9,
            'addGoalMilestoneLink' => function ($goalId, $milestoneId, $userId = null) use (&$linked): bool {
                $linked = [(int) $goalId, (int) $milestoneId];

                return true;
            },
        ]);

        $this->assertTrue($this->service($repo)->addMilestoneToGoal(7, 42));
        $this->assertSame([7, 42], $linked, 'The link is created against the resolved goal');
    }

    public function test_add_milestone_to_goal_throws_and_never_links_for_foreign_goal(): void
    {
        $linked = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): null => null,
            'addGoalMilestoneLink' => function () use (&$linked): bool {
                $linked++;

                return true;
            },
        ]);

        try {
            $this->service($repo)->addMilestoneToGoal(999, 42);
            $this->fail('Expected AuthorizationException');
        } catch (AuthorizationException) {
        }
        $this->assertSame(0, $linked, 'A foreign/unknown goal must not have a milestone linked');
    }

    public function test_add_milestone_to_goal_throws_and_never_links_when_edit_denied(): void
    {
        $linked = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): int => 9,
            'addGoalMilestoneLink' => function () use (&$linked): bool {
                $linked++;

                return true;
            },
        ]);

        try {
            $this->service($repo, $this->denyingPermissions())->addMilestoneToGoal(7, 42);
            $this->fail('Expected AuthorizationException');
        } catch (AuthorizationException) {
        }
        $this->assertSame(0, $linked, 'EDIT-denied on the goal project must not link');
    }

    public function test_remove_milestone_from_goal_authorizes_edit_and_unlinks(): void
    {
        $unlinked = null;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): int => 9,
            'removeGoalMilestoneLink' => function ($goalId, $milestoneId) use (&$unlinked): bool {
                $unlinked = [(int) $goalId, (int) $milestoneId];

                return true;
            },
        ]);

        $this->assertTrue($this->service($repo)->removeMilestoneFromGoal(7, 42));
        $this->assertSame([7, 42], $unlinked);
    }

    public function test_remove_milestone_from_goal_throws_and_never_unlinks_for_foreign_goal(): void
    {
        $unlinked = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): null => null,
            'removeGoalMilestoneLink' => function () use (&$unlinked): bool {
                $unlinked++;

                return true;
            },
        ]);

        try {
            $this->service($repo)->removeMilestoneFromGoal(999, 42);
            $this->fail('Expected AuthorizationException');
        } catch (AuthorizationException) {
        }
        $this->assertSame(0, $unlinked);
    }

    public function test_get_goal_milestones_returns_chips_and_summarizes_by_status(): void
    {
        // Chips carry their projectId and pass the accessible-projects strip.
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): int => 9,
            'getMilestonesForGoals' => fn (): array => [
                7 => [
                    ['id' => 1, 'headline' => 'A', 'statusType' => 'DONE', 'projectId' => 9],
                    ['id' => 2, 'headline' => 'B', 'statusType' => 'INPROGRESS', 'projectId' => 9],
                    ['id' => 3, 'headline' => 'C', 'statusType' => 'NEW', 'projectId' => 9],
                    ['id' => 4, 'headline' => 'D', 'statusType' => 'NEW', 'projectId' => 9],
                ],
            ],
        ]);

        $result = $this->service($repo, projects: $this->projectsWithAccess([9]))->getGoalMilestones(7);

        $this->assertCount(4, $result['milestones']);
        $this->assertSame(
            ['total' => 4, 'done' => 1, 'inProgress' => 1, 'notStarted' => 2],
            $result['summary'],
        );
    }

    public function test_get_goal_milestones_strips_legacy_cross_project_chips_and_counts_only_shown(): void
    {
        // Same defensive strip as the rollup reads: a legacy cross-project row
        // (milestone in project 8, caller can only access 9) must not surface
        // in the editor chips, and the summary counts what is actually shown.
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): int => 9,
            'getMilestonesForGoals' => fn (): array => [
                7 => [
                    ['id' => 1, 'headline' => 'Mine', 'statusType' => 'DONE', 'projectId' => 9],
                    ['id' => 2, 'headline' => 'Foreign', 'statusType' => 'INPROGRESS', 'projectId' => 8],
                ],
            ],
        ]);

        $result = $this->service($repo, projects: $this->projectsWithAccess([9]))->getGoalMilestones(7);

        $this->assertCount(1, $result['milestones']);
        $this->assertSame('Mine', $result['milestones'][0]['headline']);
        $this->assertSame(
            ['total' => 1, 'done' => 1, 'inProgress' => 0, 'notStarted' => 0],
            $result['summary'],
        );
    }

    public function test_get_goal_milestones_soft_denies_foreign_goal_without_loading(): void
    {
        $loaded = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): null => null,
            'getMilestonesForGoals' => function () use (&$loaded): array {
                $loaded++;

                return [];
            },
        ]);

        $result = $this->service($repo)->getGoalMilestones(999);

        $this->assertSame([], $result['milestones']);
        $this->assertSame(['total' => 0, 'done' => 0, 'inProgress' => 0, 'notStarted' => 0], $result['summary']);
        $this->assertSame(0, $loaded, 'A foreign/unknown goal must not have its milestones read (no oracle)');
    }

    public function test_get_goal_milestones_soft_denies_when_view_not_permitted(): void
    {
        $loaded = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): int => 9,
            'getMilestonesForGoals' => function () use (&$loaded): array {
                $loaded++;

                return [7 => [['id' => 1, 'headline' => 'A', 'statusType' => 'DONE']]];
            },
        ]);

        $perms = $this->make(PermissionService::class, ['currentUserCan' => fn (): bool => false]);
        $result = $this->service($repo, $perms)->getGoalMilestones(7);

        $this->assertSame([], $result['milestones']);
        $this->assertSame(0, $loaded, 'VIEW-denied returns the empty shape without loading');
    }

    public function test_get_milestones_for_goals_omits_unauthorized_goals(): void
    {
        // goal 1 lives in project 7 (VIEW allowed), goal 2 in project 8 (denied) —
        // the report-read path must present the authorized goal and drop the rest.
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectIds' => fn (): array => [1 => 7, 2 => 8],
            'getMilestonesForGoals' => fn (array $ids): array => in_array(1, $ids, true)
                ? [1 => [['id' => 10, 'headline' => 'M1', 'projectId' => 7]]]
                : [],
        ]);
        $perms = $this->make(PermissionService::class, [
            'currentUserCan' => fn (string $permission, ?int $projectId = null): bool => $projectId === 7,
        ]);

        $result = $this->service($repo, $perms, $this->projectsWithAccess([7]))->getMilestonesForGoals([1, 2]);

        $this->assertArrayHasKey(1, $result, 'authorized goal is present');
        $this->assertArrayNotHasKey(2, $result, 'unauthorized goal is omitted');
        $this->assertSame([['id' => 10, 'headline' => 'M1', 'projectId' => 7]], $result[1]);
    }

    public function test_get_goals_by_milestone_soft_denies_unknown_or_foreign_milestone(): void
    {
        // The MCP getGoalsByMilestone tool wraps this verbatim, so the service
        // itself must gate: an unknown/non-milestone id returns [] without
        // reading any goals (no oracle).
        $read = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getMilestoneProjectId' => fn (): null => null,
            'getGoalsByMilestone' => function () use (&$read): array {
                $read++;

                return [['id' => 1]];
            },
        ]);

        $this->assertSame([], $this->service($repo)->getGoalsByMilestone(999));
        $this->assertSame(0, $read, 'goals must not be read for an unresolvable milestone');
    }

    public function test_get_goals_by_milestone_soft_denies_when_view_not_permitted(): void
    {
        $read = 0;
        $repo = $this->make(GoalcanvaRepository::class, [
            'getMilestoneProjectId' => fn (): int => 8,
            'getGoalsByMilestone' => function () use (&$read): array {
                $read++;

                return [['id' => 1]];
            },
        ]);
        $perms = $this->make(PermissionService::class, ['currentUserCan' => fn (): bool => false]);

        $this->assertSame([], $this->service($repo, $perms)->getGoalsByMilestone(5));
        $this->assertSame(0, $read, 'VIEW-denied returns [] without reading goals');
    }

    public function test_get_goals_by_milestone_returns_goals_for_an_accessible_milestone(): void
    {
        $repo = $this->make(GoalcanvaRepository::class, [
            'getMilestoneProjectId' => fn (): int => 9,
            'getGoalsByMilestone' => fn (): array => [['id' => 1, 'title' => 'G']],
        ]);

        $this->assertSame(
            [['id' => 1, 'title' => 'G']],
            $this->service($repo)->getGoalsByMilestone(5)
        );
    }

    public function test_get_milestones_for_goals_is_empty_safe(): void
    {
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectIds' => fn (): array => [],
        ]);

        $this->assertSame([], $this->service($repo)->getMilestonesForGoals([]));
    }

    // ─── Milestone rollup / mobile Progress (many-to-many) ────────────────

    public function test_get_goal_rollup_aggregates_status_progress_and_span(): void
    {
        $repo = $this->goalRepoWithMilestones([
            $this->milestone(1, 'INPROGRESS', 40, '2025-01-10 00:00:00', '2025-03-01 00:00:00'),
            $this->milestone(2, 'NEW', 0, '2025-02-01 00:00:00', '2025-04-15 00:00:00'),
            $this->milestone(3, 'DONE', 100, '2024-12-01 00:00:00', '2025-01-20 00:00:00'),
        ]);

        $rollup = $this->service($repo, null, $this->projectsWithAccess([9]))->getGoalRollup(7);

        $this->assertSame(3, $rollup['total']);
        $this->assertSame(1, $rollup['done']);
        $this->assertSame(1, $rollup['inProgress']);
        $this->assertSame(1, $rollup['notStarted']);
        $this->assertSame(47, $rollup['percentComplete']); // round((40+0+100)/3)
        $this->assertSame('2024-12-01 00:00:00', $rollup['startDate']); // earliest start
        $this->assertSame('2025-04-15 00:00:00', $rollup['endDate']);   // latest due
        $this->assertSame(1, $rollup['currentMilestoneId']);            // first not-done
    }

    public function test_a_not_counted_milestone_is_listed_with_its_goal_but_not_in_its_numbers(): void
    {
        $repo = $this->goalRepoWithMilestones([
            $this->milestone(1, 'DONE', 100, '2025-01-01 00:00:00', '2025-02-01 00:00:00'),
            $this->milestone(2, 'NONE', 0, '2024-01-01 00:00:00', '2026-01-01 00:00:00'),
        ]);
        $service = $this->service($repo, null, $this->projectsWithAccess([9]));

        $rollup = $service->getGoalRollup(7);
        $this->assertSame([1, 1, 0, 100], [$rollup['total'], $rollup['done'], $rollup['notStarted'], $rollup['percentComplete']]);
        $this->assertSame('2025-02-01 00:00:00', $rollup['endDate']);

        $goal = $service->getGoalMilestones(7);
        $this->assertCount(2, $goal['milestones']);
        $this->assertSame(['total' => 1, 'done' => 1, 'inProgress' => 0, 'notStarted' => 0], $goal['summary']);
    }

    public function test_get_goal_rollup_skips_zero_sentinel_dates(): void
    {
        $repo = $this->goalRepoWithMilestones([
            $this->milestone(1, 'INPROGRESS', 50, '0000-00-00 00:00:00', '2025-05-01 00:00:00'),
            $this->milestone(2, 'NEW', 0, '2025-01-01 00:00:00', '0000-00-00 00:00:00'),
        ]);

        $rollup = $this->service($repo, null, $this->projectsWithAccess([9]))->getGoalRollup(7);

        $this->assertSame('2025-01-01 00:00:00', $rollup['startDate']); // m1 start skipped
        $this->assertSame('2025-05-01 00:00:00', $rollup['endDate']);   // m2 due skipped
    }

    public function test_get_milestones_by_goal_strips_inaccessible_project_milestones(): void
    {
        $repo = $this->goalRepoWithMilestones([
            $this->milestone(1, 'NEW', 0, null, null, projectId: 9),
            $this->milestone(2, 'NEW', 0, null, null, projectId: 99), // not accessible
        ]);

        // goal is in project 9 (VIEW ok); only project 9 is accessible.
        $list = $this->service($repo, null, $this->projectsWithAccess([9]))->getMilestonesByGoal(7);

        $this->assertCount(1, $list);
        $this->assertSame(1, $list[0]['id']);
    }

    public function test_get_milestones_by_goal_soft_denies_unauthorized_goal(): void
    {
        $repo = $this->goalRepoWithMilestones([
            $this->milestone(1, 'NEW', 0, null, null),
        ]);

        $list = $this->service($repo, $this->denyingPermissions(), $this->projectsWithAccess([9]))
            ->getMilestonesByGoal(7);

        $this->assertSame([], $list);
    }

    public function test_get_goal_rollup_returns_empty_shape_for_foreign_goal(): void
    {
        // getCanvasItemProjectId returns null (missing/foreign/wrong type) -> deny.
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): null => null,
        ]);

        $rollup = $this->service($repo)->getGoalRollup(7);

        $this->assertSame(0, $rollup['total']);
        $this->assertNull($rollup['currentMilestoneId']);
    }

    public function test_add_milestone_to_goal_does_not_unlink_others_many_to_many(): void
    {
        // Marcel's correction: a milestone can belong to multiple goals, so
        // linking it to a goal must NOT unlink it from any other goal.
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): int => 9,
            'addGoalMilestoneLink' => Expected::once(fn ($goalId, $milestoneId, $userId = null): bool => true),
            'removeMilestoneFromAllGoals' => Expected::never(),
        ]);

        $this->assertTrue($this->service($repo)->addMilestoneToGoal(7, 42));
    }

    /**
     * createGoalboard is reachable over JSON-RPC (#3755), so a caller-supplied author must not
     * be persisted: the board is attributed to the authenticated user.
     */
    public function test_create_goalboard_pins_the_author_to_the_session_user(): void
    {
        session(['userdata.id' => 42]);

        $captured = null;
        $repo = $this->make(GoalcanvaRepository::class, [
            'addCanvas' => function ($values) use (&$captured): string {
                $captured = $values;

                return '9';
            },
        ]);

        $this->service($repo)->createGoalboard(['title' => 'Q4', 'projectId' => 3, 'author' => 999]);

        $this->assertSame(42, $captured['author']);
    }

    /** Project modules where project 5 has the Goals module switched off. */
    private function goalsOffInProject5(): ProjectModules
    {
        $registry = new ModuleRegistry;
        $registry->register(new Module(id: 'goalcanvas', title: 'Goals', routes: ['goalcanvas'], permissionDomain: 'goals'));

        $store = $this->makeEmpty(StoresProjectModules::class, [
            'getModuleOverrides' => fn (int $projectId): array => $projectId === 5 ? ['goalcanvas' => false] : [],
        ]);

        return new ProjectModules($registry, $store);
    }

    public function test_goal_reads_across_projects_skip_projects_with_goals_switched_off(): void
    {
        // MCP tools call these in-process, past the permission hook, so the service filters itself.
        $repo = $this->make(GoalcanvaRepository::class, [
            'getAllAccountGoals' => fn (): array => [
                ['id' => 1, 'projectId' => 5, 'startDate' => null, 'endDate' => null, 'created' => null, 'modified' => '2026-10-17 10:00:00'],
                ['id' => 2, 'projectId' => 6, 'startDate' => null, 'endDate' => null, 'created' => null, 'modified' => '2026-10-17 10:00:00'],
            ],
            'getAllAvailableKPIs' => fn (): array => [
                ['id' => 3, 'projectId' => 5, 'description' => 'KPI in 5', 'projectName' => 'P5', 'boardTitle' => 'B'],
                ['id' => 4, 'projectId' => 6, 'description' => 'KPI in 6', 'projectName' => 'P6', 'boardTitle' => 'B'],
            ],
        ]);

        $service = new GoalcanvasService($repo, $this->projectsWithAccess([5, 6]), $this->goalsOffInProject5());
        $service->setPermissionService($this->allowingPermissions());

        $goals = $service->pollGoals();
        $this->assertSame([0], array_keys($goals), 'stays a list, so JSON-RPC returns an array');
        $this->assertSame(2, $goals[0]['id']);
        $this->assertSame([4], array_keys($service->getParentKPIs(6)));
        $this->assertSame([], $service->getParentKPIs(5));
    }

    public function test_goal_polls_keep_only_projects_where_the_caller_may_view_goals(): void
    {
        $linkedRead = [];
        $repo = $this->make(GoalcanvaRepository::class, [
            'getAllAccountGoals' => fn (): array => [
                ['id' => 1, 'projectId' => 7, 'setting' => 'linkAndReport', 'startValue' => 0, 'endValue' => 10, 'currentValue' => 0, 'startDate' => null, 'endDate' => null, 'created' => null, 'modified' => '2026-10-17 10:00:00'],
                ['id' => 2, 'projectId' => 8, 'setting' => 'linkAndReport', 'startValue' => 0, 'endValue' => 10, 'currentValue' => 0, 'startDate' => null, 'endDate' => null, 'created' => null, 'modified' => '2026-10-17 10:00:00'],
            ],
            'getCanvasItemsByKPIs' => function (array $ids) use (&$linkedRead): array {
                $linkedRead = array_merge($linkedRead, $ids);

                return [];
            },
        ]);
        $checked = [];
        $perms = $this->make(PermissionService::class, [
            'currentUserCan' => function (string $permission, ?int $projectId = null) use (&$checked): bool {
                $checked[] = $projectId;

                return $projectId === 7;
            },
        ]);
        $service = $this->service($repo, $perms, $this->projectsWithAccess([7, 8]));

        $this->assertSame([1], array_column($service->pollGoals(), 'id'));
        $this->assertSame(['1-2026-10-17 10:00:00-0'], array_column($service->pollForUpdatedGoals(), 'id'));
        $this->assertSame([1, 1], $linkedRead, 'linked goals are read only for goals the caller may view');
        $this->assertSame([7, 8, 7, 8], $checked, 'each project is checked once per poll');
    }

    public function test_linked_goals_skip_projects_with_goals_switched_off(): void
    {
        $child = fn (int $id, int $projectId, string $childId = '', int $childProjectId = 0): array => [
            'id' => $id, 'title' => "Goal $id", 'startValue' => 0, 'endValue' => 10, 'currentValue' => 5,
            'metricType' => 'number', 'boardTitle' => 'B', 'canvasId' => 1, 'projectName' => "P$projectId",
            'projectId' => $projectId,
            'childId' => $childId, 'childTitle' => "Goal $childId", 'childStartValue' => 0, 'childEndValue' => 10,
            'childCurrentValue' => 5, 'childMetricType' => 'number', 'childBoardTitle' => 'B', 'childCanvasId' => 1,
            'childProjectName' => "P$childProjectId", 'childProjectId' => $childProjectId,
        ];

        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): int => 6,
            'getCanvasItemsByKPI' => fn (): array => [
                $child(10, 6, '20', 5),   // child in an enabled project, grandchild in project 5 (off)
                $child(11, 5, '21', 6),   // child in project 5 (off): skipped with its own child
                $child(12, 6, '22', 6),
            ],
        ]);

        $service = new GoalcanvasService($repo, $this->projectsWithAccess([5, 6]), $this->goalsOffInProject5());
        $service->setPermissionService($this->allowingPermissions());

        $this->assertSame([10, 12, 22], array_keys($service->getChildrenbyKPI(1)));
    }

    public function test_child_goal_reporting_skips_projects_with_goals_switched_off(): void
    {
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): int => 6,
            'getCanvasItemsByKPI' => fn (): array => [
                ['id' => 2, 'setting' => 'linkonly', 'currentValue' => 10.0, 'projectId' => 6, 'childCurrentValue' => null, 'childProjectId' => null],
                ['id' => 3, 'setting' => 'linkonly', 'currentValue' => 100.0, 'projectId' => 5, 'childCurrentValue' => null, 'childProjectId' => null],
                ['id' => 4, 'setting' => 'linkAndReport', 'currentValue' => 0.0, 'projectId' => 6, 'childCurrentValue' => 3.0, 'childProjectId' => 6],
                ['id' => 4, 'setting' => 'linkAndReport', 'currentValue' => 0.0, 'projectId' => 6, 'childCurrentValue' => 1000.0, 'childProjectId' => 5],
            ],
        ]);

        $service = new GoalcanvasService($repo, $this->projectsWithAccess([5, 6]), $this->goalsOffInProject5());
        $service->setPermissionService($this->allowingPermissions());

        // Only the project-6 goals count: 10 (linkonly) + 3 (rolled-up grandchild in project 6).
        $this->assertEqualsWithDelta(13.0, $service->getChildGoalsForReporting(1), 0.01);
    }

    public function test_linked_goal_sums_match_the_single_sums_in_one_read(): void
    {
        $row = fn (int $parent, int $id, string $setting, float $value, int $projectId = 6, ?float $childValue = null, ?int $childProjectId = null): array => [
            'kpi' => $parent, 'id' => $id, 'setting' => $setting, 'currentValue' => $value, 'projectId' => $projectId,
            'childCurrentValue' => $childValue, 'childProjectId' => $childProjectId,
        ];
        $rows = [
            1 => [$row(1, 2, 'linkonly', 10), $row(1, 2, 'linkonly', 10), $row(1, 3, 'linkonly', 100, 5), $row(1, 4, 'linkAndReport', 0, 6, 3, 6)],
            7 => [$row(7, 8, 'linkonly', 2.5)],
        ];
        $reads = [];
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemProjectId' => fn (): int => 6,
            'getCanvasItemsByKPI' => fn ($id): array => $rows[$id] ?? [],
            'getCanvasItemsByKPIs' => function (array $ids) use (&$reads, $rows): array {
                $reads[] = $ids;

                return array_merge(...array_map(fn ($id): array => $rows[$id] ?? [], $ids));
            },
        ]);
        $service = new GoalcanvasService($repo, $this->projectsWithAccess([5, 6]), $this->goalsOffInProject5());
        $service->setPermissionService($this->allowingPermissions());

        $sums = $service->getLinkedGoalSums([1 => 6, 7 => 6, 9 => 6]);

        $this->assertSame([[1, 7, 9]], $reads);
        $this->assertEquals([1 => 13, 7 => 2.5, 9 => 0], $sums);
        foreach ($sums as $goalId => $sum) {
            $this->assertEquals($service->getChildGoalsForReporting($goalId), $sum);
        }
    }

    public function test_linked_goal_sums_are_zero_where_goals_may_not_be_seen(): void
    {
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasItemsByKPIs' => function (array $ids): array {
                $this->assertSame([1], $ids);

                return [['kpi' => 1, 'id' => 2, 'setting' => 'linkonly', 'currentValue' => 10.0, 'projectId' => 6, 'childCurrentValue' => null, 'childProjectId' => null]];
            },
        ]);
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturnCallback(fn (string $permission, ?int $projectId = null): bool => $projectId === 6);
        $service = new GoalcanvasService($repo, $this->projectsWithAccess([5, 6]), $this->goalsOffInProject5());
        $service->setPermissionService($permissions);

        $this->assertEquals([1 => 10.0, 9 => 0], $service->getLinkedGoalSums([1 => 6, 9 => 7]));
    }

    public function test_goal_lists_carry_the_progress_the_board_shows(): void
    {
        // getAllGoals (MCP) and JSON-RPC callers read pollGoals: progress must match the board,
        // including a goal that counts down and one that reports its linked goals' values.
        $goal = fn (int $id, array $values): array => $values + [
            'id' => $id, 'projectId' => 5, 'setting' => 'linkonly',
            'startDate' => null, 'endDate' => null, 'created' => null, 'modified' => '2026-12-09 10:00:00',
        ];
        $linkedValue = 4;
        $kpiQueries = [];
        $repo = $this->make(GoalcanvaRepository::class, [
            'getAllAccountGoals' => fn (): array => [
                $goal(1, ['startValue' => 0, 'currentValue' => 25, 'endValue' => 100]),
                $goal(2, ['startValue' => 100, 'currentValue' => 70, 'endValue' => 40]),
                $goal(3, ['startValue' => 0, 'currentValue' => 0, 'endValue' => 10, 'setting' => 'linkAndReport']),
                $goal(4, ['startValue' => 5, 'currentValue' => 5, 'endValue' => 5]),
                $goal(5, ['startValue' => 0, 'currentValue' => 0, 'endValue' => 20, 'setting' => 'linkAndReport']),
            ],
            'getCanvasItemsByKPIs' => function (array $ids) use (&$linkedValue, &$kpiQueries) {
                $kpiQueries[] = $ids;

                return [
                    ['id' => 30, 'kpi' => 3, 'projectId' => 5, 'setting' => 'linkonly', 'currentValue' => $linkedValue],
                    ['id' => 50, 'kpi' => 5, 'projectId' => 5, 'setting' => 'linkonly', 'currentValue' => 10],
                ];
            },
        ]);

        $goals = $this->service($repo)->pollGoals(5);
        $this->assertEqualsWithDelta(25, $goals[0]['goalProgress'], 0.01);
        $this->assertEqualsWithDelta(50, $goals[1]['goalProgress'], 0.01, 'a goal that counts down');
        $this->assertEqualsWithDelta(40, $goals[2]['goalProgress'], 0.01, 'link and report uses the linked goals');
        $this->assertSame(4, $goals[2]['currentValue'], 'as on the board, the current value is the linked goals\' sum');
        $this->assertSame(0, $goals[3]['goalProgress'], 'no range to measure');
        $this->assertEqualsWithDelta(50, $goals[4]['goalProgress'], 0.01);
        $this->assertSame([[3, 5]], $kpiQueries, 'linked goals of every reporting goal come from one query');

        $updated = $this->service($repo)->pollForUpdatedGoals(5);
        $this->assertEqualsWithDelta(25, $updated[0]['goalProgress'], 0.01);
        $this->assertSame('1-2026-12-09 10:00:00', $updated[0]['id'], 'other goals keep their usual revision');

        // A linked goal's value changes; the reporting goal itself is untouched.
        $before = $updated[2]['id'];
        $linkedValue = 6;
        $after = $this->service($repo)->pollForUpdatedGoals(5)[2]['id'];
        $this->assertNotSame($before, $after, 'a watcher sees the rolled-up change');
    }

    /**
     * Goal boards are listed with their goal counts, empty ones too, and only for a project the
     * caller may view goals in.
     */
    public function test_goal_boards_are_listed_for_a_viewable_project_only(): void
    {
        $asked = [];
        $repo = $this->make(GoalcanvaRepository::class, [
            'getAllCanvas' => function (int $projectId, string $type) use (&$asked): array {
                $asked[] = [$projectId, $type];

                return [['id' => 3, 'title' => 'Q1 targets', 'boxItems' => 0]];
            },
        ]);

        $this->assertSame([['id' => 3, 'title' => 'Q1 targets', 'boxItems' => 0]], $this->service($repo)->getGoalBoards(9));
        $this->assertSame([[9, 'goalcanvas']], $asked);

        $this->assertSame([], $this->service($repo, $this->denyingPermissions())->getGoalBoards(9));
        $this->assertSame([], $this->service($repo)->getGoalBoards(0));
        $this->assertCount(1, $asked, 'nothing is read without access or a project');
    }

    /**
     * Through the API's guard (JSON-RPC, MCP), a project with Goals switched off or without
     * goals.view answers with the empty list, not an authorization error.
     */
    public function test_guarded_goal_boards_answer_empty_without_access(): void
    {
        $repo = $this->make(GoalcanvaRepository::class, [
            'getAllCanvas' => fn (): array => [['id' => 3, 'title' => 'Q1 targets', 'boxItems' => 0]],
        ]);
        $guardedClass = GuardedServices::guardedClass(GoalcanvasService::class);
        $guarded = fn (PermissionService $perms): GoalcanvasService => tap(
            new $guardedClass($repo, $this->projectsWithAccess([]), $this->goalsOffInProject5()),
            function (GoalcanvasService $service) use ($perms): void {
                app()->instance(PermissionService::class, $perms);
                $service->setPermissionService($perms);
            }
        );

        // As in PermissionService, a switched-off module denies the module's permissions there.
        $goalsOffIn5 = $this->make(PermissionService::class, [
            'authorize' => fn (): null => null,
            'currentUserCan' => fn (string $permission, ?int $projectId = null): bool => $projectId !== 5,
        ]);
        $enforce = config('permissions.enforce');
        config(['permissions.enforce' => true]);

        try {
            $this->assertSame([], GuardedServices::scope(fn (): array => $guarded($goalsOffIn5)->getGoalBoards(5)), 'Goals switched off');
            $this->assertSame([], GuardedServices::scope(fn (): array => $guarded($this->denyingPermissions())->getGoalBoards(9)), 'no goals.view');
            $this->assertCount(1, GuardedServices::scope(fn (): array => $guarded($goalsOffIn5)->getGoalBoards(9)));
        } finally {
            config(['permissions.enforce' => $enforce]);
            app()->forgetInstance(PermissionService::class);
        }
    }
}
