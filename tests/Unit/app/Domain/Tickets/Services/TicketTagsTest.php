<?php

namespace Unit\app\Domain\Tickets\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Configuration\Environment as EnvironmentCore;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\Exceptions\NotFoundException;
use Leantime\Core\Exceptions\ValidationException;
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
use Leantime\Domain\Users\Repositories\Users as UserRepository;
use Unit\TestCase;

/**
 * Tickets::changeTags adds or removes single tags and keeps the to-do's other tags. The list is
 * changed under a row lock in the repository (changeTicketTags), simulated here by running the
 * change against one stored value.
 */
final class TicketTagsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const TEAM = [1, 2];

    private const STRINGS = [
        'notifications.assignee_not_on_project_team' => "%1\$s can't see the %2\$s project because they aren't on its team. Add them to the team first, or pick someone who is on it.",
        'notifications.collaborator_not_on_project_team' => "%1\$s can't see the %2\$s project because they aren't on its team. Add them to the team first, or leave them off.",
        'notifications.ticket_user_not_found' => 'There is no user with ID %s.',
        'notifications.ticket_user_id_invalid' => "'%s' is not a user ID. Use a user's ID number, or 0 for no one.",
    ];

    private string $storedTags = '';

    private int $tagWrites = 0;

    /** @var array<int, array<string, mixed>> Every patchTicket() write that reached the repository. */
    private array $patches = [];

    /** @var array<int, array<string, mixed>> Every addTicket() write that reached the repository. */
    private array $adds = [];

    /** @var array<int, array<string, mixed>> Every updateTicket() write that reached the repository. */
    private array $updates = [];

    /** @var array<int, array<int, mixed>> The collaborator lists patch() wrote. */
    private array $collaboratorWrites = [];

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
        session(['currentProject' => 7]);

        app()->instance(EnvironmentCore::class, $this->make(EnvironmentCore::class, [
            'defaultTimezone' => 'UTC',
            'language' => 'en-US',
        ]));
        app()->instance(LanguageCore::class, $this->language());
        app()->instance(UserRepository::class, $this->make(UserRepository::class, [
            'getUser' => fn ($id): array|false => match ((int) $id) {
                1 => ['id' => 1, 'firstname' => 'Gloria', 'lastname' => 'F'],
                2 => ['id' => 2, 'firstname' => 'Ana', 'lastname' => 'B'],
                64 => ['id' => 64, 'firstname' => 'Marcel', 'lastname' => 'H'],
                default => false,
            },
        ]));

        CarbonImmutable::mixin(new CarbonMacros('UTC', 'en-US', 'Y-m-d', 'H:i'));

        $reflection = new \ReflectionClass(EventDispatcher::class);
        foreach (self::DISPATCHER_PROPS as $prop) {
            $this->dispatcherSnapshot[$prop] = $reflection->getProperty($prop)->getValue();
        }

        $this->patches = [];
        $this->adds = [];
        $this->updates = [];
        $this->collaboratorWrites = [];
        $this->storedTags = '';
        $this->tagWrites = 0;
    }

    protected function tearDown(): void
    {
        $reflection = new \ReflectionClass(EventDispatcher::class);
        foreach ($this->dispatcherSnapshot as $prop => $value) {
            $reflection->getProperty($prop)->setValue(null, $value);
        }

        parent::tearDown();
    }

    public function test_one_tag_is_added_and_the_others_are_kept(): void
    {
        $this->storedTags = 'client, Urgent';
        $service = $this->buildService();

        $this->assertSame(['client', 'Urgent', 'waiting'], $service->changeTags(5, add: ['waiting']));
        $this->assertSame('client,Urgent,waiting', $this->storedTags);
        $this->assertSame(1, $this->tagWrites);
    }

    public function test_removing_matches_any_case_and_adding_an_existing_tag_changes_nothing(): void
    {
        $this->storedTags = 'client,Urgent';
        $service = $this->buildService();

        $this->assertSame(['client'], $service->changeTags(5, remove: 'urgent'));
        $this->assertSame(['client'], $service->changeTags(5, add: 'CLIENT'));
        $this->assertSame(1, $this->tagWrites, 'nothing is written when nothing changes');
        $this->assertSame(['waiting'], $service->changeTags(5, add: 'waiting, ', remove: ['client', 'missing']));
    }

    public function test_tag_changes_are_refused_without_tags_or_with_the_wrong_kind_of_value(): void
    {
        $service = $this->buildService();

        foreach ([[[], []], ['  ,', null], [[1, 2], []], [['ok'], 42], [['alpha,beta'], []], [[], ['a,b']]] as [$add, $remove]) {
            try {
                $service->changeTags(5, $add, $remove);
                $this->fail('Expected the change to be refused.');
            } catch (ValidationException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame(0, $this->tagWrites);
    }

    public function test_a_tag_list_longer_than_the_column_is_refused_and_not_written(): void
    {
        $service = $this->buildService();
        $this->storedTags = str_repeat('a', 250);

        try {
            $service->changeTags(5, add: 'tenletters');
            $this->fail('Expected the change to be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('255 characters', $e->getMessage());
        }
        $this->assertSame(str_repeat('a', 250), $this->storedTags);
        $this->assertSame(0, $this->tagWrites);
    }

    public function test_tags_of_a_to_do_that_does_not_exist_are_not_changed(): void
    {
        $this->expectException(NotFoundException::class);

        $this->buildService(ticketExists: false)->changeTags(404, add: 'x');
    }

    /**
     * A milestone's tags column holds its colour, so tag changes are refused instead of turning
     * #3399ff into "#3399ff,urgent".
     */
    public function test_a_milestone_s_tags_are_not_changed(): void
    {
        $this->storedTags = '#3399ff';

        try {
            $this->buildService(type: 'milestone')->changeTags(12, add: 'urgent');
            $this->fail('Expected a milestone to be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('#12 is a milestone', $e->getMessage());
        }
        $this->assertSame('#3399ff', $this->storedTags);
        $this->assertSame(0, $this->tagWrites);
    }

    private function language(): LanguageCore
    {
        return $this->make(LanguageCore::class, ['__' => fn ($key) => self::STRINGS[$key] ?? $key]);
    }

    /**
     * A service whose tickets all live in project 7; writes always succeed.
     *
     * @param  array<int, int>  $storedCollaborators
     */
    private function buildService(int $storedAssignee = 1, array $storedCollaborators = [], bool $ticketExists = true, string $type = 'task'): TicketsService
    {
        $ticketRepository = $this->make(TicketRepository::class, [
            'changeTicketTags' => function ($id, $projectId, callable $change): bool {
                // The lock is taken on the to-do in the project the caller was authorized for.
                $this->assertSame(7, $projectId);
                $new = $change($this->storedTags);
                if ($new === $this->storedTags) {
                    return false;
                }
                $this->storedTags = $new;
                $this->tagWrites++;

                return true;
            },
            'getTicket' => fn ($id) => ! $ticketExists ? false : $this->make(TicketModel::class, [
                'id' => (int) $id,
                'projectId' => 7,
                'headline' => 'T'.$id,
                'type' => $type,
                'status' => 3,
                'editorId' => $storedAssignee,
                'collaborators' => $storedCollaborators,
                'dependingTicketId' => 0,
            ]),
            'patchTicket' => function ($id, $values): bool {
                $this->patches[] = $values;

                return true;
            },
            'addTicket' => function ($values): int {
                $this->adds[] = $values;

                return 77;
            },
            'updateTicket' => function ($values): bool {
                $this->updates[] = $values;

                return true;
            },
            'removeCollaborators' => fn (): bool => true,
            'addCollaborators' => function ($id, $collaborators): bool {
                $this->collaboratorWrites[] = $collaborators;

                return true;
            },
            'getStateLabels' => fn (): array => [
                0 => ['name' => 'Done', 'statusType' => 'DONE'],
                3 => ['name' => 'New', 'statusType' => 'NEW'],
            ],
        ]);

        $service = new TicketsService(
            language: $this->language(),
            ticketRepository: $ticketRepository,
            timesheetsRepo: $this->make(TimesheetRepository::class),
            settingsRepo: $this->make(SettingRepository::class),
            projectService: $this->make(ProjectService::class, [
                'isUserAssignedToProject' => fn ($userId, $projectId): bool => (int) $projectId === 7 && in_array((int) $userId, self::TEAM, true),
                'getProject' => fn ($id): array => ['id' => (int) $id, 'name' => 'Customer Service'],
                'getProjectRole' => fn (): string => '',
                'notifyProjectUsers' => fn (): null => null,
            ]),
            timesheetService: $this->make(TimesheetService::class, ['isClocked' => fn (): bool => false]),
            sprintService: $this->make(SprintService::class),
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
