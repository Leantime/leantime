<?php

namespace Unit\app\Domain\Tickets\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Exceptions\AuthorizationException;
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
class AddStatusLabelTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<int, array{0: string, 1: string}> */
    private array $saved = [];

    /** @var array<int, int|null> */
    private array $readFor = [];

    private function labels(): array
    {
        return [
            3 => ['name' => 'New', 'class' => 'label-info', 'statusType' => 'NEW', 'kanbanCol' => true, 'sortKey' => 1],
            4 => ['name' => 'In Progress', 'class' => 'label-warning', 'statusType' => 'INPROGRESS', 'kanbanCol' => true, 'sortKey' => 2],
            0 => ['name' => 'Done', 'class' => 'label-success', 'statusType' => 'DONE', 'kanbanCol' => true, 'sortKey' => 3],
            -1 => ['name' => 'Archived', 'class' => 'label-default', 'statusType' => 'DONE', 'kanbanCol' => false, 'sortKey' => 4],
        ];
    }

    private function service(?PermissionService $permissions = null): TicketsService
    {
        $service = new TicketsService(
            language: $this->make(LanguageCore::class, ['__' => fn ($key) => $key]),
            ticketRepository: $this->make(TicketRepository::class, ['getStateLabels' => function ($projectId = null) {
                $this->readFor[] = $projectId;

                return $this->labels();
            }]),
            timesheetsRepo: $this->make(TimesheetRepository::class),
            settingsRepo: $this->make(SettingRepository::class, ['saveSetting' => function ($key, $value) {
                $this->saved[] = [$key, $value];

                return true;
            }]),
            projectService: $this->make(ProjectService::class),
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
            'currentUserCan' => fn () => true,
            'authorize' => fn () => null,
        ]));

        return $service;
    }

    public function test_adds_one_status_to_the_named_project_and_keeps_the_others(): void
    {
        $id = $this->service()->addStatusLabel(12, '<b>Awarded</b>', 'done', 'Green', false);

        $this->assertSame(5, $id, 'the next id after the highest one');
        $this->assertSame([12], $this->readFor, 'reads the named project, not the open one');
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
            'authorize' => function ($permission, $projectId = null) use (&$checked) {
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
}
