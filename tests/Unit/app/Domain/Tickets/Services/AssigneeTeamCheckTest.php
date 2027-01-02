<?php

namespace Unit\app\Domain\Tickets\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Configuration\Environment as EnvironmentCore;
use Leantime\Core\Events\EventDispatcher;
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
use Leantime\Domain\Tickets\Exceptions\AssigneeCannotSeeProjectException;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Repositories\TicketHistory;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Tickets\Services\Tickets as TicketsService;
use Leantime\Domain\Timesheets\Repositories\Timesheets as TimesheetRepository;
use Leantime\Domain\Timesheets\Services\Timesheets as TimesheetService;
use Leantime\Domain\Users\Repositories\Users as UserRepository;
use Unit\TestCase;

/**
 * A task can only be assigned to (or shared with) someone who can see its project. Someone
 * outside the team can't open the task and is never told about it.
 *
 * Project 7 ("Customer Service") has users 1 (the caller) and 2 on its team; user 64 exists but
 * isn't on it; user 999 doesn't exist.
 */
final class AssigneeTeamCheckTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const TEAM = [1, 2];

    private const STRINGS = [
        'notifications.assignee_not_on_project_team' => "%1\$s can't see the %2\$s project because they aren't on its team. Add them to the team first, or pick someone who is on it.",
        'notifications.collaborator_not_on_project_team' => "%1\$s can't see the %2\$s project because they aren't on its team. Add them to the team first, or leave them off.",
        'notifications.ticket_user_not_found' => 'There is no user with ID %s.',
        'notifications.ticket_user_id_invalid' => "'%s' is not a user ID. Use a user's ID number, or 0 for no one.",
    ];

    /** @var array<int, array<string, mixed>> Every patchTicket() write that reached the repository. */
    private array $patches = [];

    /** @var array<int, array<string, mixed>> Every addTicket() write that reached the repository. */
    private array $adds = [];

    /** @var array<int, array<string, mixed>> Every updateTicket() write that reached the repository. */
    private array $updates = [];

    /** @var array<int, int> Tickets delticket() removed. */
    private array $deleted = [];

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
    }

    protected function tearDown(): void
    {
        $reflection = new \ReflectionClass(EventDispatcher::class);
        foreach ($this->dispatcherSnapshot as $prop => $value) {
            $reflection->getProperty($prop)->setValue(null, $value);
        }

        parent::tearDown();
    }

    public function test_assigning_someone_outside_the_team_is_refused_and_nothing_is_written(): void
    {
        try {
            $this->buildService()->patchTicket(5, ['editorId' => 64]);
            $this->fail('Expected the assignment to be refused.');
        } catch (AssigneeCannotSeeProjectException $e) {
            $this->assertSame('editorId', $e->field);
            $this->assertSame(64, $e->userId);
            $this->assertSame('Marcel H', $e->userName);
            $this->assertSame(7, $e->projectId);
            $this->assertSame('Customer Service', $e->projectName);
            $this->assertSame(
                "Marcel H can't see the Customer Service project because they aren't on its team. Add them to the team first, or pick someone who is on it.",
                $e->getClientMessage(),
            );
        }

        $this->assertSame([], $this->patches);
    }

    public function test_assigning_a_team_member_or_unassigning_is_allowed(): void
    {
        $service = $this->buildService();

        $this->assertTrue($service->patchTicket(5, ['editorId' => 2]));
        $this->assertTrue($service->patchTicket(5, ['editorId' => 0]));
        $this->assertTrue($service->patchTicket(5, ['editorId' => '']));
        $this->assertCount(3, $this->patches);
    }

    public function test_an_old_task_already_assigned_outside_the_team_still_saves(): void
    {
        $service = $this->buildService(storedAssignee: 64, storedCollaborators: [64]);

        // Re-sending the same assignee, or editing something else, is not a new assignment.
        $this->assertTrue($service->patchTicket(5, ['editorId' => 64, 'headline' => 'Renamed']));
        $this->assertTrue($service->patchTicket(5, ['headline' => 'Renamed again']));
        $this->assertTrue($service->patchTicket(5, ['collaborators' => [64, 2]]));
    }

    public function test_adding_a_collaborator_outside_the_team_is_refused(): void
    {
        try {
            $this->buildService()->patchTicket(5, ['collaborators' => [2, 64]]);
            $this->fail('Expected the collaborator to be refused.');
        } catch (AssigneeCannotSeeProjectException $e) {
            $this->assertSame('collaborators', $e->field);
            $this->assertSame(64, $e->userId);
            $this->assertStringEndsWith('or leave them off.', $e->getClientMessage());
        }
    }

    public function test_an_unchanged_outside_assignee_is_not_added_as_a_collaborator(): void
    {
        // An old task assigned outside the team keeps its assignee, but that doesn't make the
        // outsider a new collaborator: the collaborator relationship is new and is checked.
        $service = $this->buildService(storedAssignee: 64);

        try {
            $service->patchTicket(5, ['editorId' => 64, 'collaborators' => [64]]);
            $this->fail('Expected the collaborator to be refused.');
        } catch (AssigneeCannotSeeProjectException $e) {
            $this->assertSame('collaborators', $e->field);
            $this->assertSame(64, $e->userId);
        }

        $this->assertSame([], $this->patches);
    }

    public function test_a_new_team_assignee_can_also_be_a_collaborator(): void
    {
        $this->assertTrue($this->buildService()->patchTicket(5, ['editorId' => 2, 'collaborators' => [2]]));
    }

    public function test_a_user_id_that_does_not_exist_is_named(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('There is no user with ID 999.');

        $this->buildService()->patchTicket(5, ['editorId' => 999]);
    }

    /**
     * The repository writes the value as sent, so anything but a whole, non-negative id must be
     * refused rather than cast (true would be stored as user 1, 2.5 checked as user 2).
     */
    public function test_malformed_assignee_ids_are_refused_not_cast(): void
    {
        $service = $this->buildService();

        foreach ([[true, "'true' is not a user ID."], [2.5, "'2.5' is not a user ID."], [-3, "'-3' is not a user ID."], ['2abc', "'2abc' is not a user ID."], ['02', "'02' is not a user ID."], [[2], "'array' is not a user ID."]] as [$value, $start]) {
            try {
                $service->patchTicket(5, ['editorId' => $value]);
                $this->fail('Expected '.var_export($value, true).' to be refused.');
            } catch (ValidationException $e) {
                $this->assertNotInstanceOf(AssigneeCannotSeeProjectException::class, $e);
                $this->assertStringStartsWith($start, $e->getClientMessage());
            }
        }

        $this->assertSame([], $this->patches);
        $this->assertTrue($service->patchTicket(5, ['editorId' => '2']));
        $this->assertTrue($service->patchTicket(5, ['editorId' => '0']));
        $this->assertTrue($service->patchTicket(5, ['editorId' => null]));
    }

    public function test_malformed_collaborator_ids_are_refused(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("'1.5' is not a user ID.");

        $this->buildService()->patchTicket(5, ['collaborators' => [2, 1.5]]);
    }

    public function test_collaborators_as_a_comma_list_are_checked_too(): void
    {
        $this->expectException(AssigneeCannotSeeProjectException::class);

        $this->buildService()->patchTicket(5, ['collaborators' => '2, 64']);
    }

    /**
     * A comma list was only parsed for the check: patch() then cleared the collaborators and
     * the create paths handed the repository a string. The parsed ids are what gets written.
     */
    /**
     * Both add paths read the milestone under each name the API uses (milestoneid wins) and
     * refuse a value that isn't a milestone ID instead of casting it: 12.9 would land in
     * milestone 12, a word in no milestone.
     */
    public function test_the_milestone_of_a_new_to_do_is_read_and_checked_on_both_add_paths(): void
    {
        $service = $this->buildService();

        $service->quickAddTicket(['headline' => 'A', 'projectId' => 7, 'milestone' => '786']);
        $service->addTicket(['headline' => 'B', 'projectId' => 7, 'editorId' => 1, 'milestoneId' => 12]);
        $service->quickAddTicket(['headline' => 'C', 'projectId' => 7, 'milestone' => 3, 'milestoneid' => 5]);
        $service->addTicket(['headline' => 'D', 'projectId' => 7, 'editorId' => 1]);
        $this->assertSame([786, 12, 5, ''], array_column($this->adds, 'milestoneid'));

        foreach (['12.9', 'not-a-milestone', -1, [4]] as $bad) {
            foreach (['quickAddTicket', 'addTicket'] as $method) {
                try {
                    $service->{$method}(['headline' => 'E', 'projectId' => 7, 'editorId' => 1, 'milestoneId' => $bad]);
                    $this->fail($method.' refuses '.json_encode($bad));
                } catch (ValidationException $e) {
                    $this->assertStringContainsString('milestone ID', $e->getMessage());
                }
            }
        }
        $this->assertCount(4, $this->adds, 'nothing more was written');
    }

    /** An edit reads the same names; the other two used to be left out while the answer said saved. */
    public function test_an_edit_takes_the_milestone_under_each_of_its_names(): void
    {
        $service = $this->buildService();
        $saved = function (array $sent) use ($service): mixed {
            $this->updates = [];
            $this->assertTrue($service->updateTicket(['id' => 5] + $sent));

            return $this->updates[0]['milestoneid'];
        };

        $this->assertSame(12, $saved(['milestoneid' => 12]));
        $this->assertSame(12, $saved(['milestoneId' => '12']));
        $this->assertSame(12, $saved(['milestone' => 12]));
        $this->assertSame(5, $saved(['milestoneid' => 5, 'milestone' => 12]), 'milestoneid wins');
        $this->assertSame(0, $saved(['milestone' => 0]), '0 takes it out of its milestone');
        $this->assertSame('', $saved(['milestoneId' => '']), 'so does an empty value');
        $this->assertSame(4, $saved(['headline' => 'Renamed']), 'an edit without a milestone keeps the stored one');

        $this->updates = [];
        foreach (['12.9', 'not-a-milestone', -1, [4]] as $bad) {
            try {
                $service->updateTicket(['id' => 5, 'milestone' => $bad]);
                $this->fail('refuses '.json_encode($bad));
            } catch (ValidationException $e) {
                $this->assertStringContainsString('milestone ID', $e->getMessage());
            }
        }
        $this->assertSame([], $this->updates, 'nothing was written');
    }

    /** Changing single fields, like assistants do: the column is a number, so a name used to be saved as "no milestone". */
    public function test_a_single_field_edit_refuses_a_milestone_that_is_not_an_id(): void
    {
        $service = $this->buildService();

        foreach (['Release 1', '12.9', -1, [4]] as $bad) {
            try {
                $service->patchTicket(5, ['headline' => 'Renamed', 'milestone' => $bad]);
                $this->fail('refuses '.json_encode($bad));
            } catch (ValidationException $e) {
                $this->assertStringContainsString('milestone ID', $e->getMessage());
            }
        }
        $this->assertSame([], $this->patches, 'nothing was written');

        foreach ([[12, 12], ['12', 12], [0, 0], ['0', 0], ['', '']] as [$sent, $saved]) {
            $this->patches = [];
            $this->assertTrue($service->patchTicket(5, ['milestoneid' => $sent]));
            $this->assertSame($saved, $this->patches[0]['milestoneid']);
        }
    }

    /**
     * The list and board quick-add forms copy the milestone filter, which can hold several IDs.
     * They send the first, as quick add always saved it, so the to-do is still added.
     */
    public function test_quick_add_from_a_list_filtered_by_several_milestones_uses_the_first(): void
    {
        $this->assertSame('786', TicketsService::milestoneFromQuickAddFilter('786,12'));
        $this->assertSame('786', TicketsService::milestoneFromQuickAddFilter(['786', '12']));
        $this->assertSame('0', TicketsService::milestoneFromQuickAddFilter('0'));
        $this->assertSame('', TicketsService::milestoneFromQuickAddFilter(''));
        $this->assertSame('', TicketsService::milestoneFromQuickAddFilter(null));

        $service = $this->buildService();
        $service->quickAddTicket(['headline' => 'From the list', 'projectId' => 7, 'milestone' => TicketsService::milestoneFromQuickAddFilter('786,12')]);
        $this->assertSame(786, $this->adds[0]['milestoneid']);
    }

    /**
     * The program boards (kanban, table, list) send the milestone filter as it is, so the to-do
     * goes into the first milestone here too. In a milestone swimlane, the swimlane's counts.
     */
    public function test_quick_add_on_a_program_board_filtered_by_several_milestones_uses_the_first(): void
    {
        $service = $this->buildService();
        $add = fn (array $fields, ?string $swimlane = null, ?string $groupBy = null): array => $service->quickAddProgramTicket(
            $fields + ['headline' => 'From the program board', 'editorId' => 1], $swimlane, $groupBy, false, 7, 'new'
        );

        foreach (['786,12', '786', '0,12', '', null] as $filter) {
            $result = $add(['milestone' => $filter]);
            $this->assertTrue($result['success'], json_encode($filter).': '.$result['message']);
        }
        $this->assertTrue($add([])['success'], 'no milestone sent');
        $this->assertTrue($add(['milestone' => '786,12'], '12', 'milestoneid')['success']);

        $this->assertSame([786, 786, 0, '', '', '', 12], array_column($this->adds, 'milestoneid'));
    }

    public function test_a_comma_list_of_collaborators_is_saved_on_every_path(): void
    {
        $service = $this->buildService();

        $this->assertTrue($service->patchTicket(5, ['collaborators' => '2, 1']));
        $this->assertSame([[2, 1]], $this->collaboratorWrites);

        $this->assertSame(77, $service->quickAddTicket(['headline' => 'Quick', 'projectId' => 7, 'collaborators' => '2,1']));
        $this->assertSame([2, 1], $this->adds[0]['collaborators']);

        $this->assertSame(77, $service->addTicket(['headline' => 'Full', 'projectId' => 7, 'editorId' => 1, 'collaborators' => '2']));
        $this->assertSame([2], $this->adds[1]['collaborators']);

        $this->assertTrue($service->updateTicket(['id' => 5, 'headline' => 'Edited', 'collaborators' => '2, 1,']));
        $this->assertSame([2, 1], $this->updates[0]['collaborators']);
    }

    /**
     * A to-do with logged time isn't deleted, on every path (JSON-RPC, MCP, the subtask list),
     * not only behind the delete screen's canDelete() check. It's reported, not thrown, as
     * delete() reports its other refusals.
     */
    public function test_delete_refuses_a_to_do_with_logged_time(): void
    {
        $withTime = $this->buildService(timesheets: $this->make(TimesheetRepository::class, ['hasTimeOnTicket' => fn (): bool => true]));

        $this->assertSame(['msg' => 'notifications.ticket_delete_has_time', 'type' => 'error'], $withTime->delete(5));
        $this->assertSame([], $this->deleted);

        $this->assertTrue($this->buildService()->delete(5));
        $this->assertSame([5], $this->deleted);
    }

    public function test_delete_milestone_on_a_to_do_keeps_the_logged_time_check(): void
    {
        $withTime = $this->buildService(timesheets: $this->make(TimesheetRepository::class, ['hasTimeOnTicket' => fn (): bool => true]));

        $this->assertSame(['msg' => 'notifications.ticket_delete_has_time', 'type' => 'error'], $withTime->deleteMilestone(5));
        $this->assertSame([], $this->deleted);
    }

    /**
     * The delete screen asks canDelete() before offering the button: the same decision as
     * delete(), with the same reason to show.
     */
    public function test_the_delete_screen_uses_the_same_check_as_delete(): void
    {
        $withTime = $this->buildService(timesheets: $this->make(TimesheetRepository::class, ['hasTimeOnTicket' => fn (): bool => true]));

        try {
            $withTime->canDelete(5);
            $this->fail('Expected the delete screen to refuse a to-do with logged time.');
        } catch (\Exception $e) {
            $this->assertSame('notifications.ticket_delete_has_time', $e->getMessage());
        }

        $this->assertTrue($this->buildService()->canDelete(5));
    }

    /**
     * addSubtask() is the one way subtasks are created (form, dashboard, app via upsertSubtask(),
     * JSON-RPC, MCP). The subtask goes in its parent's project, is assigned to the caller unless
     * someone on the team is named, and starts in the project's NEW status.
     */
    public function test_add_subtask_uses_the_parent_and_checks_the_assignee(): void
    {
        $service = $this->buildService();

        $this->assertSame(77, $service->addSubtask(5, ['headline' => 'Buy paint']));
        $this->assertSame(77, $service->addSubtask(5, ['headline' => 'Tape the walls', 'editorId' => 2, 'storypoints' => 3]));
        $this->assertSame(77, $service->addSubtask(5, ['headline' => 'Someone, later', 'editorId' => 0]));

        $this->assertSame([7, 7, 7], array_column($this->adds, 'projectId'));
        $this->assertSame([5, 5, 5], array_column($this->adds, 'dependingTicketId'));
        $this->assertSame(['subtask', 'subtask', 'subtask'], array_column($this->adds, 'type'));
        $this->assertSame([1, 2, 0], array_column($this->adds, 'editorId'), 'left out: the caller; 0: nobody');
        $this->assertSame([3, 3, 3], array_column($this->adds, 'status'));
        $this->assertSame(3, $this->adds[1]['storypoints']);

        try {
            $service->addSubtask(5, ['headline' => 'Paint', 'editorId' => 64]);
            $this->fail('Expected the assignment to be refused.');
        } catch (AssigneeCannotSeeProjectException $e) {
            $this->assertSame(64, $e->userId);
        }
        $this->assertCount(3, $this->adds);

        // The form, dashboard and app keep getting true/false from upsertSubtask().
        $this->assertTrue($service->upsertSubtask(['headline' => 'Second coat', 'subtaskId' => 'new'], 5));
        $this->assertFalse($service->upsertSubtask(['headline' => ' ', 'subtaskId' => 'new'], 5));
        $this->assertCount(4, $this->adds);
    }

    public function test_add_subtask_refuses_a_missing_headline_and_malformed_assignee_ids(): void
    {
        $service = $this->buildService();

        foreach ([['editorId' => 1], ['headline' => ''], ['headline' => 'Paint', 'editorId' => 1.5], ['headline' => 'Paint', 'editorId' => true], ['headline' => 'Paint', 'editorId' => '01']] as $values) {
            try {
                $service->addSubtask(5, $values);
                $this->fail('Expected '.json_encode($values).' to be refused.');
            } catch (ValidationException) {
            }
        }

        $this->assertSame([], $this->adds);
    }

    /**
     * Plain text from JSON-RPC or MCP keeps its line breaks once stored as HTML; editor HTML is
     * stored as it came.
     */
    public function test_quick_add_and_patch_keep_line_breaks_of_plain_text(): void
    {
        $service = $this->buildService();

        $service->quickAddTicket(['headline' => 'From the meeting', 'projectId' => 7, 'description' => "Agenda:\n- budget\n- hiring"]);
        $service->quickAddTicket(['headline' => 'From the editor', 'projectId' => 7, 'description' => '<p>Already <b>HTML</b></p>']);
        $service->patchTicket(5, ['description' => "Line one\nLine two"]);
        $service->patchTicket(5, ['DESCRIPTION' => "Upper\ncase"]);

        $this->assertSame('<p>Agenda:</p><ul><li>budget</li><li>hiring</li></ul>', preg_replace('/>\s+</', '><', $this->adds[0]['description']));
        $this->assertSame('<p>Already <b>HTML</b></p>', $this->adds[1]['description']);
        $this->assertSame('<p>Line one<br>Line two</p>', $this->patches[0]['description']);
        $this->assertSame('<p>Upper<br>case</p>', $this->patches[1]['description']);

        // Subtasks go through addSubtask(), which converts plain text the same way.
        $service->addSubtask(5, ['headline' => 'Subtask from the meeting', 'description' => "Step one\nStep two"]);
        $this->assertSame('<p>Step one<br>Step two</p>', $this->adds[2]['description']);
    }

    public function test_quick_add_refuses_an_outside_assignee_and_defaults_to_the_caller(): void
    {
        $service = $this->buildService();

        try {
            $service->quickAddTicket(['headline' => 'Reply to customer', 'projectId' => 7, 'editorId' => 64]);
            $this->fail('Expected the assignment to be refused.');
        } catch (AssigneeCannotSeeProjectException $e) {
            $this->assertSame(64, $e->userId);
        }
        $this->assertSame([], $this->adds);

        $this->assertSame(77, $service->quickAddTicket(['headline' => 'Reply to customer', 'projectId' => 7]));
        $this->assertSame(1, $this->adds[0]['editorId']);
    }

    public function test_the_board_quick_add_shows_the_refusal_instead_of_failing(): void
    {
        $result = $this->buildService()->quickAddTicketFromKanban(
            ['headline' => 'Reply to customer', 'projectId' => 7, 'status' => 3],
            '64',
            'editorId',
        );

        $this->assertFalse($result['success']);
        $this->assertStringStartsWith("Marcel H can't see the Customer Service project", $result['message']);
        $this->assertSame([], $this->adds);
    }

    public function test_the_board_quick_add_shows_an_unknown_user_the_same_way(): void
    {
        $result = $this->buildService()->quickAddTicketFromKanban(
            ['headline' => 'Reply to customer', 'projectId' => 7, 'status' => 3],
            '999',
            'editorId',
        );

        $this->assertFalse($result['success']);
        $this->assertSame('There is no user with ID 999.', $result['message']);
        $this->assertSame('There is no user with ID 999.', session('quickadd_reopen')['error']);
        $this->assertSame([], $this->adds);
    }

    public function test_add_ticket_refuses_an_outside_collaborator(): void
    {
        $this->expectException(AssigneeCannotSeeProjectException::class);

        $this->buildService()->addTicket([
            'headline' => 'Reply to customer',
            'projectId' => 7,
            'editorId' => 2,
            'collaborators' => [64],
        ]);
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
    private function buildService(int $storedAssignee = 1, array $storedCollaborators = [], ?TimesheetRepository $timesheets = null): TicketsService
    {
        $ticketRepository = $this->make(TicketRepository::class, [
            'getTicket' => fn ($id) => $this->make(TicketModel::class, [
                'id' => (int) $id,
                'projectId' => 7,
                'headline' => 'T'.$id,
                'type' => 'task',
                'status' => 3,
                'editorId' => $storedAssignee,
                'collaborators' => $storedCollaborators,
                'dependingTicketId' => 0,
                'milestoneid' => 4,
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
            'withLockedTickets' => fn ($ids, $write) => $write(),
            'delticket' => function ($id): bool {
                $this->deleted[] = (int) $id;

                return true;
            },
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
            timesheetsRepo: $timesheets ?? $this->make(TimesheetRepository::class, ['hasTimeOnTicket' => fn (): bool => false]),
            settingsRepo: $this->make(SettingRepository::class),
            projectService: $this->make(ProjectService::class, [
                'canHoldTodos' => true,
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
