<?php

namespace Unit\app\Domain\Blueprints\Services;

use Codeception\Test\Feature\Stub;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Modules\Contracts\StoresProjectModules;
use Leantime\Core\Modules\Module;
use Leantime\Core\Modules\ModuleRegistry;
use Leantime\Core\Modules\ProjectModules;
use Leantime\Domain\Blueprints\Repositories\Blueprints as BlueprintsRepository;
use Leantime\Domain\Blueprints\Services\Blueprints as BlueprintsService;
use Leantime\Domain\Blueprints\Services\TemplateRegistry;
use Leantime\Domain\ContentTemplates\Services\ContentTemplateRegistry;
use Unit\TestCase;

/**
 * The Blueprints reads for assistants and the API: only the hub's types, only boards in projects
 * the caller can view with Blueprints switched on, and the same answer for a board that doesn't
 * exist as for one the caller may not see.
 */
class BlueprintsReadApiTest extends TestCase
{
    use Stub;

    /** Project 5: viewable, Blueprints on. Project 6: viewable, Blueprints off. Project 7: not viewable. */
    private function service(array $repoMethods = []): BlueprintsService
    {
        $registry = new ModuleRegistry;
        $registry->register(new Module(id: 'blueprints', title: 'Blueprints', routes: ['blueprints']));
        $store = $this->makeEmpty(StoresProjectModules::class, [
            'getModuleOverrides' => fn (int $projectId): array => $projectId === 6 ? ['blueprints' => false] : [],
        ]);

        $service = new BlueprintsService(
            $this->make(BlueprintsRepository::class, $repoMethods),
            new TemplateRegistry,
            $this->make(LanguageCore::class, ['__' => fn (string $index, string $default = '') => 'T:'.$index]),
            new ContentTemplateRegistry,
            new ProjectModules($registry, $store),
        );
        $service->setPermissionService($this->make(PermissionService::class, [
            'authorize' => fn () => null,
            'currentUserCan' => fn (string $permission, ?int $projectId = null): bool => $projectId !== 7,
        ]));

        return $service;
    }

    public function test_types_are_the_hub_types_with_their_keys(): void
    {
        $types = array_column($this->service()->getBlueprintTypes(5), null, 'type');

        $this->assertArrayHasKey('swot', $types);
        $this->assertArrayHasKey('lean', $types);
        $this->assertArrayHasKey('retros', $types);
        foreach (['lbm', 'dbm', 'sq', 'cp', 'sm', 'em'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $types, "{$hidden} is hidden in the hub");
        }

        $swot = $types['swot'];
        $this->assertSame('T:label.swotcanvas', $swot['name']);
        $this->assertSame(['swot_strengths', 'swot_weaknesses', 'swot_opportunities', 'swot_threats'], array_keys($swot['boxes']));
        $this->assertSame('T:box.swot.strengths', $swot['boxes']['swot_strengths']);
        $this->assertSame([], $swot['statuses'], 'SWOT has no statuses');
        $this->assertSame(['conclusion', 'data'], array_keys($swot['fields']), 'only active text fields');
    }

    public function test_types_are_empty_where_blueprints_are_off_or_the_project_is_not_viewable(): void
    {
        $this->assertSame([], $this->service()->getBlueprintTypes(6));
        $this->assertSame([], $this->service()->getBlueprintTypes(7));
    }

    public function test_boards_of_one_type_carry_their_type_key(): void
    {
        $asked = [];
        $service = $this->service([
            'getAllCanvas' => function (int $projectId, string $dbType) use (&$asked) {
                $asked[] = [$projectId, $dbType];

                return [['id' => 12, 'title' => 'Q1', 'description' => '', 'boxItems' => 3, 'created' => '2026-12-01 10:00:00', 'authorFirstname' => 'Ana', 'authorLastname' => 'Lee']];
            },
        ]);

        $boards = $service->getBlueprints(5, 'SWOT');

        $this->assertSame([[5, 'swotcanvas']], $asked);
        $this->assertSame([['id' => 12, 'type' => 'swot', 'typeName' => 'T:label.swotcanvas', 'title' => 'Q1', 'description' => '', 'items' => 3, 'created' => '2026-12-01 10:00:00', 'author' => 'Ana Lee']], $boards);
    }

