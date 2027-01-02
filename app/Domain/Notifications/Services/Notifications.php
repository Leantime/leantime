<?php

namespace Leantime\Domain\Notifications\Services;

use Carbon\CarbonImmutable;
use DOMDocument;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Str;
use Leantime\Core\Http\TrustedAppUrl;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Mailer as MailerCore;
use Leantime\Core\Support\NameSanitizer;
use Leantime\Domain\Notifications\Events\PushDeviceRegistered;
use Leantime\Domain\Notifications\Events\UserMentioned;
use Leantime\Domain\Notifications\Repositories\Notifications as NotificationRepository;
use Leantime\Domain\Users\Repositories\Users as UserRepository;

/**
 * @api
 */
class Notifications
{
    private readonly NotificationRepository $notificationsRepo;

    private readonly UserRepository $userRepository;

    private LanguageCore $language;

    /**
     * __construct - get database connection
     *
     *
     * @api
     */
    public function __construct(
        NotificationRepository $notificationsRepo,
        UserRepository $userRepository,
        LanguageCore $language
    ) {
        $this->notificationsRepo = $notificationsRepo;
        $this->userRepository = $userRepository;
        $this->language = $language;
    }

    /**
     * The bell's list: the person's notifications, newest first, with today's summary (morning
     * or weekly) pinned on top. Not exposed via JSON-RPC: it accepts an arbitrary $userId.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getBellNotifications(int $userId, ?CarbonImmutable $nowUtc = null): array
    {
        return $this->pinTodaysSummary($this->getAllNotifications($userId) ?: [], $userId, true, $nowUtc);
    }

    /**
     * Marks today's summary with pinned = true and every other row with pinned = false: the newest
     * morning or weekly summary written at or after the person's local midnight (on a day with
     * both, the later one). Its
     * read state is untouched, so reading it clears the unread highlight but not the pin; from
     * the next local midnight it sorts by date like any other row.
     *
     * With $moveToTop the pinned row goes first (fetched separately when it isn't among $rows);
     * without it the order is kept, for API callers that sort themselves.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    public function pinTodaysSummary(array $rows, int $userId, bool $moveToTop = true, ?CarbonImmutable $nowUtc = null): array
    {
        $timezone = app()->make(ReminderSettings::class)->forUser($userId)['timezone'];
        $sinceUtc = ($nowUtc ?? CarbonImmutable::now('UTC'))->setTimezone($timezone)->startOfDay()->setTimezone('UTC')->format('Y-m-d H:i:s');
        $today = $this->notificationsRepo->newestOfTypesSince($userId, [ReminderNotifier::TYPE_SUMMARY, ReminderNotifier::TYPE_WEEKLY], $sinceUtc);
        $pinnedId = $today === null ? null : (int) $today['id'];

        $rows = array_map(fn (array $row): array => ['pinned' => $pinnedId !== null && (int) ($row['id'] ?? 0) === $pinnedId] + $row, $rows);

        if (! $moveToTop || $today === null) {
            return $rows;
        }

        $rest = array_values(array_filter($rows, fn (array $row): bool => ! $row['pinned']));

        return [['pinned' => true] + $today, ...$rest];
    }

    /**
     * Not exposed via JSON-RPC: it accepts an arbitrary $userId.
     */
    public function getAllNotifications($userId, bool $showNewOnly = false, int $limitStart = 0, int $limitEnd = 100, array $filterOptions = []): false|array
    {

        return $this->notificationsRepo->getAllNotifications($userId, $showNewOnly, $limitStart, $limitEnd, $filterOptions);
    }

    /**
     * @internal Not exposed over JSON-RPC: it writes into ANY user's inbox (the target user
     *           id is part of each notification row), so a remote caller could forge messages.
     *           Called by listeners, services and plugins only.
     */
    public function addNotifications(array $notifications): ?bool
    {

        return $this->notificationsRepo->addNotifications($notifications);
    }

    /**
     * consumeFlashNotification - reads the pending growl/flash notification from the
     * session, clears the relevant session keys (read-once semantics) and returns the
     * assembled payload.
     *
     * Returns null when there is no pending notification.
     *
     * @return array{notification: string, type: string, eventId: string}|null
     *
     * @api
     */
    public function consumeFlashNotification(): ?array
    {
        if (session('notification') == '') {
            return null;
        }

        $notificationArray = [
            'notification' => session('notification'),
            'type' => session('notificationType') ?? '',
            'eventId' => session('eventId') ?? '',
        ];

        session(['notification' => '']);
        session(['notificationType' => '']);
        session(['eventId' => '']);

        return $notificationArray;
    }

