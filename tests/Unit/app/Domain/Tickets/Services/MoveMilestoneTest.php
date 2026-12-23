<?php

namespace Unit\app\Domain\Tickets\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Configuration\Environment as EnvironmentCore;
use Leantime\Core\Events\EventDispatcher;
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
 * Tickets::moveTicket() on a milestone moves its to-dos too, and they stay linked to it.
 */
final class MoveMilestoneTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const PROJECT_A = 1;

    private const PROJECT_B = 2;

    private const MILESTONE_ID = 10;

    /** @var array<int, array<string, mixed>> Ticket id => stored row. */
    private array $rows = [];

    private array $dispatcherSnapshot = [];

    private const DISPATCHER_PROPS = [
        'eventRegistry',
        'filterRegistry',
        'available_hooks',
        'patternMatchCache',
        'compiledPatternCache',
        'eventRegistryVersion',
        'filterRegistryVersion',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        session(['usersettings.timezone' => 'UTC']);
        session(['usersettings.language' => 'en-US']);
        session(['usersettings.date_format' => 'Y-m-d']);
        session(['usersettings.time_format' => 'H:i']);
        session(['userdata' => ['id' => 1, 'role' => 'editor', 'name' => 'Caller']]);

        app()->instance(EnvironmentCore::class, $this->make(EnvironmentCore::class, [
            'defaultTimezone' => 'UTC',
            'language' => 'en-US',
        ]));
        app()->instance(LanguageCore::class, $this->make(LanguageCore::class, ['__' => fn ($key) => $key]));

        CarbonImmutable::mixin(new CarbonMacros('UTC', 'en-US', 'Y-m-d', 'H:i'));

        $reflection = new \ReflectionClass(EventDispatcher::class);
        foreach (self::DISPATCHER_PROPS as $prop) {
            $this->dispatcherSnapshot[$prop] = $reflection->getProperty($prop)->getValue();
        }

        $ticket = ['projectId' => self::PROJECT_A, 'status' => 3, 'sprint' => 0, 'dependingTicketId' => 0, 'milestoneid' => 0];
        $this->rows = [
            self::MILESTONE_ID => ['id' => self::MILESTONE_ID, 'headline' => 'Launch week', 'type' => 'milestone'] + $ticket,
            11 => ['id' => 11, 'headline' => 'Write release notes', 'type' => 'task', 'milestoneid' => self::MILESTONE_ID] + $ticket,
            12 => ['id' => 12, 'headline' => 'Update pricing page', 'type' => 'task', 'milestoneid' => self::MILESTONE_ID] + $ticket,
        ];
    }

    protected function tearDown(): void
    {
        $reflection = new \ReflectionClass(EventDispatcher::class);
        foreach ($this->dispatcherSnapshot as $prop => $value) {
            $reflection->getProperty($prop)->setValue(null, $value);
        }

        parent::tearDown();
    }

    public function test_moving_a_milestone_keeps_its_to_dos_linked_to_it(): void
    {
        $this->assertTrue($this->buildService()->moveTicket(self::MILESTONE_ID, self::PROJECT_B));

        $this->assertSame(self::PROJECT_B, (int) $this->rows[self::MILESTONE_ID]['projectId']);
        foreach ([11, 12] as $toDoId) {
            $this->assertSame(self::PROJECT_B, (int) $this->rows[$toDoId]['projectId'], "to-do $toDoId project");
            $this->assertSame(self::MILESTONE_ID, (int) $this->rows[$toDoId]['milestoneid'], "to-do $toDoId milestone");
        }
    }

    /**
     * A service over $this->rows: reads and patches go to the rows, statuses exist in both
     * projects and the caller may edit both projects.
     */
    private function buildService(): TicketsService
    {
        $ticketRepository = $this->make(TicketRepository::class, [
            'getTicket' => fn ($id) => isset($this->rows[(int) $id])
                ? $this->make(TicketModel::class, $this->rows[(int) $id])
                : false,
            'patchTicket' => function ($id, array $params): bool {
                foreach ($params as $field => $value) {
                    $this->rows[(int) $id][$field] = $value;
                }

                return true;
            },
            'getAllBySearchCriteria' => fn (array $searchCriteria): array => array_values(array_filter(
                $this->rows,
                fn (array $row): bool => (int) $row['milestoneid'] === (int) ($searchCriteria['milestone'] ?? -1),
            )),
            'getStateLabels' => fn (): array => [
                0 => ['name' => 'Done', 'statusType' => 'DONE'],
                3 => ['name' => 'New', 'statusType' => 'NEW'],
            ],
        ]);

        $service = new TicketsService(
            language: $this->make(LanguageCore::class, ['__' => fn ($key) => $key]),
            ticketRepository: $ticketRepository,
            timesheetsRepo: $this->make(TimesheetRepository::class),
            settingsRepo: $this->make(SettingRepository::class),
            projectService: $this->make(ProjectService::class, [
                'isUserAssignedToProject' => fn (): bool => true,
                'canHoldTodos' => fn (): bool => true,
                'getProjectRole' => fn (): string => '',
                'notifyProjectUsers' => fn (): null => null,
            ]),
            timesheetService: $this->make(TimesheetService::class, ['isClocked' => fn (): bool => false]),
            sprintService: $this->make(SprintService::class, ['getAllSprints' => fn (): array => []]),
            ticketHistoryRepo: $this->make(TicketHistory::class),
            goalcanvasService: $this->make(Goalcanvas::class),
            dateTimeHelper: $this->make(DateTimeHelper::class, ['userNow' => fn () => CarbonImmutable::now('UTC')]),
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
}
