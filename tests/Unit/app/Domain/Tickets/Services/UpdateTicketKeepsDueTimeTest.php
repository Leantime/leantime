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
use Leantime\Domain\Notifications\Models\Notification as NotificationModel;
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
 * The to-do window's time fields take hours and minutes. Saving the window without touching
 * the due date used to turn a stored 22:59:59 into 22:59:00, which counted as a due date change
 * and sent a "changed the due date" notification.
 */
final class UpdateTicketKeepsDueTimeTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<string, mixed>|null */
    private ?array $written = null;

    private ?NotificationModel $notification = null;

    protected function setUp(): void
    {
        parent::setUp();

        session([
            'usersettings.timezone' => 'UTC',
            'usersettings.language' => 'en-US',
            'usersettings.date_format' => 'Y-m-d',
            'usersettings.time_format' => 'H:i',
            'userdata' => ['id' => 1, 'role' => 'editor', 'name' => 'Ada'],
        ]);

        app()->instance(EnvironmentCore::class, $this->make(EnvironmentCore::class, [
            'defaultTimezone' => 'UTC',
            'language' => 'en-US',
        ]));

        CarbonImmutable::mixin(new CarbonMacros('UTC', 'en-US', 'Y-m-d', 'H:i'));
    }

    private function storedTicket(): TicketModel
    {
        return $this->make(TicketModel::class, [
            'id' => 5,
            'type' => 'task',
            'projectId' => 7,
            'headline' => 'Finalize dishes',
            'editorId' => 2,
            'status' => 3,
            'date' => '2026-03-04 09:15:00',
            'dateToFinish' => '2026-12-22 22:59:59',
            'editFrom' => '2026-12-20 08:00:00',
            'editTo' => '2026-12-22 17:30:45',
            'collaborators' => [],
        ]);
    }

    private function service(): TicketsService
    {
        $service = new TicketsService(
            language: $this->make(LanguageCore::class, ['__' => fn ($key) => $key]),
            ticketRepository: $this->make(TicketRepository::class, [
                'getTicket' => fn (): TicketModel => $this->storedTicket(),
                'getStateLabels' => fn (): array => [3 => ['name' => 'In progress', 'statusType' => 'INPROGRESS']],
                'updateTicket' => function (array $values, $id): bool {
                    $this->written = $values;

                    return true;
                },
            ]),
            timesheetsRepo: $this->make(TimesheetRepository::class),
            settingsRepo: $this->make(SettingRepository::class),
            projectService: $this->make(ProjectService::class, [
                'isUserAssignedToProject' => fn (): bool => true,
                'notifyProjectUsers' => function (NotificationModel $notification): void {
                    $this->notification = $notification;
                },
            ]),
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
     * What the to-do window posts: dates and times as the person sees them, to the minute.
     *
     * @return array<string, mixed>
     */
    private function windowPost(array $override = []): array
    {
        return array_merge([
            'id' => 5,
            'headline' => 'Finalize dishes (renamed)',
            'projectId' => 7,
            'status' => 3,
            'editorId' => 2,
            'dateToFinish' => '2026-12-22',
            'timeToFinish' => '22:59',
            'editFrom' => '2026-12-20',
            'timeFrom' => '08:00',
            'editTo' => '2026-12-22',
            'timeTo' => '17:30',
        ], $override);
    }

    public function test_an_untouched_due_date_keeps_its_stored_seconds(): void
    {
        $this->assertTrue($this->service()->updateTicket($this->windowPost()));

        $this->assertSame('2026-12-22 22:59:59', $this->written['dateToFinish']);
        $this->assertSame('2026-12-22 17:30:45', $this->written['editTo']);
        $this->assertSame('2026-12-20 08:00:00', $this->written['editFrom']);
    }

    public function test_an_untouched_due_date_sends_no_due_date_notification(): void
    {
        $this->service()->updateTicket($this->windowPost());

        $this->assertInstanceOf(NotificationModel::class, $this->notification);
        $this->assertStringNotContainsString('due_date', (string) $this->notification->message);
    }

    public function test_a_changed_due_time_is_saved_and_announced(): void
    {
        $this->service()->updateTicket($this->windowPost(['timeToFinish' => '18:00']));

        $this->assertSame('2026-12-22 18:00:00', $this->written['dateToFinish']);
        $this->assertStringContainsString('due_date', (string) $this->notification->message);
    }

    public function test_a_cleared_due_date_is_cleared(): void
    {
        $this->service()->updateTicket($this->windowPost(['dateToFinish' => '', 'timeToFinish' => '']));

        $this->assertSame('', $this->written['dateToFinish']);
    }

    public function test_a_date_sent_with_seconds_is_saved_as_sent(): void
    {
        $this->service()->updateTicket($this->windowPost([
            'dateToFinish' => '2026-12-22 22:59:30',
            'timeToFinish' => '',
            'editTo' => '2026-12-22T17:30:10Z',
            'timeTo' => '',
        ]));

        $this->assertSame('2026-12-22 22:59:30', $this->written['dateToFinish']);
        $this->assertSame('2026-12-22 17:30:10', $this->written['editTo']);
    }

    public function test_a_compact_timestamp_with_seconds_is_saved_as_sent(): void
    {
        $this->service()->updateTicket($this->windowPost(['dateToFinish' => '20261222T225930Z', 'timeToFinish' => '']));

        $this->assertSame('2026-12-22 22:59:30', $this->written['dateToFinish']);
    }

    /**
     * A date the server couldn't read used to come back empty, and saving any other field of the
     * to-do then erased the due date.
     */
    public function test_a_date_that_cannot_be_read_keeps_the_stored_one(): void
    {
        $this->service()->updateTicket($this->windowPost(['dateToFinish' => 'someday', 'editFrom' => '?, 20-?-26']));

        $this->assertSame('Finalize dishes (renamed)', $this->written['headline']);
        $this->assertSame('2026-12-22 22:59:59', $this->written['dateToFinish']);
        $this->assertSame('2026-12-20 08:00:00', $this->written['editFrom']);
    }
}