    /**
     * Marks a notification (or 'all') read for the CURRENT (session) user.
     *
     * JSON-RPC entry point: derives the user from the session so a caller
     * cannot mark another user's notifications read.
     *
     * @param  int|string  $id  A notification id, or 'all'
     * @return bool True on success
     *
     * @api
     */
    public function markRead($id): bool
    {
        return $this->markNotificationRead($id, session('userdata.id'));
    }

    /**
     * Not exposed via JSON-RPC (accepts an arbitrary $userId). Use markRead().
     */
    public function markNotificationRead($id, $userId): bool
    {
        if ($id == 'all') {
            return $this->notificationsRepo->markAllNotificationRead($userId);
        }

        // Scope the update by user so a caller cannot mark another user's notification read.
        return $this->notificationsRepo->markNotificationRead($id, $userId);
    }

    /**
     * Flip a previously-read notification back to unread for the authenticated
     * (session) user. Powers the swipe-to-mark-unread inbox gesture on mobile —
     * symmetric to markRead() so users can re-surface something they tapped open
     * by accident.
     *
     * Session-scoped: the row is matched on (id, session user), so a caller
     * cannot flip another user's notification unread by guessing its id. (The
     * id is a global sequence, so an unscoped update would be an IDOR.)
     *
     * @param  int  $id  The notification id to mark unread
     * @return bool True on success
     *
     * @api
     */
    public function markNotificationUnread(int $id): bool
    {
        $userId = (int) session('userdata.id');
        if ($id <= 0 || $userId === 0) {
            return false;
        }

        return $this->notificationsRepo->markNotificationUnread($id, $userId);
    }

    /**
     * Unread notification count for the authenticated user. Mobile uses
     * this for the app-icon badge and the inbox tab unread dot. Cheap
     * because the (userId, read) composite index on zp_notifications
     * makes it a fast count.
     *
     * @api
     */
    public function getUnreadCount(): int
    {
        $userId = (int) session('userdata.id');
        if ($userId === 0) {
            return 0;
        }

        // Delegated to the Repository — Service stores the raw DbCore
        // (no query-builder helpers), Repository stores the resolved
        // Illuminate ConnectionInterface. Following the established
        // pattern that all SQL lives in the Repository layer.
        return $this->notificationsRepo->getUnreadCount($userId);
    }

    /**
     * Inbox listing for the authenticated (session) user. Mobile's inbox tab
     * calls this with {} and gets only its own notifications (newest first).
     *
     * Session-scoped on purpose: getAllNotifications() takes an arbitrary
     * $userId and is deliberately NOT @api-exposed (it would let a caller read
     * another user's inbox). This wrapper derives the user from the session,
     * exactly like getUnreadCount()/markRead() do, so there is nothing to gate.
     *
     * (Mark-all-read is already covered by markRead('all').)
     *
     * Pagination is clamped and the repo's arbitrary column=>value filter
     * passthrough is intentionally NOT exposed here — an @api caller gets a
     * bounded page of its OWN rows only (no caller-supplied WHERE columns, no
     * unbounded limit).
     *
     * @param  int  $showNewOnly  1 = only unread notifications, 0 = all
     * @param  int  $limitStart  Offset for paging (clamped to >= 0)
     * @param  int  $limitEnd  Page size (clamped to 1..100)
     * @return array<int, array<string, mixed>> The session user's notifications, or [] when unauthenticated
     *
     * @api
     */
    public function getInbox(int $showNewOnly = 0, int $limitStart = 0, int $limitEnd = 50): array
    {
        $userId = (int) session('userdata.id');
        if ($userId === 0) {
            return [];
        }

        // Clamp pagination so an @api caller cannot request an unbounded page.
        $limitStart = max(0, $limitStart);
        $limitEnd = min(max(1, $limitEnd), 100);

        // Each row says whether it is today's pinned morning summary; the order stays newest first.
        return $this->pinTodaysSummary($this->notificationsRepo->getAllNotifications($userId, (bool) $showNewOnly, $limitStart, $limitEnd) ?: [], $userId, false);
    }

