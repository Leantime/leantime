<?php

namespace Unit\app\Domain\Blueprints\Services;

use Codeception\Test\Feature\Stub;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\NotFoundException;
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
use Leantime\Domain\Projects\Repositories\Projects as ProjectRepository;
use Unit\TestCase;

/**
 * The Blueprints writes for assistants and the API: boards of the hub's types only, items checked
 * against their board's type, all-or-nothing adds, and boards the caller can't see reading as
 * missing.
 */
final class BlueprintsWriteApiTest extends TestCase
{
    use Stub;

    /** @var list<array<string, mixed>> */
    private array $added = [];

    /** @var list<array{0: int, 1: array<string, mixed>}> */
    private array $patched = [];

    /** @var list<int> */
    private array $touched = [];

    /** @var list<int> */
    private array $deleted = [];

    /** @var list<array<string, mixed>> */
    private array $boards = [];

    /** @var list<array{0: int, 1: string}> Board-create locks taken: project and type. */
    private array $locks = [];

    private bool $inLock = false;

    /** Board 12 is a SWOT in project 5 and board 13 a Lean Canvas there; 20 is in 6 (Blueprints off), 21 in 7 (not viewable), 22 in 8 (view only). Item 40 is on board 12, 41 on board 22, 42 on the idea board, 43 on board 20. */
    private const BOARDS = [12 => [5, 'swotcanvas'], 13 => [5, 'leancanvas'], 20 => [6, 'swotcanvas'], 21 => [7, 'swotcanvas'], 22 => [8, 'swotcanvas'], 30 => [5, 'ideacanvas']];

    protected function setUp(): void
    {
        parent::setUp();
        session(['userdata.id' => 3]);
    }

    private function service(array $repoMethods = []): BlueprintsService
    {
        $registry = new ModuleRegistry;
        $registry->register(new Module(id: 'blueprints', title: 'Blueprints', routes: ['blueprints']));
        $store = $this->makeEmpty(StoresProjectModules::class, [
            'getModuleOverrides' => fn (int $projectId): array => $projectId === 6 ? ['blueprints' => false] : [],
        ]);

        $repo = $this->make(BlueprintsRepository::class, $repoMethods + [
            'getCanvasType' => fn (int $id) => self::BOARDS[$id][1] ?? null,
            'getCanvasProjectId' => fn (int $id, ?string $type = null) => isset(self::BOARDS[$id]) && ($type === null || $type === self::BOARDS[$id][1]) ? self::BOARDS[$id][0] : null,
            'getCanvasItemBoardId' => fn (int $id): ?int => [40 => 12, 41 => 22, 42 => 30, 43 => 20][$id] ?? null,
            'getCanvasItemProjectId' => fn (int $id, ?string $type = null): ?int => [40 => 5, 41 => 8][$id] ?? null,
            'getCanvasItemText' => fn (int $id): string => 'Loyal members',
            'withBoardCreateLock' => function (int $projectId, string $type, callable $work) {
                $this->locks[] = [$projectId, $type];
                $this->inLock = true;
                try {
                    return $work();
                } finally {
                    $this->inLock = false;
                }
            },
            'existCanvas' => function (int $projectId, string $title): bool {
                $this->assertTrue($this->inLock, 'the title is checked under the create lock');

                return $title === 'Taken';
            },
            'addCanvas' => function (array $values, string $type): string {
                $this->assertTrue($this->inLock, 'the board is inserted under the same lock');
                $this->boards[] = $values + ['type' => $type];

                return '77';
            },
            'addCanvasItems' => function (array $rows): array {
                $ids = [];
                foreach ($rows as $values) {
                    $this->added[] = $values;
                    $ids[] = 100 + count($this->added);
                }

                return $ids;
            },
            // Row count 0 when nothing differs from what's stored, as the database reports it.
            'patchCanvasItem' => function (int $id, array $params): bool {
                $this->patched[] = [$id, $params];

                return ($params['description'] ?? '') !== 'Same as stored';
            },
            'touchCanvasItem' => function (int $id): void {
                $this->touched[] = $id;
            },
            'delCanvasItem' => function (int $id): void {
                $this->deleted[] = $id;
            },
        ]);

        // Project 404 doesn't exist; the others do.
        app()->instance(ProjectRepository::class, $this->make(ProjectRepository::class, [
            'getProject' => fn ($id): bool|array => (int) $id === 404 ? false : ['id' => (int) $id],
        ]));

        $service = new BlueprintsService(
            $repo,
            new TemplateRegistry,
            $this->make(LanguageCore::class, ['__' => fn (string $index, string $default = ''): string => $default !== '' ? $default : $index]),
            $this->make(ContentTemplateRegistry::class, ['get' => null, 'find' => null]),
            new ProjectModules($registry, $store),
        );
        $can = fn (string $permission, ?int $projectId = null): bool => match ($projectId) {
            7 => false,
            8 => $permission === 'blueprints.view',
            default => true,
        };
        $service->setPermissionService($this->make(PermissionService::class, [
            'currentUserCan' => $can,
            'authorize' => function (string $permission, ?int $projectId = null) use ($can): void {
                if (! $can($permission, $projectId)) {
                    throw new AuthorizationException;
                }
            },
        ]));

        return $service;
    }

