<?php

namespace Unit\app\Domain\Tickets\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Auth\Permissions\PermissionService;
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
use Leantime\Domain\Tickets\Repositories\TicketHistory;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Tickets\Services\Tickets as TicketsService;
use Leantime\Domain\Timesheets\Repositories\Timesheets as TimesheetRepository;
use Leantime\Domain\Timesheets\Services\Timesheets as TimesheetService;
use Unit\TestCase;

/**
 * Tickets::addStatusLabel(): one new status for one project, the others untouched.
 */
final class AddStatusLabelTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<int, array{0: string, 1: string}> */
    private array $saved = [];

    /** @var array<int, int|null> */
    private array $readFor = [];

    /** @var array<int, int> Projects whose status lock was taken. */
    private array $locked = [];

    private bool $insideLock = false;

    /** @var array<int, array<string, mixed>>|null The project's statuses when a test sets its own. */
    private ?array $labelsOverride = null;

    private function labels(): array
    {
        if ($this->labelsOverride !== null) {
            return $this->labelsOverride;
        }

        return [
            3 => ['name' => 'New', 'class' => 'label-info', 'statusType' => 'NEW', 'kanbanCol' => true, 'sortKey' => 1],
            4 => ['name' => 'In Progress', 'class' => 'label-warning', 'statusType' => 'INPROGRESS', 'kanbanCol' => true, 'sortKey' => 2],
            0 => ['name' => 'Done', 'class' => 'label-success', 'statusType' => 'DONE', 'kanbanCol' => true, 'sortKey' => 3],
            -1 => ['name' => 'Archived', 'class' => 'label-default', 'statusType' => 'DONE', 'kanbanCol' => false, 'sortKey' => 4],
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
                    $this->readFor[] = $projectId;

                    // What the last add saved, so adds in a row build on each other.
                    return $this->saved !== [] ? unserialize(end($this->saved)[1]) : $this->labels();
                },
                'saveStateLabels' => function (int $projectId, array $labels): bool {
                    $this->assertTrue($this->insideLock, 'the statuses are written under the lock');
                    $this->saved[] = ['projectsettings.'.$projectId.'.ticketlabels', serialize($labels)];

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

    public function test_adds_one_status_to_the_named_project_and_keeps_the_others(): void
    {
        $id = $this->service()->addStatusLabel(12, '<b>Awarded</b>', 'done', 'Green', false);

        $this->assertSame(5, $id, 'the next id after the highest one');
        $this->assertSame([12], $this->readFor, 'reads the named project, not the open one');
        $this->assertSame([12], $this->locked, 'under that project\'s status lock');
        $this->assertCount(1, $this->saved);
        [$key, $value] = $this->saved[0];
        $this->assertSame('projectsettings.12.ticketlabels', $key);

        $stored = unserialize($value);
        $this->assertSame(['name' => 'Awarded', 'class' => 'label-success', 'statusType' => 'DONE', 'kanbanCol' => false, 'sortKey' => 4], $stored[5]);
        $this->assertSame(5, $stored[-1]['sortKey'], 'Archived stays last');
        foreach ([3, 4, 0] as $existing) {
            $this->assertSame($this->labels()[$existing], $stored[$existing], 'existing statuses are unchanged');
        }
    }

    public function test_a_status_goes_after_its_group_so_the_board_reads_left_to_right(): void
    {
        $order = function (): array {
            $stored = unserialize(end($this->saved)[1]);
            uasort($stored, fn ($a, $b): int => $a['sortKey'] <=> $b['sortKey']);

            return array_column($stored, 'sortKey', 'name');
        };

        $this->service()->addStatusLabel(12, 'Review', 'INPROGRESS');
        $this->assertSame(['New' => 1, 'In Progress' => 2, 'Review' => 3, 'Done' => 4, 'Archived' => 5], $order(), 'before Done, not after it');

        $this->service()->addStatusLabel(12, 'Ideas', 'NEW');
        $this->assertSame(['New' => 1, 'Ideas' => 2, 'In Progress' => 3, 'Review' => 4, 'Done' => 5, 'Archived' => 6], $order());

        // A board's lists, added one after another, keep their order.
        $this->service()->addStatusLabel(12, 'Testing', 'INPROGRESS');
        $this->service()->addStatusLabel(12, 'Shipped', 'DONE');
        $this->assertSame(['New' => 1, 'Ideas' => 2, 'In Progress' => 3, 'Review' => 4, 'Testing' => 5, 'Done' => 6, 'Shipped' => 7, 'Archived' => 8], $order());
    }

    public function test_a_status_of_the_first_group_goes_first_when_the_project_has_none(): void
    {
        $labels = $this->labels();
        unset($labels[3]);
        $service = $this->service();
        $this->labelsOverride = $labels;

        $service->addStatusLabel(12, 'To Do', 'NEW');

        $stored = unserialize(end($this->saved)[1]);
        uasort($stored, fn ($a, $b): int => $a['sortKey'] <=> $b['sortKey']);
        $this->assertSame(['To Do' => 1, 'In Progress' => 2, 'Done' => 3, 'Archived' => 4], array_column($stored, 'sortKey', 'name'), 'numbered 1 to N, as the settings screen numbers them');
    }

    public function test_a_status_goes_before_done_even_when_the_board_has_others_after_it(): void
    {
        $labels = $this->labels();
        $labels[-1]['sortKey'] = 5;
        $labels[7] = ['name' => 'Follow-up', 'class' => 'label-info', 'statusType' => 'INPROGRESS', 'kanbanCol' => true, 'sortKey' => 4];
        $this->labelsOverride = $labels;

        $this->service()->addStatusLabel(12, 'Review', 'INPROGRESS');

        $stored = unserialize(end($this->saved)[1]);
        uasort($stored, fn ($a, $b): int => $a['sortKey'] <=> $b['sortKey']);
        $this->assertSame(['New' => 1, 'In Progress' => 2, 'Review' => 3, 'Done' => 4, 'Follow-up' => 5, 'Archived' => 6], array_column($stored, 'sortKey', 'name'));
    }

    public function test_a_not_started_status_goes_after_new_when_the_board_starts_in_progress(): void
    {
        // Blocked first: Backlog must not become the first not-started status, where new to-dos start.
        $this->labelsOverride = [
            1 => ['name' => 'Blocked', 'class' => 'label-important', 'statusType' => 'INPROGRESS', 'kanbanCol' => true, 'sortKey' => 1],
            3 => ['name' => 'New', 'class' => 'label-info', 'statusType' => 'NEW', 'kanbanCol' => true, 'sortKey' => 2],
            4 => ['name' => 'In Progress', 'class' => 'label-warning', 'statusType' => 'INPROGRESS', 'kanbanCol' => true, 'sortKey' => 3],
            0 => ['name' => 'Done', 'class' => 'label-success', 'statusType' => 'DONE', 'kanbanCol' => true, 'sortKey' => 4],
        ];

        $this->service()->addStatusLabel(12, 'Backlog', 'NEW');

        $stored = unserialize(end($this->saved)[1]);
        uasort($stored, fn ($a, $b): int => $a['sortKey'] <=> $b['sortKey']);
        $this->assertSame(['Blocked' => 1, 'New' => 2, 'Backlog' => 3, 'In Progress' => 4, 'Done' => 5], array_column($stored, 'sortKey', 'name'));
    }

    public function test_statuses_with_the_same_sort_number_keep_their_stored_order(): void
    {
        $labels = $this->labels();
        foreach ($labels as $id => $label) {
            $labels[$id]['sortKey'] = 99;
        }
        $this->labelsOverride = $labels;

        $this->service()->addStatusLabel(12, 'Review', 'INPROGRESS');

        $stored = unserialize(end($this->saved)[1]);
        uasort($stored, fn ($a, $b): int => $a['sortKey'] <=> $b['sortKey']);
        $this->assertSame(['New' => 1, 'In Progress' => 2, 'Review' => 3, 'Done' => 4, 'Archived' => 5], array_column($stored, 'sortKey', 'name'));
    }

    public function test_refuses_a_bad_name_group_colour_or_a_name_the_project_has(): void
    {
        $cases = [
            ['', 'NEW', 'grey', 'name'],
            [str_repeat('a', 101), 'NEW', 'grey', 'name'],
            ['in progress', 'NEW', 'grey', 'name'],
            ['Awarded', 'WON', 'grey', 'statusType'],
            ['Awarded', 'DONE', 'teal', 'colour'],
        ];

        foreach ($cases as [$name, $type, $colour, $field]) {
            try {
                $this->service()->addStatusLabel(12, $name, $type, $colour);
                $this->fail("Expected {$field} to be refused for ".var_export([$name, $type, $colour], true));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->getErrorData());
            }
        }

        $this->assertSame([], $this->saved, 'nothing is written');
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
            $this->service($permissions)->addStatusLabel(12, 'Awarded', 'DONE');
            $this->fail('Expected the project check to refuse');
        } catch (AuthorizationException) {
        }

        $this->assertSame([[ProjectsPermissions::EDIT, null], [ProjectsPermissions::VIEW, 12]], $checked);
        $this->assertSame([], $this->saved);
    }

    public function test_refuses_a_project_id_that_is_not_a_project(): void
    {
        try {
            $this->service()->addStatusLabel(0, 'Awarded', 'DONE');
            $this->fail('Expected projectId 0 to be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('projectId', $e->getErrorData());
        }

        try {
            $this->service(projectExists: false)->addStatusLabel(404, 'Awarded', 'DONE');
            $this->fail('Expected a missing project to be refused');
        } catch (NotFoundException $e) {
            $this->assertStringContainsString('Project 404 was not found', $e->getClientMessage());
        }

        $this->assertSame([], $this->readFor);
        $this->assertSame([], $this->saved);
    }

    public function test_the_status_lock_clears_the_cached_statuses_and_is_released(): void
    {
        $repo = $this->make(TicketRepository::class);
        \Illuminate\Support\Facades\Cache::put('projectsettings.12.ticketlabels', ['stale'], 60);

        $result = $repo->withStatusLabelsLock(12, function (): string {
            $this->assertFalse(\Illuminate\Support\Facades\Cache::has('projectsettings.12.ticketlabels'), 'work reads what is stored');
            $this->assertFalse(\Illuminate\Support\Facades\Cache::lock('projectsettings.12.ticketlabels.lock', 10)->get(), 'held while the work runs');

            return 'done';
        });

        $this->assertSame('done', $result);
        $lock = \Illuminate\Support\Facades\Cache::lock('projectsettings.12.ticketlabels.lock', 10);
        $this->assertTrue($lock->get(), 'released afterwards');
        $lock->release();
    }

    /**
     * The settings form replaces the whole list: a page opened before another change must not
     * undo it, so a save with an outdated revision is refused.
     */
    public function test_the_settings_form_refuses_an_outdated_page(): void
    {
        session(['currentProject' => 12]);
        $form = [
            'labelKeys' => [3],
            'label-3' => 'New',
            'labelClass-3' => 'label-info',
            'labelType-3' => 'NEW',
            'labelKanbanCol-3' => 'on',
            'labelSort-3' => 1,
        ];

        try {
            $this->service()->saveStatusLabels($form + ['labelsRevision' => TicketsService::statusLabelsRevision(['an', 'older', 'list'])]);
            $this->fail('Expected an outdated page to be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('labelsRevision', $e->getErrorData());
        }
        $this->assertSame([], $this->saved, 'nothing is written');

        $this->assertTrue($this->service()->saveStatusLabels($form + ['labelsRevision' => TicketsService::statusLabelsRevision($this->labels())]));
        $this->assertSame([12], $this->locked === [] ? [] : array_unique($this->locked), 'under the project lock');
        $this->assertCount(1, $this->saved, 'the current page saves');

        $this->assertTrue($this->service()->saveStatusLabels($form), 'a caller without a revision saves as before');
        $this->assertCount(2, $this->saved);
    }
}