    /**
     * Register a mobile device's push token for the authenticated user.
     * Mobile calls this on every login (idempotent). The push fields
     * live directly on the bearer's zp_access_tokens row, so:
     *   - logout / token revoke deletes the push registration too
     *     (no orphan rows, no prune cron needed)
     *   - re-login auto-creates a fresh row that will be updated on the
     *     next registerPushToken call
     *
     * Per [[feedback-mobile-owns-explicit-rpc-params]] convention,
     * userId is resolved server-side from session — we don't accept it
     * from the client (a stolen bearer shouldn't be able to register
     * push tokens on someone else's account).
     *
     * Provider:
     *   - 'fcm': raw Firebase Cloud Messaging registration token.
     *            Dispatched direct to FCM HTTP v1.
     *
     * No token-format validation. Bad tokens are caught at send-time
     * by FCM (UNREGISTERED / INVALID_ARGUMENT) and we mark
     * push_invalidated_at then. Pre-validating here would just shift a
     * small class of failures earlier without saving any work.
     *
     * The push_provider column on zp_access_tokens is retained for
     * forward compatibility, but only 'fcm' is accepted today.
     *
     * @param  string  $token  FCM registration token
     * @param  string  $platform  'ios' or 'android'
     * @param  string|null  $deviceName  Ignored — kept for backwards-
     *                                   compat with mobile clients that
     *                                   still send it; the device name
     *                                   lives on zp_access_tokens.name
     *                                   already (set at login time)
     * @param  string  $provider  Must be 'fcm' (default 'fcm')
     *
     * @api
     */
    public function registerPushToken(string $token, string $platform, ?string $deviceName = null, string $provider = 'fcm'): bool
    {
        $userId = (int) session('userdata.id');
        if ($userId === 0) {
            return false;
        }

        if (! in_array($platform, ['ios', 'android'], true)) {
            return false;
        }
        if ($provider !== 'fcm') {
            return false;
        }
        if ($token === '') {
            return false;
        }

        $accessTokenId = $this->resolveCurrentAccessTokenId($userId);
        if ($accessTokenId === null) {
            return false;
        }

        $registered = \Illuminate\Support\Facades\DB::table('zp_access_tokens')
            ->where('id', $accessTokenId)
            ->update([
                'push_token' => $token,
                'push_platform' => $platform,
                'push_provider' => $provider,
                'push_token_updated_at' => now(),
                'push_invalidated_at' => null,
            ]) > 0;

        if ($registered) {
            PushDeviceRegistered::dispatch(userId: $userId, platform: $platform);
        }

        return $registered;
    }

    /**
     * Unregister this device's push token (called on mobile logout
     * BEFORE the bearer is cleared, so the access token row is still
     * resolvable). Soft-delete via push_invalidated_at — preserves the
     * access-token row itself for the rest of the logout sequence.
     *
     * @param  string  $token  The push token being unregistered. Kept
     *                         for backwards-compat with mobile clients
     *                         that pass it; we only need the bearer to
     *                         identify the row, but a mismatch between
     *                         passed-in token and stored token signals
     *                         a race we should ignore (return true
     *                         either way so logout doesn't fail).
     *
     * @api
     */
    public function unregisterPushToken(string $token): bool
    {
        $userId = (int) session('userdata.id');
        if ($userId === 0) {
            return false;
        }

        $accessTokenId = $this->resolveCurrentAccessTokenId($userId);
        if ($accessTokenId === null) {
            return false;
        }

        \Illuminate\Support\Facades\DB::table('zp_access_tokens')
            ->where('id', $accessTokenId)
            ->update(['push_invalidated_at' => now()]);

        return true;
    }

    /**
     * Resolve the zp_access_tokens.id for the bearer that authenticated
     * the current request. Tries Sanctum's currentAccessToken() first;
     * falls back to the most-recently-used row for the user when the
     * Sanctum guard isn't bound (legacy session-only auth path).
     *
     * Returns null only when no rows exist for the user — at that point
     * the caller can't register push without a row to attach it to.
     */
    private function resolveCurrentAccessTokenId(int $userId): ?int
    {
        try {
            $user = auth()->user();
            if ($user !== null && method_exists($user, 'currentAccessToken')) {
                $current = $user->currentAccessToken();
                if ($current !== null && isset($current->id)) {
                    return (int) $current->id;
                }
            }
        } catch (\Throwable) {
            // Sanctum guard not bound or user model doesn't support
            // currentAccessToken — fall through to the lookup below.
        }

        $row = \Illuminate\Support\Facades\DB::table('zp_access_tokens')
            ->where('tokenable_id', $userId)
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->first();

        return $row !== null ? (int) $row->id : null;
    }