    /** @return array<string, mixed> The SWOT type as getBlueprintTypes() describes it. */
    private function type(string $slug): array
    {
        return array_column($this->service()->getBlueprintTypes(5), null, 'type')[$slug];
    }

    public function test_a_board_of_a_hub_type_is_created_with_its_author(): void
    {
        $this->assertSame(77, $this->service()->createBlueprint(5, ' SWOT ', '  Q1 review ', 'Before the board meeting'));

        $this->assertSame('Q1 review', $this->boards[0]['title']);
        $this->assertSame('swotcanvas', $this->boards[0]['type']);
        $this->assertSame(3, $this->boards[0]['author']);
        $this->assertSame(5, $this->boards[0]['projectId']);
        $this->assertSame([[5, 'swotcanvas']], $this->locks, 'one lock for this project and type');
    }

    public function test_a_board_is_refused_for_a_bad_type_title_or_project(): void
    {
        $cases = [
            'hidden type' => [fn ($s) => $s->createBlueprint(5, 'lbm', 'X'), ValidationException::class, "There is no Blueprints type 'lbm'"],
            'empty title' => [fn ($s) => $s->createBlueprint(5, 'swot', '  '), ValidationException::class, 'needs a title'],
            'title taken' => [fn ($s) => $s->createBlueprint(5, 'swot', 'Taken'), ValidationException::class, 'already'],
            'title too long' => [fn ($s) => $s->createBlueprint(5, 'swot', str_repeat('a', 256)), ValidationException::class, 'at most 255'],
            'Blueprints off' => [fn ($s) => $s->createBlueprint(6, 'swot', 'X'), ValidationException::class, 'switched off'],
            'view only' => [fn ($s) => $s->createBlueprint(8, 'swot', 'X'), AuthorizationException::class, ''],
            'no such project' => [fn ($s) => $s->createBlueprint(404, 'swot', 'X'), ValidationException::class, 'There is no project with that ID.'],
        ];

        foreach ($cases as $name => [$call, $exception, $message]) {
            try {
                $call($this->service());
                $this->fail("{$name} must be refused");
            } catch (\Throwable $e) {
                $this->assertInstanceOf($exception, $e, $name);
                $this->assertStringContainsString($message, $e->getMessage(), $name);
            }
        }
        $this->assertSame([], $this->boards, 'nothing is created');
    }

    public function test_items_are_added_with_the_types_defaults_and_html_text_fields(): void
    {
        $swot = $this->type('swot');
        $box = array_key_first($swot['boxes']);
        $relates = array_key_first($swot['relates']);

        $ids = $this->service()->addBlueprintItems(12, [
            ['box' => $box, 'description' => "Loyal\nmembers", 'conclusion' => "Renewals:\n- 90%", 'relates' => null],
            ['box' => $box, 'description' => 'Strong brand', 'relates' => $relates],
        ]);

        $this->assertSame([101, 102], $ids);
        $this->assertSame('Loyal members', $this->added[0]['description'], 'the title is one line');
        $this->assertSame(12, $this->added[0]['canvasId']);
        $this->assertSame(3, $this->added[0]['author']);
        $this->assertSame('', $this->added[0]['status'], 'SWOT has no statuses');
        $this->assertSame($relates, $this->added[0]['relates'], 'null or left out: the type\'s first relates key, as in the app');
        $this->assertStringContainsString('<li>90%</li>', $this->added[0]['conclusion']);
    }

    public function test_one_bad_item_adds_nothing_and_names_the_valid_keys(): void
    {
        $swot = $this->type('swot');
        $box = array_key_first($swot['boxes']);
        $lean = $this->type('lean');

        $cases = [
            'unknown box' => [12, [['box' => $box, 'description' => 'Fine'], ['box' => 'pestle_political', 'description' => 'x']], "Item 2: box pestle_political isn't one of this type's. Use: ".implode(', ', array_keys($swot['boxes']))],
            'no box' => [12, [['description' => 'x']], 'Item 1 needs a box.'],
            'no title' => [12, [['box' => $box, 'description' => ' ']], 'Item 1 needs a title'],
            'box not text' => [12, [['box' => [$box], 'description' => 'x']], 'Item 1: box must be text'],
            'status on a type without' => [12, [['box' => $box, 'description' => 'x', 'status' => 'status_draft']], 'Use: none'],
            'unknown status' => [13, [['box' => array_key_first($lean['boxes']), 'description' => 'x', 'status' => 'done']], "Item 1: status done isn't one of this type's"],
            'inactive field' => [12, [['box' => $box, 'description' => 'x', 'assumptions' => 'y']], "fields this type doesn't have: assumptions"],
            'not a list' => [12, ['a' => ['box' => $box, 'description' => 'x']], 'Send a list of items'],
            'empty' => [12, [], 'Send a list of items'],
        ];

        foreach ($cases as $name => [$board, $items, $message]) {
            try {
                $this->service()->addBlueprintItems($board, $items);
                $this->fail("{$name} must be refused");
            } catch (ValidationException $e) {
                $this->assertStringContainsString($message, $e->getMessage(), $name);
            }
        }
        $this->assertSame([], $this->added, 'nothing is added');
    }

