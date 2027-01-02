<?php

namespace Unit\app\Domain\Tickets\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\NotFoundException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Domain\Clients\Services\Clients as ClientService;
use Leantime\Domain\Comments\Services\Comments as CommentService;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas;
use Leantime\Domain\Projects\Permissions\ProjectsPermissions;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Sprints\Services\Sprints as SprintService;
use Leantime\Domain\Tickets\Events\StatusLabelsUpdated;
use Leantime\Domain\Tickets\Repositories\TicketHistory;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Tickets\Services\Tickets as TicketsService;
use Leantime\Domain\Timesheets\Repositories\Timesheets as TimesheetRepository;
use Leantime\Domain\Timesheets\Services\Timesheets as TimesheetService;
use Unit\TestCase;

/**
 * Tickets::editStatusLabel(): shows, hides or moves one status of one project, under the status
 * lock, and keeps Archived last.
 */
final class EditStatusLabelTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<int, array<int, array<string, mixed>>> What each save stored. */
    private array $saved = [];

    /** @var array<int, int> Projects whose status lock was taken. */
    private array $locked = [];

    private bool $insideLock = false;

    /** Whether saving writes the list, or reports false without writing it. */
    private bool $saveWrites = true;

    /** @var array<int, int|null> Projects StatusLabelsUpdated was dispatched for. */
    private array $updated = [];

    /** @var array<string, mixed> The event registries before the test, put back afterwards. */
    private array $dispatcherSnapshot = [];

    protected function setUp(): void
    {
        parent::setUp();

        $reflection = new \ReflectionClass(EventDispatcher::class);
        foreach (['eventRegistry', 'filterRegistry', 'available_hooks'] as $prop) {
            $this->dispatcherSnapshot[$prop] = $reflection->getProperty($prop)->getValue();
        }

        EventDispatcher::add_event_listener(StatusLabelsUpdated::class, function (StatusLabelsUpdated $event): void {
            $this->updated[] = $event->projectId;
        });
    }

    protected function tearDown(): void
    {
        $reflection = new \ReflectionClass(EventDispatcher::class);
        foreach ($this->dispatcherSnapshot as $prop => $value) {
            $reflection->getProperty($prop)->setValue(null, $value);
        }

        parent::tearDown();
    }

    /** A project's statuses as a Trello import leaves them: the defaults, then the board's lists. */
    private function labels(): array
    {
        return [
            3 => ['name' => 'New', 'class' => 'label-info', 'statusType' => 'NEW', 'kanbanCol' => true, 'sortKey' => 1],
            1 => ['name' => 'Blocked', 'class' => 'label-important', 'statusType' => 'INPROGRESS', 'kanbanCol' => 'on', 'sortKey' => 2],
            4 => ['name' => 'In Progress', 'class' => 'label-warning', 'statusType' => 'INPROGRESS', 'kanbanCol' => true, 'sortKey' => 3],
            0 => ['name' => 'Done', 'class' => 'label-success', 'statusType' => 'DONE', 'kanbanCol' => true, 'sortKey' => 4],
            5 => ['name' => 'Backlog', 'class' => 'label-default', 'statusType' => 'NEW', 'kanbanCol' => true, 'sortKey' => 5],
            6 => ['name' => 'Doing', 'class' => 'label-default', 'statusType' => 'INPROGRESS', 'kanbanCol' => true, 'sortKey' => 6],
            -1 => ['name' => 'Archived', 'class' => 'label-default', 'statusType' => 'DONE', 'kanbanCol' => false, 'sortKey' => 7],
        ];
    }

    private function service(?PermissionService $permissions = null, bool $projectExists = true): TicketsService
    {
        $service = new TicketsService(
            language: $this->make(LanguageCore::class, ['__' => fn ($key) => $key]),
            ticketRepository: $this->make(TicketRepository::class, [
                'getStateLabels' => function ($projectId = null, bool $fresh = false) {
                    $this->assertTrue($this->insideLock, 'the statuses are read under the lock');
                    $this->assertTrue($fresh, 'writers read the stored statuses, not the cache');

                    // What the last change saved, so changes in a row build on each other.
                    return $this->saved !== [] ? end($this->saved) : $this->labels();
                },
                'saveStateLabels' => function (int $projectId, array $labels): bool {
                    $this->assertTrue($this->insideLock, 'the statuses are written under the lock');
                    $this->assertSame(12, $projectId);
                    if (! $this->saveWrites) {
                        return false;
                    }
                    $this->saved[] = $labels;

                    return true;
                },
                'withStatusLabelsLock' => function (int $projectId, callable $work) {
                    $this->locked[] = $projectId;
                    $this->insideLock = true;
                    try {
                        return $work();
                    } finally {
                        $this->insideLock = false;
                    }
                },
            ]),
            timesheetsRepo: $this->make(TimesheetRepository::class),
            settingsRepo: $this->make(SettingRepository::class),
            projectService: $this->make(ProjectService::class, ['getProject' => fn ($id): array|bool => $projectExists ? ['id' => $id] : false]),
            timesheetService: $this->make(TimesheetService::class),
            sprintService: $this->make(SprintService::class),
            ticketHistoryRepo: $this->make(TicketHistory::class),
            goalcanvasService: $this->make(Goalcanvas::class),
            dateTimeHelper: $this->make(DateTimeHelper::class, ['userNow' => fn () => CarbonImmutable::now('UTC')]),
            commentService: $this->make(CommentService::class),
            clientService: $this->make(ClientService::class),
            projectModules: $this->allModulesOn(),
        );

        $service->setPermissionService($permissions ?? $this->make(PermissionService::class, [
            'currentUserCan' => fn (): bool => true,
            'authorize' => fn (): null => null,
        ]));

        return $service;
    }

    /**
     * @param  array<int, array{id: int, name: string, statusType: string, showOnBoard: bool}>  $board
     * @return array<string, bool> Name => on the board, in board order.
     */
    private static function names(array $board): array
    {
        return array_column($board, 'showOnBoard', 'name');
    }

    public function test_an_import_hides_the_unused_defaults_and_moves_a_reused_one_after_its_list(): void
    {
        $service = $this->service();

        foreach ([3, 1, 4] as $default) {
            $service->editStatusLabel(12, $default, showOnBoard: false);
        }
        $board = $service->editStatusLabel(12, 0, afterStatusId: 6);

        $this->assertSame([
            'New' => false, 'Blocked' => false, 'In Progress' => false,
            'Backlog' => true, 'Doing' => true, 'Done' => true,
            'Archived' => false,
        ], self::names($board), 'the board shows the lists in board order; Archived stays last');
        $this->assertSame([12, 12, 12, 12], $this->locked, 'each change under the project\'s status lock');
        $this->assertSame([12, 12, 12, 12], $this->updated, 'boards showing the project refresh after each change');

        $stored = end($this->saved);
        $this->assertEquals([3 => 1, 1 => 2, 4 => 3, 5 => 4, 6 => 5, 0 => 6, -1 => 7], array_map(fn (array $label) => $label['sortKey'], $stored), 'numbered 1 to N, Archived last');
        $this->assertSame(['name' => 'Done', 'class' => 'label-success', 'statusType' => 'DONE', 'kanbanCol' => true, 'sortKey' => 6], $stored[0], 'name, group and colour stay as they are');
    }

    public function test_first_moves_a_status_before_all_others(): void
    {
        $board = $this->service()->editStatusLabel(12, 6, first: true);

        $this->assertSame(['Doing', 'New', 'Blocked', 'In Progress', 'Done', 'Backlog', 'Archived'], array_column($board, 'name'));
        $this->assertSame(6, $board[0]['id']);
    }

    public function test_statuses_with_the_same_number_keep_their_stored_order_when_one_moves(): void
    {
        // The settings form can store two statuses with the same sortKey.
        $labels = $this->labels();
        $labels[4]['sortKey'] = 2;
        $this->saved[] = $labels;

        $board = $this->service()->editStatusLabel(12, 3, afterStatusId: 0);

        $this->assertSame(['Blocked', 'In Progress', 'Done', 'New', 'Backlog', 'Doing', 'Archived'], array_column($board, 'name'));
        $this->assertEquals([1 => 1, 4 => 2, 0 => 3, 3 => 4, 5 => 5, 6 => 6], array_intersect_key(array_map(fn (array $label) => $label['sortKey'], end($this->saved)), array_flip([1, 4, 0, 3, 5, 6])));
    }

    public function test_showing_or_hiding_alone_keeps_the_order(): void
    {
        $this->service()->editStatusLabel(12, 5, showOnBoard: false);

        $stored = end($this->saved);
        $this->assertFalse($stored[5]['kanbanCol']);
        foreach ($this->labels() as $id => $label) {
            $this->assertSame($label['sortKey'], $stored[$id]['sortKey']);
        }
    }

    public function test_the_board_keeps_at_least_one_status(): void
    {
        $service = $this->service();
        foreach ([3, 1, 4, 0, 5] as $id) {
            $service->editStatusLabel(12, $id, showOnBoard: false);
        }
        $count = count($this->saved);

        try {
            $service->editStatusLabel(12, 6, showOnBoard: false);
            $this->fail('Expected hiding the last status on the board to be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('showOnBoard', $e->getErrorData());
        }

        $this->assertCount($count, $this->saved, 'nothing is written');
    }

    public function test_refuses_unknown_ids_archived_and_mixed_up_positions(): void
    {
        $cases = [
            [['statusId' => 99, 'showOnBoard' => false], 'statusId'],
            [['statusId' => 'not-a-status', 'showOnBoard' => false], 'statusId'],
            [['statusId' => '4.5', 'showOnBoard' => false], 'statusId'],
            [['statusId' => -1, 'showOnBoard' => true], 'statusId'],
            [['statusId' => 4, 'afterStatusId' => -1], 'afterStatusId'],
            [['statusId' => 4, 'afterStatusId' => 99], 'afterStatusId'],
            [['statusId' => 4, 'afterStatusId' => 4], 'afterStatusId'],
            [['statusId' => 4, 'afterStatusId' => 0, 'first' => true], 'afterStatusId'],
            [['statusId' => 6, 'afterStatusId' => '', 'first' => true], 'afterStatusId'],
            [['statusId' => 6, 'afterStatusId' => ''], 'afterStatusId'],
            [['statusId' => true, 'showOnBoard' => false], 'statusId'],
            [['statusId' => 4.0, 'showOnBoard' => false], 'statusId'],
            [['statusId' => [4], 'showOnBoard' => false], 'statusId'],
            [['statusId' => 6, 'afterStatusId' => true], 'afterStatusId'],
            [['statusId' => 6, 'afterStatusId' => false], 'afterStatusId'],
            [['statusId' => 4], 'statusId'],
        ];

        foreach ($cases as [$args, $field]) {
            try {
                $this->service()->editStatusLabel(12, ...$args);
                $this->fail("Expected {$field} to be refused for ".var_export($args, true));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->getErrorData(), var_export($args, true));
            }
        }

        $this->assertSame([], $this->saved, 'nothing is written');
        $this->assertSame([], $this->updated, 'and no board refreshes');
    }

    public function test_a_status_id_given_as_text_is_read_as_a_whole_number(): void
    {
        $board = $this->service()->editStatusLabel(12, ' 0 ', afterStatusId: '6');

        $this->assertSame(0, $board[5]['id'], 'Done after Doing');
    }

    /**
     * The settings repository reports false both when the save failed and when the stored list
     * already was this one. Only a list that still differs is a failure; neither refreshes boards.
     */
    public function test_a_save_that_writes_nothing_is_a_failure_unless_nothing_changed(): void
    {
        $this->saveWrites = false;

        $board = $this->service()->editStatusLabel(12, 3, showOnBoard: true);
        $this->assertTrue($board[0]['showOnBoard'], 'already on the board: the same list, so no error');

        try {
            $this->service()->editStatusLabel(12, 3, showOnBoard: false);
            $this->fail('Expected a save that changed nothing to be reported');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('could not be saved', $e->getMessage());
        }

        $this->assertSame([], $this->updated, 'no board refreshes');
    }

    public function test_needs_the_right_to_edit_projects_and_to_see_this_one(): void
    {
        $checked = [];
        $permissions = $this->make(PermissionService::class, [
            'authorize' => function ($permission, $projectId = null) use (&$checked): void {
                $checked[] = [$permission, $projectId];
                if ($permission === ProjectsPermissions::VIEW) {
                    throw new AuthorizationException;
                }
            },
        ]);

        try {
            $this->service($permissions)->editStatusLabel(12, 3, showOnBoard: false);
            $this->fail('Expected the project check to refuse');
        } catch (AuthorizationException) {
        }

        $this->assertSame([[ProjectsPermissions::EDIT, null], [ProjectsPermissions::VIEW, 12]], $checked);
        $this->assertSame([], $this->locked);
        $this->assertSame([], $this->saved);
    }

    public function test_refuses_a_project_id_that_is_not_a_project(): void
    {
        try {
            $this->service()->editStatusLabel(0, 3, showOnBoard: false);
            $this->fail('Expected projectId 0 to be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('projectId', $e->getErrorData());
        }

        try {
            $this->service(projectExists: false)->editStatusLabel(404, 3, showOnBoard: false);
            $this->fail('Expected a missing project to be refused');
        } catch (NotFoundException $e) {
            $this->assertStringContainsString('Project 404 was not found', $e->getClientMessage());
        }

        $this->assertSame([], $this->locked);
        $this->assertSame([], $this->saved);
    }
}