    /**
     * Tells one person they were mentioned in several to-dos at once (an import, or a batch an
     * assistant added): one inbox notification, one email and the mention event, instead of
     * one per to-do. The message says how many ("Ada mentioned you in 3 imported to-dos in
     * Website Redesign") and the link opens the project.
     *
     * @param  int  $userId  The mentioned person.
     * @param  string  $message  What the notice says.
     * @param  string  $url  Where it leads (the project).
     * @param  int  $authorId  Who imported or added the to-dos.
     * @param  int  $projectId  The project of the to-dos.
     * @param  array<int, int>  $itemIds  The to-dos the notice is about: each gets a mention record, so
     *                                    a later import or edit doesn't tell the person again.
     */
    public function notifyBatchMention(int $userId, string $message, string $url, int $authorId, int $projectId, array $itemIds = []): void
    {
        $user = $this->userRepository->getUser($userId);
        // Only active people, like the summary's own recipients.
        if (! is_array($user) || strtolower((string) ($user['status'] ?? '')) !== 'a') {
            return;
        }

        // The url is emailed: point it at the trusted app URL, not the request host.
        $url = app()->make(TrustedAppUrl::class)->rebase($url);

        // The notice and its records go in together (one transaction), so a notice is never
        // saved without the records that keep a later import or edit from telling them again.
        $rows = [[
            'userId' => $userId,
            'read' => '0',
            'type' => 'mention',
            'module' => 'tickets',
            // About several to-dos, so no single one: the inbox and digest never take it for one.
            'moduleId' => null,
            'message' => $message,
            'datetime' => dtHelper()->dbNow()->formatDateTimeForDb(),
            'url' => $url,
            'authorId' => $authorId,
        ]];

        // One record per to-do, read and out of the inbox: what the ordinary mention check finds.
        foreach (array_unique(array_filter(array_map(intval(...), $itemIds), fn (int $id): bool => $id > 0)) as $itemId) {
            $rows[] = [
                'userId' => $userId,
                'read' => '1',
                'type' => NotificationRepository::MENTION_RECORD,
                'module' => 'tickets',
                'moduleId' => $itemId,
                // A marker only: the batch notice itself carries the message.
                'message' => '',
                'datetime' => dtHelper()->dbNow()->formatDateTimeForDb(),
                'url' => $url,
                'authorId' => $authorId,
            ];
        }
        $this->addNotifications($rows);

        if (! empty($user['username'])) {
            $mailer = app()->make(MailerCore::class);
            $mailer->setContext('notify_project_users');
            $mailer->setSubject($message);
            $mailer->setHtml(htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').' <a href="'.MailerCore::notificationEmailUrl($url, 'mention').'">'.$this->language->__('text.click_here').'</a>');
            $mailer->sendMail([$user['username']], 'Leantime');
        }

        UserMentioned::dispatch(
            mentionedUserId: $userId,
            module: 'tickets',
            moduleId: null,
            projectId: $projectId > 0 ? $projectId : null,
        );
    }

    /**
     * The to-dos (or other items) each person was already notified of being mentioned in.
     *
     * Not exposed over JSON-RPC: it reads other people's notifications.
     *
     * @param  string  $module  The module of the items, e.g. "tickets".
     * @param  array<int, int>  $userIds  The people.
     * @param  array<int, int>  $moduleIds  The items.
     * @return array<int, array<int, int>> Person => ids of the items they were notified about.
     */
    public function mentionedItems(string $module, array $userIds, array $moduleIds): array
    {
        return $this->notificationsRepo->mentionedItems($module, $userIds, $moduleIds);
    }

    /**
     * @internal Not exposed over JSON-RPC: the author id, target users (data-tagged-user-id in
     *           $content) and URL are all caller-supplied, so an RPC caller could forge mention
     *           notifications and emails to any user. Called by the comment/status-update flows only.
     *
     * @param  string  $content  The HTML that may contain mention links.
     * @param  string  $module  The module of the mentioning entity.
     * @param  int  $moduleId  The id of the mentioning entity.
     * @param  int  $authorId  The user who wrote the mention.
     * @param  string  $url  The app URL of the entity (emailed).
     * @param  int|null  $projectId  The entity's project, reported on {@see UserMentioned}.
     *
     * @throws BindingResolutionException
     */
    public function processMentions(string $content, string $module, int $moduleId, int $authorId, string $url, ?int $projectId = null): void
    {
        // The url is emailed: point it at the trusted app URL, not the request host.
        $url = app()->make(TrustedAppUrl::class)->rebase($url);

        $dom = new DOMDocument;

        // Content may not be well formatted. Suppress warnings.
        @$dom->loadHTML($content);
        $links = $dom->getElementsByTagName('a');

        $author = $this->userRepository->getUser($authorId);
        if ($author === false) {
            return;
        }

        $authorName = htmlspecialchars(NameSanitizer::clean($author['firstname'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        // Batch notices that already covered this item, for every tagged person in one query.
        $taggedIds = [];
        for ($i = 0; $i < $links->count(); $i++) {
            $tagged = $links->item($i)->getAttribute('data-tagged-user-id');
            if ($tagged !== '' && is_numeric($tagged)) {
                $taggedIds[] = (int) $tagged;
            }
        }
        $recorded = $taggedIds !== [] && $moduleId > 0
            ? $this->notificationsRepo->mentionedItems($module, array_values(array_unique($taggedIds)), [$moduleId])
            : [];

        for ($i = 0; $i < $links->count(); $i++) {
            $taggedUser = $links->item($i)->getAttribute('data-tagged-user-id');

            if ($taggedUser !== '' && is_numeric($taggedUser)) {
                // Check if user was mentioned before
                $userMentions = $this->getAllNotifications(
                    $taggedUser,
                    false,
                    0,
                    10,
                    ['type' => 'mention', 'module' => $module, 'moduleId' => $moduleId]
                );

                $alreadyNotified = $userMentions !== false && count($userMentions) > 0;

                // Or a batch notice covered this item (a mention record).
                if (! $alreadyNotified) {
                    $alreadyNotified = in_array($moduleId, $recorded[(int) $taggedUser] ?? [], true);
                }

                if (! $alreadyNotified) {
                    $this->sendMention((int) $taggedUser, sprintf($this->language->__('text.x_mentioned_you'), $authorName), $module, $moduleId, $authorId, $url, $projectId);
                }
            }
        }
    }

    /**
     * Tells someone they were asked a question in a comment: inbox and email, like a mention. The
     * notice is stored as a mention of that comment, so apps open it like one and
     * {@see processMentions()} doesn't tell the person a second time.
     *
     * Not exposed over JSON-RPC, for the same reason as processMentions().
     *
     * @param  int  $userId  The person asked.
     * @param  int  $authorId  Who asks.
     * @param  string  $question  The question as plain text, shortened.
     * @param  string  $itemName  The name of the to-do, milestone or project the question is on.
     * @param  int  $commentId  The question's comment id.
     * @param  string  $url  The app URL of the item (emailed).
     * @param  int  $projectId  The item's project.
     *
     * @throws BindingResolutionException
     */
    public function notifyQuestion(int $userId, int $authorId, string $question, string $itemName, int $commentId, string $url, int $projectId): void
    {
        $author = $this->userRepository->getUser($authorId);
        if ($author === false) {
            return;
        }

        $message = sprintf(
            $this->language->__('text.x_asked_you_a_question'),
            e(NameSanitizer::clean($author['firstname'] ?? '')),
            e(Str::squish(strip_tags($itemName))),
            e($question)
        );

        // The url is emailed: point it at the trusted app URL, not the request host.
        $this->sendMention($userId, $message, 'comments', $commentId, $authorId, app()->make(TrustedAppUrl::class)->rebase($url), $projectId);
    }

    /**
     * Puts one notice of type mention in someone's inbox and emails it.
     *
     * @param  string  $message  What the notice says, as escaped HTML.
     * @param  string  $url  The app URL of the item, already on the trusted app URL.
     *
     * @throws BindingResolutionException
     */
    private function sendMention(int $userId, string $message, string $module, int $moduleId, int $authorId, string $url, ?int $projectId): void
    {
        $this->addNotifications([[
            'userId' => $userId,
            'read' => '0',
            'type' => 'mention',
            'module' => $module,
            'moduleId' => $moduleId,
            'message' => $message,
            'datetime' => dtHelper()->dbNow()->formatDateTimeForDb(), // UTC; date() is the user's tz here (#3201)
            'url' => $url,
            'authorId' => $authorId,
        ]]);

        $mailer = app()->make(MailerCore::class);
        $mailer->setContext('notify_project_users');
        // The subject is plain text.
        $mailer->setSubject(html_entity_decode($message, ENT_QUOTES | ENT_HTML5));
        $mailer->setHtml($message.' <a href="'.MailerCore::notificationEmailUrl($url, 'mention').'">'.$this->language->__('text.click_here').'</a>');

        $user = $this->userRepository->getUser($userId);
        if (isset($user['username'])) {
            $mailer->sendMail([$user['username']], 'Leantime');
        }

        UserMentioned::dispatch(
            mentionedUserId: $userId,
            module: $module,
            moduleId: $moduleId > 0 ? $moduleId : null,
            projectId: $projectId !== null && $projectId > 0 ? $projectId : null,
        );
    }
}
