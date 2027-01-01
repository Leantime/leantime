<?php

namespace Unit\app\Domain\Blueprints\Services;

use Leantime\Core\Auth\Permissions\GuardedServices;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Domain\Blueprints\Services\Blueprints;
use Leantime\Domain\Canvas\Services\Canvas;
use Unit\TestCase;

/**
 * Recent boards through the API's guard: no project, project 0 and a project the caller can't view
 * all answer with an empty list, from Blueprints and from the deprecated Canvas delegate.
 */
final class RecentBoardsGuardTest extends TestCase
{
    /** @var list<array{0: string, 1: int|null}> */
    private array $asked = [];

    private function guardedBlueprints(): Blueprints
    {
        /** @var Blueprints $blueprints */
        $blueprints = (new \ReflectionClass(GuardedServices::guardedClass(Blueprints::class)))->newInstanceWithoutConstructor();
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturnCallback(function (string $permission, ?int $projectId = null): bool {
            $this->asked[] = [$permission, $projectId];

            return false;
        });
        app()->instance(PermissionService::class, $permissions);
        $blueprints->setPermissionService($permissions);

        return $blueprints;
    }

    public function test_guarded_calls_get_an_empty_list_for_a_missing_or_unviewable_project(): void
    {
        session(['currentProject' => 3]);
        $blueprints = $this->guardedBlueprints();

        foreach ([null, 0, 9] as $projectId) {
            $this->assertSame([], GuardedServices::scope(fn (): array => $blueprints->getLastUpdatedCanvas($projectId)), 'project '.var_export($projectId, true));
        }

        $this->assertSame([['blueprints.view', 9]], $this->asked, 'only project 9 is checked, never the session project');
    }

    public function test_the_canvas_delegate_answers_the_same(): void
    {
        app()->instance(Blueprints::class, $this->guardedBlueprints());
        $canvas = (new \ReflectionClass(GuardedServices::guardedClass(Canvas::class)))->newInstanceWithoutConstructor();

        foreach ([null, 0, 9] as $projectId) {
            $this->assertSame([], GuardedServices::scope(fn () => $canvas->getLastUpdatedCanvas($projectId)));
        }
    }
}