    public function test_too_many_items_at_once_are_refused(): void
    {
        $box = array_key_first($this->type('swot')['boxes']);

        $this->expectException(ValidationException::class);
        $this->service()->addBlueprintItems(12, array_fill(0, BlueprintsService::MAX_ITEMS_PER_CALL + 1, ['box' => $box, 'description' => 'x']));
    }

    public function test_boards_the_caller_cant_see_read_as_missing_and_view_only_is_refused(): void
    {
        $box = array_key_first($this->type('swot')['boxes']);
        $item = [['box' => $box, 'description' => 'x']];

        foreach ([20 => 'Blueprints off', 21 => 'not viewable', 30 => 'an idea board', 99 => 'no such board'] as $board => $why) {
            try {
                $this->service()->addBlueprintItems($board, $item);
                $this->fail("{$why} must read as missing");
            } catch (NotFoundException $e) {
                $this->assertSame('Board not found, or you can\'t view it.', $e->getMessage(), $why);
            }
        }

        $this->expectException(AuthorizationException::class);
        try {
            $this->service()->addBlueprintItems(22, $item);
        } finally {
            $this->assertSame([], $this->added);
        }
    }

    public function test_an_item_change_is_checked_against_its_type_and_patched(): void
    {
        $swot = $this->type('swot');
        $boxes = array_keys($swot['boxes']);

        $this->assertTrue($this->service()->editBlueprintItem(40, ['box' => $boxes[1], 'data' => "Survey:\n- 120 answers", 'description' => 'Very loyal members', 'relates' => null]));
        $this->assertSame(40, $this->patched[0][0]);
        $this->assertSame($boxes[1], $this->patched[0][1]['box'], 'moved to another box');
        $this->assertStringContainsString('<li>120 answers</li>', $this->patched[0][1]['data']);
        $this->assertArrayNotHasKey('relates', $this->patched[0][1], 'null leaves a field as it is');
        $this->assertSame([40], $this->touched, 'modified is set, as the item dialog does');

        $this->assertTrue($this->service()->editBlueprintItem(40, ['description' => 'Same as stored']), 'a change matching what\'s stored still succeeds');

        foreach ([
            [['box' => 'nope'], "box nope isn't one of this type's"],
            [['description' => ''], 'needs a title'],
            [['description' => null], 'Nothing to change.'],
            [['author' => 9], "fields this type doesn't have: author"],
            [[], 'Nothing to change.'],
        ] as [$changes, $message]) {
            try {
                $this->service()->editBlueprintItem(40, $changes);
                $this->fail($message);
            } catch (ValidationException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
        $this->assertCount(2, $this->patched);
    }

    public function test_items_the_caller_cant_see_read_as_missing(): void
    {
        foreach ([42 => 'on an idea board', 99 => 'no such item', 43 => 'in a project with Blueprints switched off'] as $item => $why) {
            foreach (['edit' => fn ($s) => $s->editBlueprintItem($item, ['description' => 'x']), 'delete' => fn ($s) => $s->deleteBlueprintItem($item)] as $what => $call) {
                try {
                    $call($this->service());
                    $this->fail("{$what} {$why} must read as missing");
                } catch (NotFoundException $e) {
                    $this->assertSame('Item not found, or you can\'t view it.', $e->getMessage());
                }
            }
        }

        try {
            $this->service()->editBlueprintItem(41, ['description' => 'x']);
            $this->fail('view only must not edit');
        } catch (AuthorizationException) {
        }

        $this->expectException(AuthorizationException::class);
        try {
            $this->service()->deleteBlueprintItem(41);
        } finally {
            $this->assertSame([], $this->deleted, 'view only deletes nothing');
            $this->assertSame([], $this->patched);
        }
    }

    public function test_deleting_an_item_returns_its_text(): void
    {
        $this->assertSame('Loyal members', $this->service()->deleteBlueprintItem(40));
        $this->assertSame([40], $this->deleted);
    }
}