    public function test_every_type_is_listed_without_a_type(): void
    {
        $asked = [];
        $this->service(['getAllCanvas' => function (int $projectId, string $dbType) use (&$asked) {
            $asked[] = $dbType;

            return [];
        }])->getBlueprints(5);

        $this->assertContains('swotcanvas', $asked);
        $this->assertNotContains('lbmcanvas', $asked);
        $this->assertNotContains('logicmodelcanvas', $asked);
    }

    public function test_an_unknown_or_hidden_type_is_refused_with_the_valid_types(): void
    {
        foreach (['pestle', 'lbm', 'idea'] as $type) {
            try {
                $this->service()->getBlueprints(5, $type);
                $this->fail("{$type} must be refused");
            } catch (ValidationException $e) {
                $this->assertStringContainsString("There is no Blueprints type '{$type}'.", $e->getMessage());
                $this->assertStringContainsString('swot', $e->getMessage());
            }
        }
    }

    public function test_boards_are_empty_where_blueprints_are_off_or_the_project_is_not_viewable(): void
    {
        $service = $this->service(['getAllCanvas' => fn () => [['id' => 1, 'title' => 'x']]]);

        $this->assertSame([], $service->getBlueprints(6));
        $this->assertSame([], $service->getBlueprints(7));
    }

    private function boardIn(int $projectId, string $dbType, bool $mayRead = true): array
    {
        $read = function (array $rows) use ($mayRead) {
            if (! $mayRead) {
                throw new \RuntimeException('a refused board must not be read');
            }

            return $rows;
        };

        return [
            'getCanvasType' => fn () => $dbType,
            'getCanvasProjectId' => fn (int $id, ?string $type = null) => $type === null || $type === $dbType ? $projectId : null,
            'getSingleCanvas' => fn () => $read([['id' => 12, 'title' => 'Q1', 'created' => '2026-12-01 10:00:00', 'authorFirstname' => 'Ana', 'authorLastname' => 'Lee']]),
            'getCanvasItemsById' => fn () => $read([[
                'id' => 40, 'box' => 'swot_strengths', 'description' => 'Loyal members', 'status' => '', 'relates' => 'relates_customers',
                'conclusion' => 'Renewals at 90%', 'data' => '', 'assumptions' => '', 'authorFirstname' => 'Ana', 'authorLastname' => 'Lee',
                'created' => '2026-12-01 10:00:00', 'modified' => '2026-12-02 10:00:00', 'commentCount' => 2,
            ]]),
        ];
    }

    public function test_a_board_comes_with_its_type_and_items(): void
    {
        $board = $this->service($this->boardIn(5, 'swotcanvas'))->getBlueprint(12);

        $this->assertSame(['id' => 12, 'title' => 'Q1', 'projectId' => 5, 'created' => '2026-12-01 10:00:00', 'author' => 'Ana Lee'], $board['board']);
        $this->assertSame('swot', $board['type']['type']);
        $this->assertSame(40, $board['items'][0]['id']);
        $this->assertSame('Loyal members', $board['items'][0]['description']);
        $this->assertSame('relates_customers', $board['items'][0]['relates']);
        $this->assertSame(2, $board['items'][0]['comments']);
    }

    public function test_a_board_reads_as_missing_when_it_is_not_a_hub_board_or_not_visible(): void
    {
        $this->assertFalse($this->service($this->boardIn(5, 'ideacanvas', false))->getBlueprint(12), 'ideas have their own API');
        $this->assertFalse($this->service($this->boardIn(5, 'lbmcanvas', false))->getBlueprint(12), 'hidden type');
        $this->assertFalse($this->service($this->boardIn(6, 'swotcanvas', false))->getBlueprint(12), 'Blueprints off');
        $this->assertFalse($this->service($this->boardIn(7, 'swotcanvas', false))->getBlueprint(12), 'project not viewable');
        $this->assertFalse($this->service(['getCanvasType' => fn () => null])->getBlueprint(12), 'no such board');
        $this->assertFalse($this->service()->getBlueprint(0));
    }
}
