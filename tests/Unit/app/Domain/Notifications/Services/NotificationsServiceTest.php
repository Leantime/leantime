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
final class NotificationsServiceTest extends TestCase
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
            'markAllNotificationRead' => function ($userId, ...$rest) use (&$capturedUserId): bool {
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
            'markNotificationRead' => function ($id, ...$rest) use (&$calledWith): bool {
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
        $calls = 0;
        $mailed = [];
        $repository = $this->make(NotificationRepository::class, [
            'addNotifications' => function (array $notifications) use (&$added, &$calls): bool {
                $calls++;
                array_push($added, ...$notifications);

                return true;
            },
        ]);
        $users = $this->make(UserRepository::class, [
            'getUser' => fn ($id): array|false => match ((int) $id) {
                // Some installs store the status in upper case.
                8 => ['id' => 8, 'status' => 'A', 'username' => 'eve@example.com'],
                9 => ['id' => 9, 'status' => 'i', 'username' => 'gone@example.com'],
                default => false,
            },
        ]);
        app()->instance(\Leantime\Core\Mailer::class, $this->make(\Leantime\Core\Mailer::class, [
            'setContext' => fn (): null => null,
            'setSubject' => fn (): null => null,
            'setHtml' => fn (): null => null,
            'sendMail' => function (array $to) use (&$mailed): bool {
                $mailed[] = $to;

                return true;
            },
        ]));
        $service = new Notifications($repository, $users, $this->make(LanguageCore::class, ['__' => fn ($key) => $key]));

        $service->notifyBatchMention(8, 'Ada mentioned you in 3 imported to-dos in Website.', 'http://localhost/projects/changeCurrentProject/9', 1, 9, [21, 22, 23]);
        $service->notifyBatchMention(9, 'Ada mentioned you in 1 imported to-do in Website.', 'http://localhost/projects/changeCurrentProject/9', 1, 9, [24]);

        $this->assertCount(4, $added, 'only active people: the notice and a record per to-do');
        $this->assertSame(1, $calls, 'the notice and its records are saved together, in one transaction');
        $this->assertSame([8, 'mention', 'tickets', null, '0'], [$added[0]['userId'], $added[0]['type'], $added[0]['module'], $added[0]['moduleId'], $added[0]['read']]);
        $this->assertSame('Ada mentioned you in 3 imported to-dos in Website.', $added[0]['message']);
        $records = array_slice($added, 1);
        $this->assertSame([21, 22, 23], array_column($records, 'moduleId'), 'the next import or edit finds these');
        $this->assertSame([NotificationRepository::MENTION_RECORD], array_values(array_unique(array_column($records, 'type'))));
        $this->assertSame([''], array_values(array_unique(array_column($records, 'message'))), 'records are markers; only the notice carries the message');
        $this->assertSame(['1'], array_values(array_unique(array_column($records, 'read'))), 'read from the start: not news');
        $this->assertSame([['eve@example.com']], $mailed, 'one email for the batch');
    }

    public function test_a_question_is_one_notice_that_the_mention_check_finds(): void
    {
        $added = [];
        $subject = '';
        $html = '';
        $mailed = [];
        $repository = $this->make(NotificationRepository::class, [
            'addNotifications' => function (array $notifications) use (&$added) {
                array_push($added, ...$notifications);

                return true;
            },
            'mentionedItems' => fn () => [],
            'getAllNotifications' => function ($userId, $newOnly, $start, $limit, $filters) use (&$added) {
                return array_values(array_filter($added, fn (array $row) => array_intersect_key($row, $filters) == $filters));
            },
        ]);
        $users = $this->make(UserRepository::class, [
            'getUser' => fn ($id) => match ((int) $id) {
                1 => ['id' => 1, 'firstname' => 'Sam', 'username' => 'sam@example.com'],
                8 => ['id' => 8, 'firstname' => 'Ada', 'username' => 'ada@example.com'],
                default => false,
            },
        ]);
        app()->instance(\Leantime\Core\Mailer::class, $this->make(\Leantime\Core\Mailer::class, [
            'setContext' => fn () => null,
            'setSubject' => function ($text) use (&$subject): void {
                $subject = $text;
            },
            'setHtml' => function ($text) use (&$html): void {
                $html = $text;
            },
            'sendMail' => function (array $to) use (&$mailed) {
                $mailed[] = $to;

                return true;
            },
        ]));
        $service = new Notifications($repository, $users, $this->make(LanguageCore::class, ['__' => fn ($key) => $key === 'text.x_asked_you_a_question' ? '%1$s asked you a question on %2$s: %3$s' : $key]));

        $service->notifyQuestion(8, 1, 'Is 3 < 4 & true?', 'R&D plan', 77, 'http://localhost/#/tickets/showTicket/1', 9);
        $service->processMentions('<p><a data-tagged-user-id="8">@Ada</a></p>', 'comments', 77, 1, 'http://localhost/#/tickets/showTicket/1', 9);

        $this->assertCount(1, $added, 'the mention in the question adds no second notice');
        $this->assertSame([8, 'mention', 'comments', 77], [$added[0]['userId'], $added[0]['type'], $added[0]['module'], $added[0]['moduleId']]);
        $this->assertSame('Sam asked you a question on R&amp;D plan: Is 3 &lt; 4 &amp; true?', $added[0]['message']);
        $this->assertSame('Sam asked you a question on R&D plan: Is 3 < 4 & true?', $subject);
        $this->assertStringStartsWith($added[0]['message'], $html);
        $this->assertSame([['ada@example.com']], $mailed);
    }

    public function test_mention_records_are_looked_up_once_for_everyone_tagged(): void
    {
        $recordLookups = 0;
        $added = [];
        $notified = [8 => [['id' => 1, 'type' => 'mention']], 9 => []];
        $repository = $this->make(NotificationRepository::class, [
            'getAllNotifications' => fn (int $userId): array => $notified[$userId] ?? [],
            'mentionedItems' => function (string $module, array $userIds, array $moduleIds) use (&$recordLookups): array {
                $recordLookups++;

                // A batch notice covered to-do 21 for person 9.
                return [9 => [21]];
            },
            'addNotifications' => function (array $notifications) use (&$added): bool {
                array_push($added, ...$notifications);

                return true;
            },
        ]);
        $users = $this->make(UserRepository::class, ['getUser' => fn ($id): array => ['id' => (int) $id, 'firstname' => 'Ada']]);
        $service = new Notifications($repository, $users, $this->make(LanguageCore::class, ['__' => fn ($key) => $key]));

        $content = '<a data-tagged-user-id="8">@Eve</a> <a data-tagged-user-id="9">@Ben</a>';
        $service->processMentions($content, 'tickets', 21, 1, 'http://localhost/#/tickets/showTicket/21');

        $this->assertSame(1, $recordLookups, 'one query for both tagged people, not one each');
        $this->assertSame([], $added, 'neither is told again');
    }
}
