<?php

namespace Unit\app\Domain\Notifications\Services;

use Leantime\Core\Language as LanguageCore;
use Leantime\Domain\Notifications\Repositories\Notifications as NotificationRepository;
use Leantime\Domain\Notifications\Services\Notifications;
use Leantime\Domain\Users\Repositories\Users as UserRepository;
use Unit\TestCase;

/**
 * Unit tests for the flash-notification orchestration extracted from the
 * Notifications GetLatestGrowl controller into the Notifications service.
 */
class NotificationsServiceTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /**
     * Builds a Notifications service with stubbed dependencies. The
     * consumeFlashNotification logic only touches the session, so the
     * collaborators just need to exist.
     */
    private function makeService(): Notifications
    {
        return new Notifications(
            $this->make(NotificationRepository::class),
            $this->make(UserRepository::class),
            $this->make(LanguageCore::class),
        );
    }

    public function test_consume_flash_notification_returns_null_when_empty(): void
    {
        session(['notification' => '']);

        $service = $this->makeService();

        $this->assertNull($service->consumeFlashNotification());
    }

    public function test_consume_flash_notification_returns_payload_and_clears_session(): void
    {
        session(['notification' => 'Saved!']);
        session(['notificationType' => 'success']);
        session(['eventId' => 'ticket-42']);

        $service = $this->makeService();

        $payload = $service->consumeFlashNotification();

        $this->assertSame([
            'notification' => 'Saved!',
            'type' => 'success',
            'eventId' => 'ticket-42',
        ], $payload);

        // Read-once: session keys are cleared after consumption.
        $this->assertSame('', session('notification'));
        $this->assertSame('', session('notificationType'));
        $this->assertSame('', session('eventId'));
    }

    public function test_consume_flash_notification_defaults_missing_type_and_event(): void
    {
        session()->forget('notificationType');
        session()->forget('eventId');
        session(['notification' => 'Hello']);

        $service = $this->makeService();

        $payload = $service->consumeFlashNotification();

        $this->assertSame([
            'notification' => 'Hello',
            'type' => '',
            'eventId' => '',
        ], $payload);
    }

    // ---------------------------------------------------------------------
    // markRead() — session-based JSON-RPC wrapper (must target the session user)
    // ---------------------------------------------------------------------

    public function test_mark_read_all_targets_the_session_user(): void
    {
        session(['userdata' => ['id' => 42]]);

        $capturedUserId = null;
        $repo = $this->make(NotificationRepository::class, [
            'markAllNotificationRead' => function ($userId, ...$rest) use (&$capturedUserId) {
                $capturedUserId = $userId;

                return true;
            },
        ]);

        $service = new Notifications(
            $repo,
            $this->make(UserRepository::class),
            $this->make(LanguageCore::class),
        );

        $this->assertTrue($service->markRead('all'));
        $this->assertSame(42, $capturedUserId, "markRead('all') must use the session user");
    }

    public function test_mark_read_specific_id_delegates_to_repo(): void
    {
        session(['userdata' => ['id' => 7]]);

        $calledWith = null;
        $repo = $this->make(NotificationRepository::class, [
            'markNotificationRead' => function ($id, ...$rest) use (&$calledWith) {
                $calledWith = $id;

                return true;
            },
        ]);

        $service = new Notifications(
            $repo,
            $this->make(UserRepository::class),
            $this->make(LanguageCore::class),
        );

        $this->assertTrue($service->markRead(5));
        $this->assertSame(5, $calledWith);
    }

    public function test_a_batch_mention_is_one_notice_for_active_people_about_no_single_to_do(): void
    {
        $added = [];
        $mailed = [];
        $repository = $this->make(NotificationRepository::class, [
            'addNotifications' => function (array $notifications) use (&$added) {
                array_push($added, ...$notifications);

                return true;
            },
        ]);
        $users = $this->make(UserRepository::class, [
            'getUser' => fn ($id) => match ((int) $id) {
                // Some installs store the status in upper case.
                8 => ['id' => 8, 'status' => 'A', 'username' => 'eve@example.com'],
                9 => ['id' => 9, 'status' => 'i', 'username' => 'gone@example.com'],
                10 => ['id' => 10, 'status' => 'a', 'username' => 'outside@example.com'],
                default => false,
            },
        ]);
        // Person 10 can't open project 9.
        $projects = $this->make(\Leantime\Domain\Projects\Repositories\Projects::class, [
            'isUserAssignedToProject' => fn ($userId, $projectId) => (int) $userId !== 10,
        ]);
        app()->instance(\Leantime\Core\Mailer::class, $this->make(\Leantime\Core\Mailer::class, [
            'setContext' => fn () => null,
            'setSubject' => fn () => null,
            'setHtml' => fn () => null,
            'sendMail' => function (array $to) use (&$mailed) {
                $mailed[] = $to;

                return true;
            },
        ]));
        $service = new Notifications($repository, $users, $this->make(LanguageCore::class, ['__' => fn ($key) => $key]), $projects);

        $service->notifyBatchMention(8, 'Ada mentioned you in 3 imported to-dos in Website.', 'http://localhost/projects/changeCurrentProject/9', 1, 9, [21, 22, 23]);
        $service->notifyBatchMention(9, 'Ada mentioned you in 1 imported to-do in Website.', 'http://localhost/projects/changeCurrentProject/9', 1, 9, [24]);
        $service->notifyBatchMention(10, 'Ada mentioned you in 1 imported to-do in Website.', 'http://localhost/projects/changeCurrentProject/9', 1, 9, [25]);

        $this->assertCount(4, $added, 'only active people who can open the project: the notice and a record per to-do');
        $this->assertSame([8, 'mention', 'tickets', null, '0'], [$added[0]['userId'], $added[0]['type'], $added[0]['module'], $added[0]['moduleId'], $added[0]['read']]);
        $this->assertSame('Ada mentioned you in 3 imported to-dos in Website.', $added[0]['message']);
        $records = array_slice($added, 1);
        $this->assertSame([21, 22, 23], array_column($records, 'moduleId'), 'the next import or edit finds these');
        $this->assertSame([NotificationRepository::MENTION_RECORD], array_values(array_unique(array_column($records, 'type'))));
        $this->assertSame(['1'], array_values(array_unique(array_column($records, 'read'))), 'read from the start: not news');
        $this->assertSame([['eve@example.com']], $mailed, 'one email for the batch');
    }

    public function test_a_mention_record_is_looked_up_only_when_there_is_no_mention_notification(): void
    {
        $recordLookups = 0;
        $added = [];
        $notified = [8 => [['id' => 1, 'type' => 'mention']], 9 => []];
        $repository = $this->make(NotificationRepository::class, [
            'getAllNotifications' => fn (int $userId) => $notified[$userId] ?? [],
            'mentionedItems' => function (string $module, array $userIds, array $moduleIds) use (&$recordLookups) {
                $recordLookups++;

                // A batch notice covered to-do 21 for person 9.
                return [9 => [21]];
            },
            'addNotifications' => function (array $notifications) use (&$added) {
                array_push($added, ...$notifications);

                return true;
            },
        ]);
        $users = $this->make(UserRepository::class, ['getUser' => fn ($id) => ['id' => (int) $id, 'firstname' => 'Ada']]);
        $service = new Notifications($repository, $users, $this->make(LanguageCore::class, ['__' => fn ($key) => $key]));

        $content = '<a data-tagged-user-id="8">@Eve</a> <a data-tagged-user-id="9">@Ben</a>';
        $service->processMentions($content, 'tickets', 21, 1, 'http://localhost/#/tickets/showTicket/21');

        $this->assertSame(1, $recordLookups, 'Eve already has a mention notification, so only Ben is looked up');
        $this->assertSame([], $added, 'neither is told again');
    }
}
