<?php

namespace Unit\app\Domain\Tickets\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Configuration\Environment as EnvironmentCore;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Domain\Clients\Services\Clients as ClientService;
use Leantime\Domain\Comments\Services\Comments as CommentService;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Sprints\Services\Sprints as SprintService;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Repositories\TicketHistory;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Tickets\Services\Tickets as TicketsService;
use Leantime\Domain\Timesheets\Repositories\Timesheets as TimesheetRepository;
use Leantime\Domain\Timesheets\Services\Timesheets as TimesheetService;
use Unit\TestCase;

/**
 * Saving the milestone window must not reset the milestone's created date, or clear the
 * to-do fields a milestone keeps but the window doesn't show.
 */
final class QuickUpdateMilestoneKeepsFieldsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<string, mixed>|null */
    private ?array $written = null;

    protected function setUp(): void
    {
        parent::setUp();

        session([
            'usersettings.timezone' => 'UTC',
            'usersettings.language' => 'en-US',
            'usersettings.date_format' => 'Y-m-d',
            'usersettings.time_format' => 'H:i',
            'userdata' => ['id' => 1, 'role' => 'editor'],
        ]);

        app()->instance(EnvironmentCore::class, $this->make(EnvironmentCore::class, [
            'defaultTimezone' => 'UTC',
            'language' => 'en-US',
        ]));

        CarbonImmutable::mixin(new CarbonMacros('UTC', 'en-US', 'Y-m-d', 'H:i'));
    }

    private function storedMilestone(): TicketModel
    {
        return $this->make(TicketModel::class, [
            'id' => 5,
            'type' => 'milestone',
            'projectId' => 7,
            'headline' => 'Launch week',
            'editorId' => 2,
            'status' => 3,
            'date' => '2026-03-04 09:15:00',
            'description' => 'Kept description',
            'storypoints' => 8,
            'hourRemaining' => 4,
            'planHours' => 12,
            'sprint' => 9,
            'acceptanceCriteria' => 'Kept criteria',
            'priority' => 2,
            'dependingTicketId' => 40,
        ]);
    }

    /** @var array<int, array<string, mixed>> patch() calls made by moveTicket() */
    private array $patched = [];

    private function service(): TicketsService
    {
        $service = new TicketsService(
            language: $this->make(LanguageCore::class, ['__' => fn ($key) => $key]),
            ticketRepository: $this->make(TicketRepository::class, [
                'getTicket' => fn (): TicketModel => $this->storedMilestone(),
                'getAllSubtasks' => fn (): array => [],
                'getAllBySearchCriteria' => fn (): array => [],
                'patchTicket' => function ($id, array $params): bool {
                    $this->patched[] = ['id' => $id] + $params;

                    return true;
                },
                'getStateLabels' => fn (): array => [
                    1 => ['name' => 'New', 'statusType' => 'NEW'],
                    3 => ['name' => 'In progress', 'statusType' => 'INPROGRESS'],
                ],
                'updateTicket' => function (array $values, $id): bool {
                    $this->written = $values;

                    return true;
                },
            ]),
            timesheetsRepo: $this->make(TimesheetRepository::class),
            settingsRepo: $this->make(SettingRepository::class),
            projectService: $this->make(ProjectService::class, [
                'isUserAssignedToProject' => fn (): bool => true,
                'notifyProjectUsers' => fn (): null => null,
            ] + $this->projectsCanHoldTodos()),
            timesheetService: $this->make(TimesheetService::class),
            sprintService: $this->make(SprintService::class),
            ticketHistoryRepo: $this->make(TicketHistory::class),
            goalcanvasService: $this->make(Goalcanvas::class),
            dateTimeHelper: $this->make(DateTimeHelper::class),
            commentService: $this->make(CommentService::class),
            clientService: $this->make(ClientService::class),
            projectModules: $this->allModulesOn(),
        );
        $service->setPermissionService($this->make(PermissionService::class, [
            'currentUserCan' => fn (): bool => true,
            'authorize' => fn (): null => null,
        ]));

        return $service;
    }

    /**
     * What the milestone window posts.
     *
     * @return array<string, mixed>
     */
    private function windowPost(): array
    {
        return [
            'id' => 5,
            'headline' => 'Launch week (renamed)',
            'projectId' => 7,
            'status' => 1,
            'dependentMilestone' => '',
            'editorId' => 2,
            'tags' => '#1b75bb',
            'editFrom' => '2026-12-01',
            'editTo' => '2026-12-08',
            'outcomeImpact' => 'More orders',
        ];
    }

    public function test_save_keeps_the_created_date(): void
    {
        $this->assertTrue($this->service()->quickUpdateMilestone($this->windowPost()));

        $this->assertSame('2026-03-04 09:15:00', $this->written['date']);
    }

    public function test_save_keeps_fields_the_window_does_not_show(): void
    {
        $this->service()->quickUpdateMilestone($this->windowPost());

        $this->assertSame('Kept description', $this->written['description']);
        $this->assertSame(8, $this->written['storypoints']);
        $this->assertSame(4, $this->written['hourRemaining']);
        $this->assertSame(12, $this->written['planHours']);
        $this->assertSame(9, $this->written['sprint']);
        $this->assertSame('Kept criteria', $this->written['acceptanceCriteria']);
        $this->assertSame(2, $this->written['priority']);
        $this->assertSame(40, $this->written['dependingTicketId']);
    }

    public function test_save_writes_the_fields_the_window_sent(): void
    {
        $this->service()->quickUpdateMilestone($this->windowPost());

        $this->assertSame('Launch week (renamed)', $this->written['headline']);
        $this->assertSame(1, $this->written['status']);
        $this->assertSame('#1b75bb', $this->written['tags']);
        $this->assertSame('More orders', $this->written['outcomeImpact']);
        $this->assertSame('2026-12-01 00:00:00', $this->written['editFrom']);
        $this->assertSame('2026-12-08 23:59:59', $this->written['editTo']);
    }

    public function test_moving_to_another_project_keeps_the_sprint_and_related_to_do_cleared(): void
    {
        $this->service()->quickUpdateMilestone(array_merge($this->windowPost(), ['projectId' => 8]));

        $this->assertNotNull($this->written, 'The milestone was not saved.');
        $this->assertSame(8, $this->written['projectId']);
        $this->assertSame('', $this->written['sprint']);
        $this->assertSame('', $this->written['dependingTicketId']);
        $this->assertSame('2026-03-04 09:15:00', $this->written['date']);
        $this->assertSame('Kept description', $this->written['description']);
    }

    /**
     * Stub for Projects::canHoldTodos() (#4273: to-dos live in projects only), only where that
     * method exists, so this test passes with or without it and merge order doesn't matter.
     *
     * @return array<string, \Closure>
     */
    private function projectsCanHoldTodos(): array
    {
        return method_exists(ProjectService::class, 'canHoldTodos') ? ['canHoldTodos' => fn (): bool => true] : [];
    }
}
