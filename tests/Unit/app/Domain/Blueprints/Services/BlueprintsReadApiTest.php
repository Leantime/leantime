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
final class BlueprintsReadApiTest extends TestCase
{
    use Stub;

    /** Project 5: viewable, Blueprints on. Project 6: viewable, Blueprints off. Project 7: not viewable. */
    private function service(array $repoMethods = [], ?LanguageCore $language = null): BlueprintsService
    {
        $registry = new ModuleRegistry;
        $registry->register(new Module(id: 'blueprints', title: 'Blueprints', routes: ['blueprints']));
        $store = $this->makeEmpty(StoresProjectModules::class, [
            'getModuleOverrides' => fn (int $projectId): array => $projectId === 6 ? ['blueprints' => false] : [],
        ]);

        $service = new BlueprintsService(
            $this->make(BlueprintsRepository::class, $repoMethods),
            new TemplateRegistry,
            $language ?? $this->make(LanguageCore::class, ['__' => fn (string $index, string $default = ''): string => 'T:'.$index]),
            new ContentTemplateRegistry,
            new ProjectModules($registry, $store),
        );
        $service->setPermissionService($this->make(PermissionService::class, [
            'authorize' => fn (): null => null,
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

    public function test_field_names_come_from_the_english_language_file(): void
    {
        $english = parse_ini_file(dirname(__DIR__, 6).'/app/Language/en-US.ini', false, INI_SCANNER_RAW) ?: [];
        // Language::__(): the text when the key exists, else the default, else the key.
        $service = $this->service(language: $this->make(LanguageCore::class, [
            '__' => fn (string $index, string $default = '') => $english[$index] ?? ($default !== '' ? $default : $index),
        ]));

        $types = array_column($service->getBlueprintTypes(5), null, 'type');

        // Project Value translates its field titles only per box; the type falls back to the generic names.
        $this->assertSame(['assumptions' => 'Assumptions', 'data' => 'Data', 'conclusion' => 'Conclusion'], $types['value']['fields']);
        foreach ($types as $slug => $type) {
            foreach ($type['fields'] as $field => $title) {
                $this->assertStringNotContainsString('label.', $title, "{$slug} {$field} has a translated name");
            }
        }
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
            'getAllCanvasOfTypes' => function (int $projectId, array $dbTypes) use (&$asked): array {
                $asked[] = [$projectId, $dbTypes];

                return [['id' => 12, 'type' => 'swotcanvas', 'title' => 'Q1', 'description' => '', 'boxItems' => 3, 'created' => '2026-12-01 10:00:00', 'authorFirstname' => 'Ana', 'authorLastname' => 'Lee']];
            },
        ]);

        $boards = $service->getBlueprints(5, 'SWOT');

        $this->assertSame([[5, ['swotcanvas']]], $asked);
        $this->assertSame([['id' => 12, 'type' => 'swot', 'typeName' => 'T:label.swotcanvas', 'title' => 'Q1', 'description' => '', 'items' => 3, 'created' => '2026-12-01 10:00:00', 'author' => 'Ana Lee']], $boards);
    }

    public function test_every_type_is_listed_without_a_type_in_one_query_and_in_type_order(): void
    {
        $calls = 0;
        $asked = [];
        $boards = $this->service(['getAllCanvasOfTypes' => function (int $projectId, array $dbTypes) use (&$calls, &$asked): array {
            $calls++;
            $asked = $dbTypes;

            // Title order across types, as the query returns them.
            return [
                ['id' => 1, 'type' => 'swotcanvas', 'title' => 'A swot'],
                ['id' => 2, 'type' => 'leancanvas', 'title' => 'B lean'],
                ['id' => 3, 'type' => 'swotcanvas', 'title' => 'C swot'],
            ];
        }])->getBlueprints(5);

        $this->assertSame(1, $calls, 'one query for every type');
        $this->assertContains('swotcanvas', $asked);
        $this->assertNotContains('lbmcanvas', $asked);
        $this->assertNotContains('logicmodelcanvas', $asked);

        $order = array_flip($asked);
        $ids = array_column($boards, 'id');
        $this->assertSame($order['leancanvas'] < $order['swotcanvas'] ? [2, 1, 3] : [1, 3, 2], $ids, 'grouped by type in type order, titles in order within a type');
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
        $service = $this->service(['getAllCanvasOfTypes' => fn (): array => [['id' => 1, 'type' => 'swotcanvas', 'title' => 'x']]]);

        $this->assertSame([], $service->getBlueprints(6));
        $this->assertSame([], $service->getBlueprints(7));
    }

    private function boardIn(int $projectId, string $dbType, bool $mayRead = true): array
    {
        $read = function (array $rows) use ($mayRead): array {
            if (! $mayRead) {
                throw new \RuntimeException('a refused board must not be read');
            }

            return $rows;
        };

        return [
            'getCanvasType' => fn (): string => $dbType,
            'getCanvasProjectId' => fn (int $id, ?string $type = null): ?int => $type === null || $type === $dbType ? $projectId : null,
            'getSingleCanvas' => fn (): array => $read([['id' => 12, 'title' => 'Q1', 'created' => '2026-12-01 10:00:00', 'authorFirstname' => 'Ana', 'authorLastname' => 'Lee']]),
            'getCanvasItemsById' => fn (): array => $read([[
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
        $this->assertFalse($this->service(['getCanvasType' => fn (): null => null])->getBlueprint(12), 'no such board');
        $this->assertFalse($this->service()->getBlueprint(0));
    }
}
