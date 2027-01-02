<?php

namespace Leantime\Domain\Projects\Services;

use Carbon\CarbonImmutable;
use DateTime;
use GuzzleHttp\Client;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Leantime\Core\Auth\Contracts\ChecksProjectAccess;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\Domains\BaseService;
use Leantime\Core\Events\EventDispatcher as EventCore;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\NotFoundException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Http\TrustedAppUrl;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Mailer;
use Leantime\Core\Support\Avatarcreator;
use Leantime\Core\Support\DateFields;
use Leantime\Core\Support\FromFormat;
use Leantime\Core\Support\OutboundUrlGuard;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Domain\Blueprints\Repositories\Blueprints as BlueprintsRepository;
use Leantime\Domain\Clients\Repositories\Clients as ClientRepository;
use Leantime\Domain\Comments\Enums\CommentKind;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Files\Services\Files;
use Leantime\Domain\Goalcanvas\Repositories\Goalcanvas as GoalcanvaRepository;
use Leantime\Domain\Ideas\Repositories\Ideas as IdeaRepository;
use Leantime\Domain\Notifications\Models\Notification;
use Leantime\Domain\Notifications\Services\BulkNotifications;
use Leantime\Domain\Notifications\Services\Messengers;
use Leantime\Domain\Notifications\Services\Notifications as NotificationService;
use Leantime\Domain\Notifications\Services\PushPreferences;
use Leantime\Domain\Notifications\Services\PushText;
use Leantime\Domain\Notifications\Services\Webhooks;
use Leantime\Domain\Projects\Events\ProjectArchived;
use Leantime\Domain\Projects\Events\ProjectCreated;
use Leantime\Domain\Projects\Events\ProjectMemberAdded;
use Leantime\Domain\Projects\Permissions\ProjectsPermissions;
use Leantime\Domain\Projects\Repositories\Projects as ProjectRepository;
use Leantime\Domain\Queue\Repositories\Queue as QueueRepository;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Setting\Services\Setting as SettingService;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Users\Permissions\UsersPermissions;
use Leantime\Domain\Users\Repositories\Users as UserRepository;
use Leantime\Domain\Wiki\Repositories\Wiki;
use SVG\SVG;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Projects service (the company project god-service) + the engine's project-access provider.
 *
 * AUTHORIZATION MODEL (two scopes — see {@see ProjectsPermissions}):
 *  - by-id READS carry a dispatch #[RequiresPermission(projects.view, projectIdParam: ...)] gate
 *    (readonly+, AND-ins data access) — closes the cross-project read IDOR on the RPC surface.
 *  - MUTATIONS carry #[RequiresPermission(projects.create|edit|delete, global: true)] (manager+,
 *    company-wide — grant-equivalent to the legacy forceGlobal manager controllers).
 *  - $userId-param reads pin to the session user (admin may query others), mirroring
 *    getProjectsUserHasAccessTo().
 *
 * ⚠️ RECURSION GUARDRAIL: this class implements {@see ChecksProjectAccess}; the permission engine
 * calls getProjectRole() and isUserAssignedToProject() during EVERY project-scoped authorization.
 * Those two methods — and userCanManageProject()/getProjectsUserHasAccessTo() which the engine path
 * also touches — MUST NEVER call $this->authorize()/$this->can() in-body, or authorization recurses
 * infinitely. They stay ungated (pure repo / role reads).
 */
class Projects extends BaseService implements ChecksProjectAccess
{
    /** Project types that group projects and never hold to-dos or milestones themselves (#4015). */
    private const CONTAINER_TYPES = ['program', 'strategy'];

    /**
     * What it takes before a project's pace says something about when it will be done: the
     * project's age, the to-dos finished so far, and how long ago the last one may have been.
     */
    private const ESTIMATE_MIN_DAYS = 14;

    private const ESTIMATE_MIN_FINISHED = 5;

    private const ESTIMATE_RECENT_DAYS = 14;

    /**
     * The fields editProject() saves, so fields that aren't sent keep their stored value.
     */
    private const EDIT_PROJECT_FIELDS = ['name', 'details', 'clientId', 'state', 'hourBudget', 'dollarBudget', 'psettings', 'type', 'parent', 'start', 'end'];

    /**
     * Request-scoped memo for getProjectsAssignedToUser(), keyed by
     * "userId|status|clientId|projectTypes".
     *
     * @var array<string, array>
     */
    private array $assignedProjectsMemo = [];

    private readonly Client $httpClient;

    public function __construct(
        private readonly ProjectRepository $projectRepository,
        private readonly TicketRepository $ticketRepository,
        private readonly SettingRepository $settingsRepo,
        private LanguageCore $language,
        private readonly Messengers $messengerService,
        private readonly NotificationService $notificationService,
        protected Files $fileService,
        protected Avatarcreator $avatarcreator,
        private readonly QueueRepository $queueRepo,
        private readonly UserRepository $userRepo,
        private readonly CommentRepository $commentRepo,
        private readonly ClientRepository $clientRepo,
        Client $httpClient,
        private readonly Webhooks $webhookService,
    ) {
        $this->httpClient = $httpClient;
    }

    /**
     * Gets the project types.
     *
     *
     * @api
     */
    public function getProjectTypes(): mixed
    {

        $types = ['project' => 'label.project'];

        $filtered = static::dispatch_filter('filterProjectType', $types);

        // Strategy & Program are protected types
        if (isset($filtered['strategy'])) {
            unset($filtered['strategy']);
        }

        if (isset($filtered['program'])) {
            unset($filtered['program']);
        }

        return $filtered;
    }

    /**
     * Gets the project with the given ID.
     *
     * Self-authorizing (MCP tools and other in-process callers do not pass the attribute gate):
     * the caller must be able to view the project (role + membership), or hold the company-wide
     * projects.edit capability (managers manage any project). Otherwise false — the same result
     * as a missing project, so there is no existence oracle.
     *
     * @param  int  $id  The ID of the project to retrieve.
     * @return bool|array Returns the project data as an associative array if the project exists and is visible, otherwise false.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::VIEW, projectIdParam: 'id')]
    public function getProject(int $id): bool|array
    {
        if ($id <= 0) {
            return false;
        }

        if (! $this->can(ProjectsPermissions::VIEW, $id) && ! $this->can(ProjectsPermissions::EDIT, null, true)) {
            return false;
        }

        return $this->projectRepository->getProject($id);
    }

    // Gets project progress

    /**
     * Gets the progress of a project.
     * Calculates the completion percentage, estimated completion date,
     * and planned completion date of the project.
     *
     * @param  int  $projectId  The ID of the project.
     * @return array The progress of the project.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getProjectProgress($projectId): array
    {
        // Same shape as the computed return below, including `estimatedCompletionState`.
        // Without to-dos there is nothing to estimate, so there is no text.
        $returnValue = [
            'percent' => 0,
            'estimatedCompletionDate' => '',
            'estimatedCompletionState' => 'needs_more_data',
            'plannedCompletionDate' => '',
        ];

        $averageStorySize = $this->ticketRepository->getAverageTodoSize($projectId);

        // We'll use this as the start date of the project
        $firstTicket = $this->ticketRepository->getFirstTicket($projectId);

        if (is_object($firstTicket) === false) {
            return $returnValue;
        }

        $dateOfFirstTicket = new DateTime($firstTicket->date);
        $today = new DateTime;
        $totalprojectDays = (int) $today->diff($dateOfFirstTicket)->format('%a');

        // Calculate percent

        // One query for all four counts/efforts instead of four separate table scans.
        $aggregates = $this->ticketRepository->getProjectProgressAggregates($projectId, $averageStorySize);

        $numberOfClosedTickets = $aggregates['closedCount'];
        $numberOfTotalTickets = $aggregates['allCount'];

        if ($numberOfTotalTickets == 0) {
            $percentNum = 0;
        } else {
            $percentNum = ($numberOfClosedTickets / $numberOfTotalTickets) * 100;
        }

        $effortOfClosedTickets = $aggregates['closedEffort'];
        $effortOfTotalTickets = $aggregates['allEffort'];

        if ($effortOfTotalTickets == 0) {
            $percentEffort = $percentNum; // This needs to be set to percentNum in case users choose to not use efforts
        } else {
            $percentEffort = ($effortOfClosedTickets / $effortOfTotalTickets) * 100;
        }

        $finalPercent = $percentEffort;

        if ($finalPercent == 100) {
            $estimate = [
                'estimatedCompletionDate' => $this->language->__('label.project_complete_onto_next'),
                'estimatedCompletionState' => 'complete',
            ];
        } else {
            $estimate = $numberOfClosedTickets === $numberOfTotalTickets
                ? array_diff_key($returnValue, ['percent' => 0, 'plannedCompletionDate' => 0])
                : $this->estimateCompletion((int) $projectId, $numberOfClosedTickets, $finalPercent, $totalprojectDays);
        }

        // estimatedCompletionDate is the text to show, '' when there is nothing to say; the state
        // ('ready', 'complete' or 'needs_more_data') is for callers that want to branch on it.
        return ['percent' => $finalPercent, ...$estimate, 'plannedCompletionDate' => ''];
    }

    /**
     * When a project will be done at its current pace, as a part of a month: the pace doesn't
     * carry an exact day. Without enough to go by, the reason why there is no estimate. A closed
     * project gets neither.
     *
     * @param  int  $finished  To-dos finished so far
     * @param  float  $percent  How much of the project is done
     * @param  int  $days  Days since the first to-do; the pace is measured over them
     * @return array{estimatedCompletionDate: string, estimatedCompletionState: string}
     */
    private function estimateCompletion(int $projectId, int $finished, float $percent, int $days): array
    {
        $noEstimate = fn (string $reason): array => [
            'estimatedCompletionDate' => $reason === '' ? '' : $this->language->__($reason),
            'estimatedCompletionState' => 'needs_more_data',
        ];

        $hasPace = $finished >= self::ESTIMATE_MIN_FINISHED && $days >= self::ESTIMATE_MIN_DAYS && $percent > 0;
        $now = dtHelper()->userNow();
        $activity = $this->projectRepository->getFinishActivity(
            $projectId,
            $hasPace ? array_keys(array_filter(
                $this->ticketRepository->getStateLabels($projectId),
                fn ($label) => ($label['statusType'] ?? '') === 'DONE'
            )) : [],
            $now->subDays(self::ESTIMATE_RECENT_DAYS)->formatDateTimeForDb(),
        );

        if ($activity['closed']) {
            return $noEstimate('');
        }

        // Imported to-dos can be older than the project they are in.
        $isNew = $activity['created'] !== null && $activity['created'] > $now->subDays(self::ESTIMATE_MIN_DAYS)->formatDateTimeForDb();
        if (! $hasPace || $isNew) {
            return $noEstimate('label.too_early_to_estimate');
        }

        if (! $activity['finishedSince']) {
            return $noEstimate('label.estimate_no_recent_progress');
        }

        $daysLeft = (int) ceil((100 - $percent) / ($percent / $days));

        return [
            'estimatedCompletionDate' => $daysLeft > 5 * 365
                ? $this->language->__('label.estimate_over_five_years')
                : $this->describePartOfMonth($now, $now->addDays($daysLeft)),
            'estimatedCompletionState' => 'ready',
        ];
    }

    /**
     * "Around mid-March at the current pace", with the year when it isn't this one.
     */
    private function describePartOfMonth(CarbonImmutable $now, CarbonImmutable $date): string
    {
        // The month as it reads inside a sentence ("marca", not "marzec").
        $month = $date->getTranslatedMonthName('D MMMM');
        if ($date->year !== $now->year) {
            $month = sprintf($this->language->__('label.estimate_month_of_year'), $month, $date->year);
        }

        return sprintf($this->language->__(match (true) {
            $date->day <= 10 => 'label.estimate_early_month',
            $date->day <= 20 => 'label.estimate_mid_month',
            default => 'label.estimate_late_month',
        }), $month);
    }

    /**
     * Gets an array of user IDs to notify for a given project.
     *
     * @param  int  $projectId  The ID of the project to get users to notify for.
     * @return array An array of user IDs.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getUsersToNotify($projectId): array
    {

        $users = $this->projectRepository->getUsersAssignedToProject($projectId);

        $to = [];

        // Only users that actually want to be notified and are active
        foreach ($users as $user) {
            if ($user['notifications'] != 0 && strtolower($user['status']) == 'a') {
                $to[] = $user['id'];
            }
        }

        return $to;
    }

    /**
     * Gets all the users who need to be notified for a given project.
     *
     * @param  int  $projectId  The ID of the project.
     * @return array An array of users to notify.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getAllUserInfoToNotify($projectId): array
    {

        $users = $this->projectRepository->getUsersAssignedToProject($projectId);

        $to = [];

        // Only users that actually want to be notified
        foreach ($users as $user) {
            if ($user['notifications'] != 0 && ($user['username'] != session('userdata.mail'))) {
                $to[] = $user;
            }
        }

        return $to;
    }

    // TODO Split and move to notifications

    /**
     * Notifies the users associated with a project about a notification.
     *
     * Applies two-layer filtering before sending:
     * 1. Per-project mute — users who muted this project are excluded
     * 2. Event-type preference — users who disabled this event category are excluded
     *
     * @mentions always bypass both layers.
     *
     * Channels: queued email, project messengers, mobile push, in-app
     * notifications and — last — queued rows for the personal webhooks of
     * recipients who opted in (delivered later by the webhook queue). Webhooks
     * ignore the email switch and include the author's own changes (see
     * personalWebhookCandidates()). Push ignores the email switch too and has
     * its own, applied last (see PushPreferences).
     *
     * @param  Notification  $notification  The notification object to send.
     *
     * @internal Local-only: not exposed over JSON-RPC. This performs no authorization and
     *           trusts every field of the caller-built Notification (project, author, subject,
     *           message, link), fanning it out to email, messengers, push, in-app and personal
     *           webhooks. It must only run as the last step after the calling service or
     *           controller has already authorized the change being announced.
     */
    /**
     * The id the inbox records a notification under: the entity's id when the notification
     * carries an entity, else the project's. The same value goes on the queued email, so the
     * digest can match it against the inbox row.
     *
     * A notification about no single item (an import summary) says so with an explicit null
     * id and gets none: under the project's id it would share its inbox identity with the
     * to-do that has that id, and reading one would mark the other's email as seen.
     */
    private function notificationEntityId(Notification $notification): ?int
    {
        // Array or object (a ticket model) alike.
        $entity = $notification->entity ?? null;
        if ((is_array($entity) && array_key_exists('id', $entity) && $entity['id'] === null)
            || (is_object($entity) && property_exists($entity, 'id') && $entity->id === null)) {
            return null;
        }

        if (isset($notification->entity) && is_array($notification->entity) && isset($notification->entity['id'])) {
            return (int) $notification->entity['id'];
        }

        if (isset($notification->entity) && is_object($notification->entity) && isset($notification->entity->id)) {
            return (int) $notification->entity->id;
        }

        return (int) $notification->projectId;
    }

    public function notifyProjectUsers(Notification $notification): void
    {
        // During an import, to-do notifications are collected and sent as one summary per project.
        if (BulkNotifications::record($notification)) {
            return;
        }

        // Filter notifications (dispatch_filter returns mixed; the filter preserves the entity)
        /** @var Notification $notification */
        $notification = EventCore::dispatch_filter('notificationFilter', $notification);

        $this->addStoredPeople($notification);

        // The link goes out by email, messenger and push: point it at the trusted app URL
        // rather than the host of the request that triggered the notification.
        if (is_array($notification->url) && isset($notification->url['url']) && is_string($notification->url['url'])) {
            $notification->url['url'] = app()->make(TrustedAppUrl::class)->rebase($notification->url['url']);
        }

        // One read of the team serves email and personal webhooks.
        $activeMembers = array_values(array_filter(
            $this->projectRepository->getUsersAssignedToProject($notification->projectId) ?: [],
            fn (array $member): bool => strtolower((string) $member['status']) === 'a'
        ));
        $projectName = $this->getProjectName($notification->projectId);

        // Email goes to members who kept email notifications on, never to the author.
        $users = [];
        foreach ($activeMembers as $member) {
            if ($member['notifications'] != 0 && $member['id'] != $notification->authorId) {
                $users[] = $member['id'];
            }
        }

        $webhookCandidates = $this->personalWebhookCandidates($activeMembers, $notification);

        // Push has its own switch (PushPreferences), so its candidates are the team minus the
        // author whatever their email setting; the switch itself is applied last, below.
        $pushCandidates = [];
        foreach ($activeMembers as $member) {
            if ($member['id'] != $notification->authorId) {
                $pushCandidates[] = (int) $member['id'];
            }
        }

        // Mentions and collaborators bypass the relevance and category filters on every channel.
        $mentionedUserIds = $this->extractMentionedUserIds($notification);
        $collaboratorIds = $this->extractCollaboratorIds($notification);

        // Batch-load notification preferences for every candidate of any channel
        $settingKeys = [];
        foreach (array_unique(array_merge($users, $webhookCandidates, $pushCandidates)) as $userId) {
            $settingKeys[] = 'usersettings.'.$userId.'.projectNotificationLevels';
            $settingKeys[] = 'usersettings.'.$userId.'.projectMutedNotifications'; // legacy format
            $settingKeys[] = 'usersettings.'.$userId.'.notificationEventTypes';
        }
        // The push switch is read for bypass recipients too: a mention gets past the filters, not the switch.
        foreach (array_unique(array_merge($pushCandidates, $mentionedUserIds, $collaboratorIds)) as $userId) {
            $settingKeys[] = PushPreferences::settingKey((int) $userId);
        }
        $settingKeys[] = 'companysettings.defaultNotificationEventTypes';
        $settingKeys[] = 'companysettings.defaultNotificationRelevance';
        $preloadedSettings = $this->settingsRepo->getSettingsForKeys(array_values(array_unique($settingKeys)));

        // Layer 1: Filter by per-project relevance level (all / my_work / muted)
        $users = $this->filterUsersByProjectRelevance($users, $notification, $preloadedSettings);

        // Layer 2: Remove users who disabled this event type category
        $users = $this->filterUsersByEventType($users, $notification->module, $preloadedSettings);

        // Mentions and collaborators both bypass the two filter layers above.
        $users = $this->addBypassRecipients($users, $mentionedUserIds, $notification->authorId);
        $users = $this->addBypassRecipients($users, $collaboratorIds, $notification->authorId);

        // Push: the same two layers, then only the people the notification involves (see
        // filterPushToInvolved), then the bypasses, then the user's own push switch, which is final.
        $pushRecipients = $this->filterUsersByProjectRelevance($pushCandidates, $notification, $preloadedSettings);
        $pushRecipients = $this->filterUsersByEventType($pushRecipients, $notification->module, $preloadedSettings);
        $pushRecipients = $this->filterPushToInvolved($pushRecipients, $notification);
        // A push carries the text and link to a phone straight away, so its bypasses reach only
        // people who can still see the project: a mention left in an item, or a collaborator
        // kept on a task, must not reach someone removed from it. (Webhooks check the same at
        // posting time; email keeps its own policy.)
        $pushBypass = $this->withProjectAccess(array_merge($mentionedUserIds, $collaboratorIds), (int) $notification->projectId);
        $pushRecipients = $this->addBypassRecipients($pushRecipients, $pushBypass, $notification->authorId);
        $pushRecipients = PushPreferences::filter($pushRecipients, $preloadedSettings);

        $emailMessage = $notification->message;
        $emailUrl = null;
        if ($notification->url !== false) {
            $emailUrl = Mailer::notificationEmailUrl((string) $notification->url['url'], (string) $notification->module);
            $emailMessage .= " <a href='".$emailUrl."'>".$notification->url['text'].'</a>';
        }

        // The digest's wording, the push's in parts: the digest shows changes to one item together.
        // Never in the way of the email itself: without it the digest shows subject and message.
        try {
            $emailSummary = app()->make(PushText::class)->forEmail($notification);
        } catch (\Throwable) {
            $emailSummary = null;
        }
        if ($emailSummary !== null && $emailUrl !== null) {
            $emailSummary['url'] = $emailUrl;
        }

        // The entity the notification is about, in the inbox's terms, so the digest can tell an
        // email the person already read in the inbox from a new one. The email itself is queued
        // below, after the inbox rows exist (see there).
        $entityId = $this->notificationEntityId($notification);

        // Send to messengers
        $this->messengerService->sendNotificationToMessengers($notification, $projectName);

        // Send mobile push notifications to recipients with a registered
        // device token. Push recipients are filtered like email but gated by
        // the push switch, not the email one (see PushPreferences). No-op for
        // users with no mobile token; no-op for FCM-provider rows when
        // LEAN_PUSH_FCM_CREDENTIALS_PATH / LEAN_PUSH_FCM_PROJECT_ID aren't
        // configured. Wrapped in try so a push outage never breaks the rest
        // of the notification dispatch path (queued emails + messengers still fire).
        try {
            $pushService = app()->make(\Leantime\Domain\Notifications\Services\Push::class);
            $pushService->sendFromNotification($notification, $pushRecipients);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Push dispatch failed: '.$e->getMessage());
        }

        // Notify users about mentions
        // Fields that should be parsed for mentions
        $mentionFields = [
            'comments' => ['text'],
            'projects' => ['details'],
            'tickets' => ['description'],
            'canvas' => ['description', 'data', 'conclusion', 'assumptions'],
        ];

        $contentToCheck = '';
        // Find mentionable content
        // Todo once all entities are models this if statement can be reduced
        if (isset($notification->entity) && is_array($notification->entity) && isset($notification->entity['id'])) {
            if (isset($mentionFields[$notification->module])) {
                $fields = $mentionFields[$notification->module];

                foreach ($fields as $field) {
                    if (isset($notification->entity[$field])) {
                        $contentToCheck .= $notification->entity[$field];
                    }
                }
            }
        } elseif (isset($notification->entity) && is_object($notification->entity) && isset($notification->entity->id)) {
            if (isset($mentionFields[$notification->module])) {
                $fields = $mentionFields[$notification->module];

                foreach ($fields as $field) {
                    if (isset($notification->entity->$field)) {
                        $contentToCheck .= $notification->entity->$field;
                    }
                }
            }
        }

        if ($contentToCheck != '') {
            $this->notificationService->processMentions(
                $contentToCheck,
                $notification->module,
                (int) $entityId,
                $notification->authorId,
                $notification->url['url'],
                (int) $notification->projectId
            );
        }

        // Apply same two-layer filtering to in-app notification users
        $allUsersToNotify = $this->getAllUserInfoToNotify($notification->projectId);
        $allUserIds = array_map(fn (array $u) => $u['id'], $allUsersToNotify);
        $filteredIds = $this->filterUsersByProjectRelevance($allUserIds, $notification, $preloadedSettings);
        $filteredIds = $this->filterUsersByEventType($filteredIds, $notification->module, $preloadedSettings);

        // Re-add mentions and collaborators for in-app notifications too
        $filteredIds = $this->addBypassRecipients($filteredIds, $mentionedUserIds, $notification->authorId);
        $filteredIds = $this->addBypassRecipients($filteredIds, $collaboratorIds, $notification->authorId);

        $filteredUsersToNotify = array_filter($allUsersToNotify, fn (array $u): bool => in_array($u['id'], $filteredIds));

        /**
         * This event is fired to notify project users of important updates.
         * An event "notifyProjectUsers" is dispatched with an array of variables required for the notification.
         * These variables include the type of update, module affected, entity ID, message and subject of notification,
         * users to be notified, and url if present. This event belongs to the "domain.services.projects" context.
         *
         * @event notifyProjectUsers
         *
         * @param  string  $type  The type of update. E.g., "projectUpdate"
         * @param  string  $module  The name of the module affected by the update.
         * @param  int  $moduleId  The ID of the entity affected by the update.
         * @param  string  $message  The content of the notification message.
         * @param  string  $subject  The subject of the notification message.
         * @param  array  $users  The users to be notified about this update (filtered by notification preferences).
         * @param  string|null  $url  The url leading to the update if any.
         *
         * @context domain.services.projects
         */
        self::dispatch_event('notifyProjectUsers', ['type' => 'projectUpdate', 'module' => $notification->module, 'moduleId' => $entityId, 'message' => $notification->message, 'subject' => $notification->subject, 'users' => array_values($filteredUsersToNotify), 'url' => $notification->url['url']], 'leantime.domain.projects.services.projects.notifyProjectUsers');

        // Email, through the digest queue, AFTER the inbox rows above are written: the digest reads
        // the inbox to tell an already-read email from a new one, so a queued row must never be
        // visible before the unread inbox row of the same event. (The listener runs in-process.)
        $queue = app()->make(QueueRepository::class);
        // A batch summary carries its batch: two equal imports in one second are two emails.
        // Array or object entity alike, as notificationEntityId() reads them.
        $batchId = match (true) {
            is_array($notification->entity) => $notification->entity['batchId'] ?? null,
            is_object($notification->entity) => $notification->entity->batchId ?? null,
            default => null,
        };
        $queue->queueMessageToUsers($users, $emailMessage, $notification->subject, $notification->projectId, $notification->module, $entityId, $emailSummary, is_string($batchId) && $batchId !== '' ? $batchId : null);

        // Personal webhooks go last, filtered like email (relevance, category, mentions,
        // collaborators) but from their own candidates: see personalWebhookCandidates(). This
        // only queues one row per recipient: the scheduler's WebhookQueue posts later, so no
        // endpoint is contacted during this request. Queueing reads only the recipients'
        // opt-in; Webhooks checks each queued recipient's opt-in, account and project access
        // itself when the row is posted. The catch is a last guard so this step can never
        // break the dispatch path.
        $webhookRecipients = $this->filterUsersByProjectRelevance($webhookCandidates, $notification, $preloadedSettings);
        $webhookRecipients = $this->filterUsersByEventType($webhookRecipients, $notification->module, $preloadedSettings);
        // The author is a candidate already, so a mention or collaboration never brings them back past their own filters.
        $webhookRecipients = $this->addBypassRecipients($webhookRecipients, $mentionedUserIds, $notification->authorId);
        $webhookRecipients = $this->addBypassRecipients($webhookRecipients, $collaboratorIds, $notification->authorId);

        try {
            $this->webhookService->queueToUsers($notification, $webhookRecipients);
        } catch (\Throwable $e) {
            Log::warning('Personal webhook dispatch failed', ['exception' => get_class($e)]);
        }
    }

    /**
     * Filters users by their per-project notification relevance level.
     *
     * Supports three levels:
     * - 'all':     User receives all notifications from this project (default).
     * - 'my_work': User only receives notifications for items they are assigned to,
     *              created, or are directly involved in.
     * - 'muted':   User receives no notifications from this project.
     *
     * Performs lazy migration from the old binary mute format (projectMutedNotifications)
     * to the new three-level format (projectNotificationLevels).
     *
     * @param  array<int>  $userIds  User IDs to filter.
     * @param  Notification  $notification  The notification being dispatched.
     * @param  array<string, mixed>  $preloadedSettings  Pre-fetched settings map.
     * @return array<int> Filtered user IDs.
     */
    private function filterUsersByProjectRelevance(array $userIds, Notification $notification, array $preloadedSettings): array
    {
        $projectId = $notification->projectId;

        $companyDefault = $preloadedSettings['companysettings.defaultNotificationRelevance'] ?? Notification::RELEVANCE_ALL;
        if (! Notification::isValidRelevanceLevel($companyDefault)) {
            $companyDefault = Notification::RELEVANCE_ALL;
        }

        return array_values(array_filter($userIds, function (int $userId) use ($projectId, $notification, $preloadedSettings, $companyDefault): bool {
            $level = $this->getProjectRelevanceLevel($userId, $projectId, $preloadedSettings, $companyDefault);

            if ($level === Notification::RELEVANCE_MUTED) {
                return false;
            }

            if ($level === Notification::RELEVANCE_MY_WORK) {
                return $this->isUserInvolvedInNotification($userId, $notification);
            }

            // RELEVANCE_ALL: keep the user
            return true;
        }));
    }

    /**
     * Determines the notification relevance level for a user on a specific project.
     *
     * Checks the new projectNotificationLevels format first, falls back to
     * the legacy projectMutedNotifications format, then to company default.
     *
     * @param  int  $userId  The user ID.
     * @param  int  $projectId  The project ID.
     * @param  array<string, mixed>  $preloadedSettings  Pre-fetched settings map.
     * @param  string  $companyDefault  The company-level default relevance.
     * @return string The relevance level constant.
     */
    private function getProjectRelevanceLevel(int $userId, int $projectId, array $preloadedSettings, string $companyDefault): string
    {
        // Check new format first
        $newKey = 'usersettings.'.$userId.'.projectNotificationLevels';
        $newSetting = $preloadedSettings[$newKey] ?? false;
        if (! empty($newSetting)) {
            $levels = json_decode($newSetting, true);
            if (is_array($levels) && isset($levels[$projectId])) {
                $level = $levels[$projectId];
                if (Notification::isValidRelevanceLevel($level)) {
                    return $level;
                }
            }
        }

        // Lazy migration: check old muted-projects format
        $oldKey = 'usersettings.'.$userId.'.projectMutedNotifications';
        $oldSetting = $preloadedSettings[$oldKey] ?? false;
        if (! empty($oldSetting)) {
            $mutedIds = json_decode($oldSetting, true);
            if (is_array($mutedIds) && in_array($projectId, $mutedIds)) {
                return Notification::RELEVANCE_MUTED;
            }
        }

        return $companyDefault;
    }

    /**
     * Names the people the notification's item belongs to, as stored, in involvedUserIds.
     *
     * Producers build the entity from what they have: a form's fields (no creator), the
     * editor as a board item's "author", or a comment instead of the item it's on. So
     * "My work" and push read the item itself: a task or milestone's creator and assignee,
     * a board item's author and goal assignee. The item is the entity for a task, milestone
     * or board notification, and the comment's host (module + moduleId) for a comment.
     */
    private function addStoredPeople(Notification $notification): void
    {
        $entity = is_object($notification->entity) ? (array) $notification->entity : $notification->entity;
        if (! is_array($entity)) {
            return;
        }

        $module = (string) $notification->module;
        $people = [];
        if ($module === 'tickets') {
            $people = $this->projectRepository->getTicketPeopleIds((int) ($entity['id'] ?? 0));
        } elseif ($module === 'ideas' || str_ends_with($module, 'canvas')) {
            // A board's own comment notifications point at their item with moduleId.
            $itemId = $notification->action === 'commented'
                ? (int) ($entity['moduleId'] ?? 0)
                : (int) ($entity['itemId'] ?? $entity['id'] ?? 0);
            $people = $this->projectRepository->getBoardItemPeopleIds($itemId);
        } elseif ($module === 'comments') {
            $host = (string) ($entity['module'] ?? '');
            $hostId = (int) ($entity['moduleId'] ?? 0);
            if ($host === 'ticket' || $host === 'milestone') {
                $people = $this->projectRepository->getTicketPeopleIds($hostId);
            } elseif ($host === 'idea' || $host === 'article' || str_ends_with($host, 'canvasitem')) {
                $people = $this->projectRepository->getBoardItemPeopleIds($hostId);
            }
        }

        $known = array_map(intval(...), $notification->involvedUserIds);
        foreach ($people as $userId) {
            if (! in_array($userId, $known, true)) {
                $notification->involvedUserIds[] = $userId;
                $known[] = $userId;
            }
        }
    }

    /**
     * Push only reaches people the notification involves: the assignee, creator and
     * collaborators of the item, the people a comment names (involvedUserIds) and a board
     * item's author. "All activity" on a project still means every update in the inbox and
     * the email digest; on the phone it means the things that are about you, so a busy
     * project doesn't fill the notification list. Mentions and collaborators are added back
     * as bypasses after this, as on every channel.
     *
     * A later "follow this project" would add its followers here.
     *
     * @param  array<int>  $userIds  Push candidates left after the relevance and category layers.
     * @param  Notification  $notification  The notification being dispatched.
     * @return array<int> The candidates the notification involves.
     */
    private function filterPushToInvolved(array $userIds, Notification $notification): array
    {
        return array_values(array_filter(
            $userIds,
            fn (int $userId): bool => $this->isUserInvolvedInNotification($userId, $notification)
        ));
    }

    /**
     * Checks whether a user is directly involved in the entity being notified about.
     *
     * A user is considered "involved" if they are the assignee (editorId),
     * the creator (userId), or otherwise linked to the entity.
     *
     * @param  int  $userId  The user to check.
     * @param  Notification  $notification  The notification with entity data.
     * @return bool True if the user is involved.
     */
    private function isUserInvolvedInNotification(int $userId, Notification $notification): bool
    {
        // People the notification names apart from its entity (e.g. a ticket comment's ticket people).
        if (in_array($userId, array_map(intval(...), $notification->involvedUserIds), true)) {
            return true;
        }

        $entity = $notification->entity;

        if (is_array($entity)) {
            // Ticket/item: editorId is the assignee, userId is the creator
            if (isset($entity['editorId']) && (int) $entity['editorId'] === $userId) {
                return true;
            }
            if (isset($entity['collaborators']) && is_array($entity['collaborators']) && in_array($userId, array_map(intval(...), $entity['collaborators']), true)) {
                return true;
            }
            if (isset($entity['userId']) && (int) $entity['userId'] === $userId) {
                return true;
            }
            // Canvas items: author field; goals also have an assignee
            if (isset($entity['author']) && (int) $entity['author'] === $userId) {
                return true;
            }
            if (isset($entity['assignedTo']) && (int) $entity['assignedTo'] === $userId) {
                return true;
            }
        } elseif (is_object($entity)) {
            if (isset($entity->editorId) && (int) $entity->editorId === $userId) {
                return true;
            }
            if (isset($entity->collaborators) && is_array($entity->collaborators) && in_array($userId, array_map(intval(...), $entity->collaborators), true)) {
                return true;
            }
            if (isset($entity->userId) && (int) $entity->userId === $userId) {
                return true;
            }
            if (isset($entity->author) && (int) $entity->author === $userId) {
                return true;
            }
            if (isset($entity->assignedTo) && (int) $entity->assignedTo === $userId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Filters out users who have disabled the notification category for a given module.
     *
     * Falls back to company defaults if the user has no personal preference, and treats
     * missing company defaults as all-enabled.
     *
     * @param  array<int>  $userIds  User IDs to filter.
     * @param  string  $module  The notification module value (e.g. 'tickets', 'comments').
     * @param  array<string, mixed>  $preloadedSettings  Pre-fetched settings map.
     * @return array<int> Filtered user IDs.
     */
    private function filterUsersByEventType(array $userIds, string $module, array $preloadedSettings): array
    {
        $category = Notification::getCategoryForModule($module);

        // Unknown module category — let notification through
        if ($category === null) {
            return $userIds;
        }

        $companyDefault = $preloadedSettings['companysettings.defaultNotificationEventTypes'] ?? false;
        $companyEnabledTypes = null;
        if (! empty($companyDefault)) {
            $companyEnabledTypes = json_decode($companyDefault, true);
            if (! is_array($companyEnabledTypes)) {
                $companyEnabledTypes = null;
            }
        }

        return array_values(array_filter($userIds, function (int $userId) use ($category, $preloadedSettings, $companyEnabledTypes): bool {
            $key = 'usersettings.'.$userId.'.notificationEventTypes';
            $setting = $preloadedSettings[$key] ?? false;

            if (! empty($setting)) {
                $enabledTypes = json_decode($setting, true);
                if (is_array($enabledTypes)) {
                    return in_array($category, $enabledTypes);
                }
            }

            // Fall back to company default
            if ($companyEnabledTypes !== null) {
                return in_array($category, $companyEnabledTypes);
            }

            // No preferences set anywhere — all enabled
            return true;
        }));
    }

    /**
     * Gets the count of users who have muted or reduced notifications for a project.
     *
     * Checks both new (projectNotificationLevels) and legacy (projectMutedNotifications) formats.
     *
     * @param  int  $projectId  The project ID.
     * @return int The number of users who have muted this project.
     */

    /**
     * Extracts user IDs mentioned in the notification entity content.
     *
     * @param  Notification  $notification  The notification to scan for mentions.
     * @return array<int> Array of mentioned user IDs.
     */
    private function extractMentionedUserIds(Notification $notification): array
    {
        return self::mentionedUserIds($notification);
    }

    /**
     * The people mentioned in a notification's item (its description, or a comment's text):
     * the same rule for a notification sent now and for one held during an import
     * (BulkNotifications).
     *
     * @param  Notification  $notification  The notification to scan for mentions.
     * @return array<int> Mentioned user ids.
     */
    public static function mentionedUserIds(Notification $notification): array
    {
        $fields = self::mentionFields((string) $notification->module);

        $contentToCheck = '';
        if (isset($notification->entity) && is_array($notification->entity)) {
            foreach ($fields as $field) {
                if (isset($notification->entity[$field])) {
                    $contentToCheck .= $notification->entity[$field];
                }
            }
        } elseif (isset($notification->entity) && is_object($notification->entity)) {
            foreach ($fields as $field) {
                if (isset($notification->entity->$field)) {
                    $contentToCheck .= $notification->entity->$field;
                }
            }
        }

        if (empty($contentToCheck)) {
            return [];
        }

        $userIds = [];
        $dom = new \DOMDocument;
        @$dom->loadHTML($contentToCheck);
        $links = $dom->getElementsByTagName('a');

        for ($i = 0; $i < $links->count(); $i++) {
            $taggedUser = $links->item($i)->getAttribute('data-tagged-user-id');
            if ($taggedUser !== '' && is_numeric($taggedUser)) {
                $userIds[] = (int) $taggedUser;
            }
        }

        return array_values(array_unique($userIds));
    }

    /**
     * The entity fields a module's mentions can sit in. Boards notify under their own module
     * (leancanvas, goalcanvas, …) and ideas under 'ideas'; for both the entity is the item, or
     * on a board's own comment notification the comment, so its text is read too.
     *
     * @return array<string>
     */
    private static function mentionFields(string $module): array
    {
        if ($module === 'ideas' || str_ends_with($module, 'canvas')) {
            return ['description', 'data', 'conclusion', 'assumptions', 'text'];
        }

        return [
            'comments' => ['text'],
            'projects' => ['details'],
            'tickets' => ['description'],
        ][$module] ?? [];
    }

    /**
     * Extracts collaborator user IDs from a ticket notification entity.
     *
     * Collaborators bypass notification filters so they always receive
     * updates for tickets they are collaborating on.
     *
     * @param  Notification  $notification  The notification to extract collaborators from.
     * @return array<int> An array of unique user IDs who are collaborators.
     */
    private function extractCollaboratorIds(Notification $notification): array
    {
        if ($notification->module !== 'tickets') {
            return [];
        }

        $collaborators = [];

        if (isset($notification->entity) && is_array($notification->entity)) {
            $collaborators = $notification->entity['collaborators'] ?? [];
        } elseif (isset($notification->entity) && is_object($notification->entity)) {
            $collaborators = $notification->entity->collaborators ?? [];
        }

        if (empty($collaborators) || ! is_array($collaborators)) {
            return [];
        }

        // Only keep scalar, numeric values so non-scalars can't become bogus IDs (e.g. intval([]) === 0).
        $scalarNumeric = array_filter($collaborators, fn ($c): bool => is_scalar($c) && is_numeric($c));
        $ids = array_filter(array_map(intval(...), $scalarNumeric), fn (int $id): bool => $id > 0);

        return array_values(array_unique($ids));
    }

    /**
     * Who may get a notification on their personal webhook before the relevance and category
     * filters: every active team member and the author. Unlike email, the email switch
     * (zp_user.notifications) plays no part, so a user can move their notifications from email to
     * a webhook; and the author's own changes are included, since a webhook usually feeds an
     * integration that keeps a full record of the user's work.
     *
     * @param  array<int, array<string, mixed>>  $activeMembers  Active users assigned to the project.
     * @param  Notification  $notification  The notification being dispatched.
     * @return array<int, int> Candidate user ids, without repeats.
     */
    private function personalWebhookCandidates(array $activeMembers, Notification $notification): array
    {
        $candidates = array_map(fn (array $member): int => (int) $member['id'], $activeMembers);

        $authorId = (int) $notification->authorId;
        if ($authorId > 0) {
            $candidates[] = $authorId;
        }

        return array_values(array_unique($candidates));
    }

    /**
     * The users who can open this project right now: an existing, active account with access
     * to the project (assigned, or through the project's or role's visibility). The test for
     * a push's bypass recipients, for the people a batch summary mentions (BulkNotifications),
     * and the one personal webhooks apply before posting.
     *
     * @param  array<int, int>  $userIds  Candidate user ids.
     * @param  int  $projectId  The project.
     * @return array<int, int>
     */
    public function withProjectAccess(array $userIds, int $projectId): array
    {
        // Roles that see every project pass isUserAssignedToProject() for any id, so the
        // project itself has to exist.
        if ($userIds === [] || $projectId <= 0 || $this->projectRepository->getProject($projectId) === false) {
            return [];
        }

        return array_values(array_filter(array_unique(array_map(intval(...), $userIds)), function (int $userId) use ($projectId): bool {
            $user = $this->userRepo->getUser($userId);
            if ($user === false || strtolower((string) ($user['status'] ?? '')) !== 'a') {
                return false;
            }

            return $this->projectRepository->isUserAssignedToProject($userId, $projectId);
        }));
    }

    /**
     * Adds bypass recipients (e.g. mentions, collaborators) to a recipient list.
     *
     * Bypass recipients skip the two notification filter layers, so they are
     * appended after filtering. The notification author is never added, and
     * existing recipients are not duplicated.
     *
     * @param  array<int, mixed>  $recipients  The current recipient user IDs.
     * @param  array<int, int>  $bypassUserIds  User IDs that should always receive the notification.
     * @param  mixed  $authorId  The notification author, excluded from the result.
     * @return array<int, mixed> The recipient list with bypass users merged in.
     */
    private function addBypassRecipients(array $recipients, array $bypassUserIds, mixed $authorId): array
    {
        foreach ($bypassUserIds as $bypassId) {
            if ($bypassId != $authorId && ! in_array($bypassId, $recipients)) {
                $recipients[] = $bypassId;
            }
        }

        return $recipients;
    }

    /**
     * Gets the count of users who have muted notifications for a specific project.
     *
     * @param  int  $projectId  The project ID.
     * @return int Number of users who have muted this project.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getMuteCountForProject(int $projectId): int
    {
        $db = app()->make(\Illuminate\Database\ConnectionInterface::class);
        $count = 0;

        // Check new format: projectNotificationLevels
        $newRows = $db->table('zp_settings')
            ->where('key', 'LIKE', 'usersettings.%.projectNotificationLevels')
            ->get(['value']);

        foreach ($newRows as $row) {
            $levels = json_decode($row->value, true);
            if (is_array($levels) && isset($levels[$projectId]) && $levels[$projectId] === Notification::RELEVANCE_MUTED) {
                $count++;
            }
        }

        // Also check legacy format: projectMutedNotifications
        $oldRows = $db->table('zp_settings')
            ->where('key', 'LIKE', 'usersettings.%.projectMutedNotifications')
            ->get(['value']);

        foreach ($oldRows as $row) {
            $mutedProjects = json_decode($row->value, true);
            if (is_array($mutedProjects) && in_array($projectId, $mutedProjects)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Retrieves the name of a project based on its ID.
     *
     * @param  int  $projectId  The ID of the project.
     * @return string|null The name of the project, or null if the project does not exist.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getProjectName($projectId)
    {

        $project = $this->projectRepository->getProject($projectId);
        if ($project) {
            return $project['name'];
        }

        return null;
    }

    /**
     * Resolves the userId for an "assigned-to-user" read to the SESSION user unless the caller sees
     * all projects (projects.viewAll) and asks about someone else — closing the cross-user param spoof
     * on these @api reads (an RPC caller could otherwise list another user's projects by passing a
     * foreign id). Mirrors the inline override in getProjectsUserHasAccessTo(). Recursion-safe: it
     * reads the grant map of the global role only, never project membership.
     *
     * @param  int|string|null  $userId
     */
    private function resolveScopedUserId($userId): int
    {
        $sessionUser = (int) session('userdata.id');

        if ((int) $userId !== $sessionUser && ! Roles::seesAllProjects(session('userdata.role'))) {
            return $sessionUser;
        }

        return (int) $userId;
    }

    /**
     * Like resolveScopedUserId(), for reads that return membership rows only (project id, name,
     * project role), never project records. User managers (users.view or users.edit) may read
     * another account's memberships too: the user editor shows and saves them.
     *
     * @param  int|string|null  $userId
     */
    private function resolveMembershipUserId($userId): int
    {
        $isForeignUser = (int) $userId !== (int) session('userdata.id');

        if ($isForeignUser && ($this->can(UsersPermissions::VIEW) || $this->can(UsersPermissions::EDIT))) {
            return (int) $userId;
        }

        return $this->resolveScopedUserId($userId);
    }

    /**
     * Gets the project IDs assigned to a specified user.
     *
     * @param  int  $userId  The ID of the user.
     * @return false|array The project IDs assigned to the user, or false if no projects are found.
     *
     * @api
     */
    public function getProjectIdAssignedToUser($userId): false|array
    {
        $userId = $this->resolveMembershipUserId($userId);

        $projects = $this->projectRepository->getUserProjectRelation($userId);

        if ($projects) {
            return $projects;
        } else {
            return false;
        }
    }

    /**
     * Gets projects assigned to a user.
     *
     * @param  int  $userId  The ID of the user.
     * @param  string  $projectStatus  The status of the projects. Defaults to "open".
     * @param  int|null  $clientId  The ID of the client. Defaults to null.
     * @return array The projects assigned to the user.
     *
     * @api
     */
    public function getProjectsAssignedToUser($userId, string $projectStatus = 'open', $clientId = null, string $projectTypes = 'all'): array
    {
        $userId = $this->resolveScopedUserId($userId);

        // Request-scoped memo: this 11-join query is hit several times per page
        // load (status labels, multiple dashboard widgets). A user's project
        // assignments don't change within a request, so memoizing is safe.
        $memoKey = $userId.'|'.$projectStatus.'|'.($clientId ?? '').'|'.$projectTypes;
        if (isset($this->assignedProjectsMemo[$memoKey])) {
            return $this->assignedProjectsMemo[$memoKey];
        }

        $projects = $this->projectRepository->getUserProjects(userId: $userId, projectStatus: $projectStatus, clientId: $clientId, projectTypes: $projectTypes);

        return $this->assignedProjectsMemo[$memoKey] = $projects ?: [];
    }

    /**
     * Finds all children projects for a given parent project.
     *
     * @param  mixed  $currentParentId  The ID of the current parent project.
     * @param  array  $projects  An array of projects to search for children.
     * @return array An array of children projects found.
     *
     * @api
     */
    public function findMyChildren($currentParentId, array $projects): array
    {
        $childrenByParent = [];
        foreach ($projects as $project) {
            $childrenByParent[$project['parent'] ?? 0][] = $project;
        }

        return $this->buildProjectBranch($currentParentId, $childrenByParent, []);
    }

    /**
     * Assembles one branch of the project tree from a parentId => children map.
     *
     * The visited set guards against self-referential or cyclic parent data —
     * without it a project whose parent chain loops back on itself recurses
     * until memory is exhausted (rendered on every page via the project selector).
     *
     * @param  mixed  $parentId  The parent project ID to collect children for.
     * @param  array  $childrenByParent  Projects grouped by their parent ID.
     * @param  array<int|string, true>  $visited  Project IDs already on this branch's path.
     * @return array The assembled branch.
     */
    private function buildProjectBranch($parentId, array $childrenByParent, array $visited): array
    {
        $branch = [];

        foreach ($childrenByParent[$parentId] ?? [] as $project) {
            if (isset($visited[$project['id']])) {
                continue;
            }
            $visited[$project['id']] = true;

            $children = $this->buildProjectBranch($project['id'], $childrenByParent, $visited);
            if ($children) {
                $project['children'] = $children;
            }
            $branch[] = $project;
        }

        return $branch;
    }

    /**
     * Cleans the parent relationship in the given array of projects.
     * Removes projects that have a parent project that does not exist in the array.
     * Assigns a parent id of 0 to projects that have no parent.
     *
     * @param  array  $projects  An array of projects
     * @return array The cleaned array of projects
     *
     * @api
     */
    public function cleanParentRelationship(array $projects): array
    {

        $parentIds = [];
        foreach ($projects as $project) {
            $parentIds[$project['id']] = $project['parent'];
        }

        $cleanList = [];
        foreach ($projects as $project) {
            // Use array_key_exists, not isset: a top-level strategy/program has parent = NULL,
            // and isset() reports false for a NULL value. isset() would therefore treat every
            // child of a top-level parent as "parent missing" and re-root it to 0, dropping it
            // out of its strategy group in the Projects dropdown (#3617).
            if (! array_key_exists($project['parent'], $parentIds) || $this->parentChainLoops($project['id'], $parentIds)) {
                $project['parent'] = 0;
            }
            $cleanList[] = $project;
        }

        return $cleanList;
    }

    /**
     * Checks whether a project's parent chain loops back on itself
     * (self-parent or a longer cycle like A → B → A) within the given set.
     *
     * @param  mixed  $projectId  The project ID whose ancestry to walk.
     * @param  array  $parentIds  Map of project ID => parent ID.
     * @return bool True when the chain revisits a project (cycle).
     */
    private function parentChainLoops($projectId, array $parentIds): bool
    {
        $seen = [];
        $current = $parentIds[$projectId] ?? 0;

        while (! empty($current) && isset($parentIds[$current])) {
            if ($current == $projectId) {
                return true;
            }
            // An ancestor further up is cyclic, but this project isn't part of the
            // loop itself — the cycle members get re-rooted, so this link stays valid.
            if (isset($seen[$current])) {
                return false;
            }
            $seen[$current] = true;
            $current = $parentIds[$current];
        }

        return false;
    }

    /**
     * Gets the hierarchy of projects assigned to a user.
     *
     * @param  int  $userId  The ID of the user.
     * @param  string  $projectStatus  The project status. Default is "open".
     * @param  int|null  $clientId  The ID of the client. Default is null.
     * @return array An array containing the assigned projects, the project hierarchy, and the favorite projects.
     *
     * @api
     */
    public function getProjectHierarchyAssignedToUser($userId, string $projectStatus = 'open', $clientId = null): array
    {
        $userId = $this->resolveScopedUserId($userId);

        // Load all projects user is assigned to
        $projects = $this->projectRepository->getUserProjects(
            userId: $userId,
            projectStatus: $projectStatus,
            clientId: (int) $clientId,
            accessStatus: 'assigned'
        );
        $projects = self::dispatch_filter('afterLoadingProjects', $projects);

        // Build project hierarchy
        $projectsClean = $this->cleanParentRelationship($projects);
        $projectHierarchy = $this->findMyChildren(0, $projectsClean);
        $projectHierarchy = self::dispatch_filter('afterPopulatingProjectHierarchy', $projectHierarchy, ['projects' => $projects]);

        // Get favorite projects
        $favorites = [];
        foreach ($projects as $project) {
            if (isset($project['isFavorite']) && $project['isFavorite'] == 1) {
                $favorites[] = $project;
            }
        }
        $favorites = self::dispatch_filter('afterPopulatingProjectFavorites', $favorites, ['projects' => $projects]);

        return [
            'allAssignedProjects' => $projects,
            'allAssignedProjectsHierarchy' => $projectHierarchy,
            'favoriteProjects' => $favorites,
        ];
    }

    /**
     * Gets the project hierarchy available to a user.
     *
     * @param  int  $userId  The ID of the user.
     * @param  string  $projectStatus  The status of the projects to retrieve. Defaults to "open".
     * @param  int|null  $clientId  The ID of the client. Defaults to null.
     * @return array Returns an array containing the following keys:
     *               - "allAvailableProjects": An array of all projects available to the user.
     *               - "allAvailableProjectsHierarchy": An array representing the project hierarchy available to the user.
     *               - "clients": An array of clients associated with the projects available to the user.
     *
     * @api
     */
    public function getProjectHierarchyAvailableToUser($userId, string $projectStatus = 'open', $clientId = null): array
    {
        $userId = $this->resolveScopedUserId($userId);

        // Load all projects user is assigned to
        $projects = $this->projectRepository->getProjectsUserHasAccessTo(
            userId: $userId,
            status: $projectStatus,
            clientId: (int) $clientId,
        );
        $projects = self::dispatch_filter('afterLoadingProjects', $projects);

        // Build project hierarchy
        $projectsClean = $this->cleanParentRelationship($projects);
        $projectHierarchy = $this->findMyChildren(0, $projectsClean);
        $projectHierarchy = self::dispatch_filter('afterPopulatingProjectHierarchy', $projectHierarchy, ['projects' => $projects]);

        $clients = $this->getClientsFromProjectList($projects);

        return [
            'allAvailableProjects' => $projects,
            'allAvailableProjectsHierarchy' => $projectHierarchy,
            'clients' => $clients,
        ];
    }

    /**
     * Gets all the clients available to a user.
     *
     * @param  int  $userId  The ID of the user.
     * @param  string  $projectStatus  The status of the projects to be considered. Defaults to "open".
     * @return array An array of clients available to the user.
     *
     * @api
     */
    public function getAllClientsAvailableToUser($userId, string $projectStatus = 'open'): array
    {
        $userId = $this->resolveScopedUserId($userId);

        // Load all projects user is assigned to
        $projects = $this->projectRepository->getUserProjects(
            userId: $userId,
            projectStatus: $projectStatus,
            clientId: null,
            accessStatus: 'all'
        );
        $projects = self::dispatch_filter('afterLoadingProjects', $projects);

        $clients = $this->getClientsFromProjectList($projects);

        return $clients;
    }

    public function getClientsFromProjectList(array $projects): array
    {

        $clients = [];
        foreach ($projects as $project) {
            if (! array_key_exists($project['clientId'], $clients)) {
                $clients[$project['clientId']] = [
                    'name' => $project['clientName'],
                    'id' => $project['clientId'],
                ];
            }
        }

        return $clients;
    }

    /**
     * Gets the role of a user in a specific project.
     *
     * @param  int  $userId  The user ID.
     * @param  int  $projectId  The project ID.
     * @return string The stored project-role key, or an empty string when the user has no
     *                explicit role in the project (or is not assigned to it).
     *
     * Non-admins may only resolve their OWN role (the userId is pinned to the session user);
     * recursion-safe — a global role check only, never authorize()/can().
     *
     * @api
     */
    public function getProjectRole($userId, $projectId): string
    {
        $userId = $this->resolveScopedUserId($userId);

        $projectRole = $this->projectRepository->getUserProjectRelation($userId, $projectId)[0]['projectRole'] ?? '';

        if ($projectRole === '') {
            return '';
        }

        // For a numeric role key, only return it when it's a real, non-admin/owner role. The legacy
        // "0" (written before "inherit" was handled on save) and any other unknown/junk key resolve
        // to "no explicit role" so callers safely fall back to the user's global role instead of an
        // unresolvable one that would deny all project access.
        if (ctype_digit((string) $projectRole)) {
            $assignableRoles = Roles::getProjectAssignableRoles();

            return isset($assignableRoles[(int) $projectRole]) ? (string) (int) $projectRole : '';
        }

        // "inherit"/"inherited" are legacy sentinels (the pre-numeric "Inherit" access level) that
        // mean "no explicit role" -> normalize to '' so callers fall back to the user's global role.
        // Without this, RoleResolver casts the string to (int) 0, Roles::getRoleString(0) returns
        // false, and a genuine project member gets a 403 (#3618). Any other stored value (a numeric
        // key handled above, or a legacy role name) is returned unchanged so real per-project roles
        // are preserved.
        if (in_array(strtolower((string) $projectRole), ['inherit', 'inherited'], true)) {
            return '';
        }

        return (string) $projectRole;
    }

    /**
     * Ids of the projects a user can access, for scoping other queries.
     *
     * Same access rule as getProjectsUserHasAccessTo() (direct assignment, public project,
     * client-shared project, or admin/owner) but returns only ids and, by default, only open
     * projects. Non-admin callers are always pinned to the session user.
     *
     * @param  int|null  $userId  Optional. If omitted or 0, resolves to the session user.
     * @param  string  $projectStatus  'open' (default), 'closed' or 'all'.
     * @return int[] Accessible project ids; empty when the user can access nothing.
     *
     * @api
     */
    public function getAccessibleProjectIds(?int $userId = null, string $projectStatus = 'open'): array
    {
        if ($userId === null || $userId === 0) {
            $userId = (int) session('userdata.id');
        }

        $userId = $this->resolveScopedUserId($userId);

        if ($userId === 0) {
            return [];
        }

        return $this->projectRepository->getAccessibleProjectIds($userId, $projectStatus);
    }

    /**
     * Gets the projects that a user has access to.
     *
     * The $userId parameter is preserved for backwards compatibility with
     * existing positional callers (web controllers like ShowTicket::run,
     * NewTicket::run, and any plugin/custom code). Default is null so RPC
     * clients (mobile) can call without it and have the session user
     * resolved server-side.
     *
     * Role-based authorization on $userId, per @marcelfolaron review:
     *   - Not passed (null/0): use the authenticated session user
     *   - Passed AND caller sees all projects (projects.viewAll): honor the requested user id
     *     (admin tooling, "show me Alice's projects" workflows)
     *   - Passed by anyone else AND differs from session: ignored and
     *     overridden to the session user (prevents IDOR via the optional
     *     param)
     *
     * @param  int|null  $userId  Optional. If omitted or 0, resolves to
     *                            the authenticated session user.
     * @return array|false The array of projects if the user has access, false otherwise.
     *
     * @api
     */
    public function getProjectsUserHasAccessTo(?int $userId = null): false|array
    {
        $sessionUser = (int) session('userdata.id');

        if ($userId === null || $userId === 0) {
            $userId = $sessionUser;
        } elseif ($userId !== $sessionUser && ! Roles::seesAllProjects(session('userdata.role'))) {
            $userId = $sessionUser;
        }

        if ($userId === 0) {
            return false;
        }

        $projects = $this->projectRepository->getUserProjects(userId: $userId, accessStatus: 'all');

        if ($projects) {
            return $projects;
        } else {
            return false;
        }
    }

    /**
     * Whether a project can hold to-dos, subtasks and milestones.
     *
     * Strategies and programs group projects: they can show their projects' to-dos, but never
     * own any (#4015). A project that can't be found answers true, so the caller's own
     * not-found or access check decides.
     *
     * @param  int  $projectId  The project to check.
     */
    public function canHoldTodos(int $projectId): bool
    {
        $project = $this->projectRepository->getProject($projectId);

        return ! is_array($project) || $this->holdsTodos($project);
    }

    /**
     * Narrows a project list to the projects a to-do can be put in, for project pickers.
     *
     * Leaves out strategies and programs (#4015). $keepProjectId stays in the list even when
     * it is one, so an item already there keeps its project when its form is saved.
     *
     * @param  array|false  $projects  Project rows with 'id' and 'type'.
     * @param  int|null  $keepProjectId  The project the edited item is in now, if any.
     * @return array The remaining rows, reindexed.
     */
    public function todoProjects(array|false $projects, ?int $keepProjectId = null): array
    {
        return array_values(array_filter(
            $projects ?: [],
            fn ($project): bool => is_array($project)
                && ($this->holdsTodos($project) || ($keepProjectId !== null && (int) ($project['id'] ?? 0) === $keepProjectId))
        ));
    }

    /**
     * Narrows a list of the signed-in user's own projects to those where they have a permission.
     *
     * People have few different roles, so one project per role is checked instead of every project.
     *
     * @param  array  $projects  Rows with 'id' of projects the user is assigned to.
     * @param  string  $permission  A project-scoped permission key that no project module can switch off.
     * @return array The remaining rows, reindexed.
     */
    public function whereAllowed(array $projects, string $permission): array
    {
        $roles = [];
        foreach ($projects === [] ? [] : $this->projectRepository->getUserProjectRelation($this->currentUserId()) as $relation) {
            $roles[(int) $relation['projectId']] ??= (string) $relation['projectRole'];
        }

        $allowed = [];

        return array_values(array_filter($projects, function (array $project) use ($roles, $permission, &$allowed): bool {
            $role = 'role '.($roles[(int) $project['id']] ?? '');

            return $allowed[$role] ??= $this->can($permission, (int) $project['id']);
        }));
    }

    /**
     * Whether a project row is a type that holds to-dos (not a strategy or program).
     *
     * @param  array  $project  A project row with 'type'.
     */
    private function holdsTodos(array $project): bool
    {
        return ! in_array($project['type'] ?? null, self::CONTAINER_TYPES, true);
    }

    /**
     * @api
     *
     * Returns the user's accessible projects ordered by the user's OWN
     * most-recent activity in each — specifically, the most recent
     * `zp_tickets.modified` timestamp where the user is the ticket's
     * editor or creator within that project. Projects with no
     * user-touched tickets fall to the bottom, sorted alphabetically.
     *
     * Distinct from getProjectsUserHasAccessTo (alphabetical) — this
     * surfaces "projects I'm actively working in" to the top, which is
     * what mobile's filter sheet wants for its top-N preview. Using
     * `project.modified` would pick up activity by anyone on the
     * project (not what the user asked for); this uses ticket-edit
     * activity scoped to the user.
     */
    public function getProjectsByUserActivity(): false|array
    {
        $userId = (int) session('userdata.id');
        if ($userId === 0) {
            return false;
        }

        // projectStatus 'open' excludes archived projects (state === -1) at the
        // query level — "projects I'm actively working in" shouldn't surface
        // archived ones. Without it this defaulted to 'all' and returned
        // archived projects too (they were padding the mobile project picker).
        $projects = $this->projectRepository->getUserProjects(userId: $userId, projectStatus: 'open', accessStatus: 'all');
        if (! $projects) {
            return false;
        }

        $projectIds = array_filter(array_map(fn ($p): int => (int) ($p['id'] ?? 0), $projects));
        if ($projectIds === []) {
            return $projects;
        }

        // Bulk-fetch per-project max(modified) where the user touched a
        // ticket — one query, then merge into the projects array. No N+1.
        $connection = app()->make(\Illuminate\Database\Connection::class);
        $rows = $connection->table('zp_tickets')
            ->select('projectId')
            ->selectRaw('MAX(modified) AS user_last_activity')
            ->whereIn('projectId', $projectIds)
            ->where(function ($q) use ($userId): void {
                $q->where('editorId', (string) $userId)
                    ->orWhere('userId', $userId);
            })
            ->groupBy('projectId')
            ->get();

        $activity = [];
        foreach ($rows as $row) {
            $activity[(int) $row->projectId] = $row->user_last_activity;
        }

        foreach ($projects as &$p) {
            $p['userLastActivity'] = $activity[(int) ($p['id'] ?? 0)] ?? null;
        }
        unset($p);

        usort($projects, function ($a, $b): int {
            $aActivity = $a['userLastActivity'] ?? null;
            $bActivity = $b['userLastActivity'] ?? null;
            if ($aActivity && $bActivity) {
                // YYYY-MM-DD HH:MM:SS sorts correctly via strcmp; desc.
                return strcmp($bActivity, $aActivity);
            }
            if ($aActivity) {
                return -1;
            }
            if ($bActivity) {
                return 1;
            }

            return strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        });

        return $projects;
    }

    /**
     * Sets the current project for the user.
     * If projectId is present in the query string, it sets the project based on that.
     * If projectId is not present, it checks if the currentProject is set in the session and sets the project based on that.
     * If currentProject is not set, it sets the currentProject to 0.
     * If lastProject setting is set in the user's settings, it sets the project based on that.
     * If lastProject setting is not set, it sets the currentProject to the first project assigned to the user.
     * If no projects are assigned to the user, it throws an Exception.
     *
     *
     * @throws \Exception
     */
    public function setCurrentProject(): void
    {

        if (isset($_GET['projectId'])) {
            $projectId = filter_var($_GET['projectId'], FILTER_SANITIZE_NUMBER_INT);

            if ($this->changeCurrentSessionProject($projectId) === true) {
                return;
            }
        }

        if (
            session()->has('currentProject')
            && $this->changeCurrentSessionProject(session('currentProject'))
        ) {
            return;
        }

        session(['currentProject' => 0]);

        // If last project setting is set use that
        $lastProject = $this->settingsRepo->getSetting('usersettings.'.session('userdata.id').'.lastProject');
        if (
            ! empty($lastProject)
            && $this->changeCurrentSessionProject($lastProject)
        ) {
            return;
        }

        $allProjects = $this->getProjectsAssignedToUser(session('userdata.id'));
        if ($allProjects === []) {
            return;
        }

        if ($this->changeCurrentSessionProject($allProjects[0]['id']) === true) {
            return;
        }

        throw new \Exception('Error trying to set a project');
    }

    /**
     * Gets the current project ID.
     * If the session variable "currentProject" is set, it returns its integer value.
     * Otherwise, it returns 0.
     *
     * @return int The current project ID.
     */
    public function getCurrentProjectId(): int
    {
        // Make sure that we never return a value less than 0.
        return max(0, (int) (session('currentProject') ?? 0));
    }

    /**
     * Change the current session project to the specified projectId.
     *
     * @param  mixed  $projectId  The ID of the project to set as current.
     * @return bool Returns true if the current project is successfully changed, false otherwise.
     *
     * @api
     */
    public function changeCurrentSessionProject($projectId): bool
    {
        if (! is_numeric($projectId)) {
            return false;
        }

        $projectId = (int) $projectId;

        if (
            session()->exists('currentProject') &&
            session('currentProject') == $projectId
        ) {
            return true;
        }

        // Nobody is signed in on the command line (installing with db:migrate), so there is no
        // project to open.
        if (session('userdata.id') === null) {
            return false;
        }

        session(['currentProjectName' => '']);

        if ($this->isUserAssignedToProject(session('userdata.id'), $projectId) === true) {
            // Get user project role

            $project = $this->getProject($projectId);

            if ($project) {
                if (
                    session()->exists('currentProject') &&
                    session('currentProject') == $project['id']
                ) {
                    return true;
                }

                $projectRole = $this->getProjectRole(session('userdata.id'), $projectId);

                session(['currentProject' => $projectId]);

                if (mb_strlen($project['name']) > 25) {
                    session(['currentProjectName' => mb_substr($project['name'], 0, 25).' (...)']);
                } else {
                    session(['currentProjectName' => $project['name']]);
                }

                session(['currentProjectClient' => $project['clientName']]);

                // Stored as a role key, or as a role name on legacy rows; unknown values inherit ('').
                // AuthenticateSession refreshes this value on every request the same way.
                $projectRoleKey = Roles::getRoleKey($projectRole);
                session(['userdata.projectRole' => $projectRoleKey === false ? '' : (string) Roles::getRoleString($projectRoleKey)]);

                session(['currentSprint' => '']);
                session(['currentIdeaCanvas' => '']);
                session(['lastTicketView' => '']);
                session(['lastFilterdTicketTableView' => '']);
                session(['lastFilterdTicketKanbanView' => '']);
                session(['currentWiki' => '']);
                session(['lastArticle' => '']);

                session(['currentSWOTCanvas' => '']);
                session(['currentLEANCanvas' => '']);
                session(['currentEMCanvas' => '']);
                session(['currentINSIGHTSCanvas' => '']);
                session(['currentSBCanvas' => '']);
                session(['currentRISKSCanvas' => '']);
                session(['currentEACanvas' => '']);
                session(['currentLBMCanvas' => '']);
                session(['currentOBMCanvas' => '']);
                session(['currentDBMCanvas' => '']);
                session(['currentSQCanvas' => '']);
                session(['currentCPCanvas' => '']);
                session(['currentSMCanvas' => '']);
                session(['currentRETROSCanvas' => '']);
                $this->settingsRepo->saveSetting('usersettings.'.session('userdata.id').'.lastProject', session('currentProject'));

                $recentProjects = $this->settingsRepo->getSetting('usersettings.'.session('userdata.id').'.recentProjects');
                $recent = safe_unserialize($recentProjects, []);

                if (is_array($recent) === false) {
                    $recent = [];
                }
                $key = array_search(session('currentProject'), $recent);
                if ($key !== false) {
                    unset($recent[$key]);
                }
                array_unshift($recent, session('currentProject'));

                $recent = array_slice($recent, 0, 20);

                $this->settingsRepo->saveSetting('usersettings.'.session('userdata.id').'.recentProjects', serialize($recent));

                session()->forget('projectsettings');

                self::dispatch_event('projects.setCurrentProject', $project);

                return true;
            } else {
                return false;
            }
        } else {
            return false;
        }
    }

    /**
     * Opens an item's project when the item is opened as a page.
     *
     * The rule: opening an item as a page (a link, a bookmark, the address bar) makes the item's
     * project the current project, so the menu, project switcher and page all show that project.
     * A window (modal), an htmx request or any other background request never switches: the page
     * behind it keeps its project.
     *
     * The CALLER must load the item and check that the user may see it BEFORE calling this. This
     * method only decides whether to switch; it is not an access check for the item. Typical use:
     *
     *     $item = $service->getItem($id);   // checks access against the item's own project
     *     if (! $item) { return 404; }
     *     if ($redirect = $projectService->openForPageLoad($item->projectId, $this->incomingRequest)) {
     *         return $redirect;
     *     }
     *     // ...show the page
     *
     * It switches only when all of these hold: the request is a page load
     * ({@see IncomingRequest::isPageLoad()}), the project differs from the current one, and
     * {@see self::changeCurrentSessionProject()} (which checks project access) really switched.
     *
     * The redirect reloads the same URL once, so the whole page, including the per-project module
     * check that runs before the controller, runs in the item's project. It drops `projectId` from
     * the query string: the CurrentProject middleware would switch back to it before the
     * controller runs, and the two would redirect forever. Every other query parameter is kept:
     * it belongs to the page, and the redirect goes to the same path on this app's own URL. The
     * caller returns the redirect before it changes anything, so the page acts on them once,
     * after the reload.
     *
     * Returns null when nothing switched (not a page load, already current, no access, or the
     * switch failed). The caller then shows the page as it is. So a failed switch never
     * redirects, and the reload can't loop.
     *
     * @param  int  $projectId  The item's own project.
     * @param  IncomingRequest  $request  The current request.
     * @return RedirectResponse|null A redirect to reload the page in the item's project, or null.
     */
    public function openForPageLoad(int $projectId, IncomingRequest $request): ?RedirectResponse
    {
        if ($projectId <= 0 || ! $request->isPageLoad()) {
            return null;
        }

        if ((int) session('currentProject') === $projectId) {
            return null;
        }

        // Only a switch that really made the project current may redirect; anything else would
        // load the same page again and again.
        if ($this->changeCurrentSessionProject($projectId) !== true || (int) session('currentProject') !== $projectId) {
            return null;
        }

        // The query string the browser sent, from the request URI. The query bag and QUERY_STRING
        // also hold what routing added (act, id), which must not end up in the URL.
        [, $queryString] = array_pad(explode('?', (string) $request->server->get('REQUEST_URI', ''), 2), 2, '');
        parse_str($queryString, $query);
        unset($query['projectId']);

        $url = BASE_URL.$request->getPathInfo();
        if ($query !== []) {
            $url .= '?'.http_build_query($query);
        }

        return Frontcontroller::redirect($url);
    }

    /**
     * Resets the current project by clearing all session data related to the project.
     */
    public function resetCurrentProject(): void
    {

        session(['currentProject' => '']);
        session(['currentProjectClient' => '']);
        session(['currentProjectName' => '']);

        session(['currentSprint' => '']);
        session(['currentIdeaCanvas' => '']);

        session(['currentSWOTCanvas' => '']);
        session(['currentLEANCanvas' => '']);
        session(['currentEMCanvas' => '']);
        session(['currentINSIGHTSCanvas' => '']);
        session(['currentSBCanvas' => '']);
        session(['currentRISKSCanvas' => '']);
        session(['currentEACanvas' => '']);
        session(['currentLBMCanvas' => '']);
        session(['currentOBMCanvas' => '']);
        session(['currentDBMCanvas' => '']);
        session(['currentSQCanvas' => '']);
        session(['currentCPCanvas' => '']);
        session(['currentSMCanvas' => '']);
        session(['currentRETROSCanvas' => '']);
        session()->forget('projectsettings');

        $this->settingsRepo->saveSetting('usersettings.'.session('userdata.id').'.lastProject', session('currentProject'));

        $this->setCurrentProject();
    }

    /**
     * Gets all users that have access to a project.
     * For direct access only set the teamOnly flag to true
     *
     * @param  int  $projectId  The ID of the project.
     * @return array An array of users assigned to the project.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getUsersAssignedToProject($projectId, $teamOnly = false): array
    {
        $users = $this->projectRepository->getUsersAssignedToProject($projectId, $teamOnly);

        foreach ($users as $key => $user) {

            if (dtHelper()->isValidDateString($user['modified'])) {
                $users[$key]['modified'] = dtHelper()->parseDbDateTime($user['modified'])->toIso8601ZuluString();
            } else {
                $users[$key]['modified'] = null;
            }
        }

        if ($users) {
            return $users;
        }

        return [];
    }

    /**
     * Gets all users that can access a project, honoring the project's access level
     * (psettings): directly assigned users plus — depending on the setting — all
     * active users ('all') or the client's active users ('clients').
     *
     * Use this for assignee/user pickers; use getUsersAssignedToProject() when only
     * the directly assigned team is wanted (e.g. notifications).
     *
     * @param  int  $projectId  The ID of the project.
     * @return array The users with access to the project.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getUsersWithAccessToProject(int $projectId): array
    {
        $users = $this->projectRepository->getUsersWithAccessToProject($projectId);

        foreach ($users as $key => $user) {
            if (dtHelper()->isValidDateString($user['modified'])) {
                $users[$key]['modified'] = dtHelper()->parseDbDateTime($user['modified'])->toIso8601ZuluString();
            } else {
                $users[$key]['modified'] = null;
            }
        }

        return $users;
    }

    /**
     * Checks if a user is assigned to a particular project.
     *
     * @param  int  $userId  The ID of the user being checked.
     * @param  int  $projectId  The ID of the project being checked.
     * @return bool Returns true if the user is assigned to the project, false otherwise.
     *
     * @api
     */
    public function isUserAssignedToProject(int $userId, int $projectId): bool
    {

        return $this->projectRepository->isUserAssignedToProject($userId, $projectId);
    }

    /**
     * Checks if a user is a member of a specific project.
     *
     * @param  int  $userId  - The ID of the user.
     * @param  int  $projectId  - The ID of the project.
     * @return bool - Returns true if the user is a member of the project, otherwise false.
     *
     * Needs view rights in the project, like its team list.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::VIEW, projectIdParam: 'projectId')]
    public function isUserMemberOfProject(int $userId, int $projectId): bool
    {
        return $this->projectRepository->isUserMemberOfProject($userId, $projectId);
    }

    /**
     * Adds a new project.
     *
     * @param  array  $values  The project data.
     *                         - name: string (required) The name of the project.
     *                         - details: string (optional) Additional details about the project.
     *                         - clientId: int (optional) The ID of the client associated with the project.
     *                         Left out or 0, the project goes under the organization's default client
     *                         (Company settings), or no client when none is set or it was deleted.
     *                         An id no client has is refused.
     *                         - hourBudget: int (optional) The hour budget for the project (defaults to 0).
     *                         - assignedUsers: string (optional) The list of assigned users (defaults to an empty string).
     *                         - dollarBudget: int (optional) The dollar budget for the project (defaults to 0).
     *                         - psettings: string (optional) The project settings (defaults to 'restricted').
     *                         - type: string (fixed value 'project') The type of the project.
     *                         - parent: int (optional) Id of a container project (program/strategy) to nest
     *                         the new project under. Ignored unless it references a program or strategy.
     *                         - start: string|null The start date of the project in user format or null.
     *                         - end: string|null The end date of the project in user format or null.
     * @return int|false The ID of the added project, or false if the project could not be added.
     *
     * @throws ValidationException When the name is missing or empty, or clientId names no client.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::CREATE, global: true)]
    public function addProject(array $values): int|false
    {
        // Mirrors the attribute in-body: MCP tools and other in-process callers bypass the gate.
        $this->authorize(ProjectsPermissions::CREATE, null, true);

        $values['name'] = $this->requiredName($values['name'] ?? null);

        if (empty($values['clientId'])) {
            $values['clientId'] = $this->defaultClientId();
        } else {
            $values['clientId'] = $this->knownClientId($values['clientId']);
        }

        return $this->createProject($values);
    }

    /**
     * The project name without the spaces around it. A project always has one.
     *
     * @param  mixed  $name  The name given for the project.
     * @return string The name to save.
     *
     * @throws ValidationException When the name is empty, only spaces or not a text.
     */
    private function requiredName(mixed $name): string
    {
        $name = is_string($name) || is_int($name) || is_float($name) ? trim((string) $name) : '';
        if ($name !== '') {
            return $name;
        }

        $message = $this->language->__('notification.no_project_name');

        throw new ValidationException(['name' => [$message]], $message);
    }

    /**
     * The client id as a number, when a client has it. A guessed or mistyped id would otherwise
     * save a project that shows no client and, set to "everyone in the client", is seen by
     * everyone without one. Only a whole number (or a string of digits) counts as an id, so the
     * value checked is the value saved: "1oops" or [99] are refused, not read as 1 or 99.
     *
     * @param  mixed  $clientId  The id given for the project's client.
     * @return int The client's id.
     *
     * @throws ValidationException When the value isn't an id or no client has it.
     */
    private function knownClientId(mixed $clientId): int
    {
        $isId = is_int($clientId) || (is_string($clientId) && ctype_digit($clientId));
        if ($isId && $this->clientRepo->getClient((int) $clientId) !== false) {
            return (int) $clientId;
        }

        $shown = is_scalar($clientId) ? (string) $clientId : (json_encode($clientId) ?: '(not an id)');
        $message = sprintf($this->language->__('notification.client_id_not_found'), $shown);

        throw new ValidationException(['clientId' => [$message]], $message);
    }

    /**
     * The client a project goes under when none is given: the default client set in Company
     * settings, while that client exists. Otherwise 0, no client.
     *
     * @return int The client id, or 0 for none.
     */
    private function defaultClientId(): int
    {
        $clientId = app()->make(SettingService::class)->getDefaultClientId();

        return $clientId > 0 && $this->clientRepo->getClient($clientId) !== false ? $clientId : 0;
    }

    /**
     * Creates a project WITHOUT an authorization check.
     *
     * For system flows only — the onboarding default project (created for any newly signed-up
     * user, whatever their role) and the CLI installer (no session). Never expose this over
     * JSON-RPC or call it with request data; user-initiated creation goes through addProject().
     *
     * @param  array  $values  The project data (see addProject()).
     * @return int|false The ID of the added project, or false if the project could not be added.
     *
     * @internal
     */
    public function createProject(array $values): int|false
    {
        // A project may only be nested under a CONTAINER project (a program or a strategy),
        // never under another regular project. Validated here (not just in the controller)
        // because addProject() — reachable via JSON-RPC — delegates to this method.
        $parent = null;
        if (! empty($values['parent'])) {
            $parentProject = $this->projectRepository->getProject((int) $values['parent']);
            if (is_array($parentProject) && in_array($parentProject['type'] ?? '', self::CONTAINER_TYPES, true)) {
                $parent = (int) $values['parent'];
            }
        }

        $values = [
            'name' => $values['name'],
            // Plain text from JSON-RPC or MCP keeps its line breaks and lists; editor HTML passes through.
            'details' => Str::textToHtml($values['details'] ?? ''),
            'clientId' => $values['clientId'],
            'hourBudget' => $values['hourBudget'] ?? 0,
            'assignedUsers' => $values['assignedUsers'] ?? '',
            'dollarBudget' => $values['dollarBudget'] ?? 0,
            'psettings' => $values['psettings'] ?? 'restricted',
            'type' => 'project',
            'parent' => $parent,
            'start' => $values['start'] ?? null,
            'end' => $values['end'] ?? null,
        ];
        // User dates arrive in the user's timezone; the database stores UTC.
        if ($values['start'] != null) {
            $values['start'] = format(value: $values['start'], fromFormat: FromFormat::UserDateStartOfDay)->isoDateTimeUTC();
        }
        if ($values['end'] != null) {
            $values['end'] = format($values['end'], fromFormat: FromFormat::UserDateEndOfDay)->isoDateTimeUTC();
        }

        $projectId = $this->projectRepository->addProject($values);

        if ($projectId !== false && $projectId > 0) {
            ProjectCreated::dispatch(projectId: $projectId, type: $values['type']);

            // The team it was created with (the creator is added too, but isn't told). Only
            // members the repository actually saved: it skips entries without a projectRole.
            foreach (is_array($values['assignedUsers']) ? $values['assignedUsers'] : [] as $user) {
                $userId = is_array($user) && isset($user['projectRole']) ? (int) ($user['id'] ?? 0) : 0;
                if ($userId > 0) {
                    ProjectMemberAdded::dispatch(projectId: (int) $projectId, userId: $userId);
                }
            }
        }

        return $projectId;
    }

    /**
     * Duplicates a project with the specified details.
     *
     * @param  int  $projectId  The ID of the project to duplicate.
     * @param  int  $clientId  The ID of the client for the duplicate project.
     * @param  string  $projectName  The name of the duplicate project.
     * @param  string  $userStartDate  The start date of the duplicate project in the format specified by the language setting.
     * @param  bool  $assignSameUsers  Whether to assign the same users as the original project.
     * @return bool|int Returns true if the project was successfully duplicated, or the ID of the new project if successful.
     *
     * @throws ValidationException When the name is empty.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::CREATE, global: true)]
    public function duplicateProject(int $projectId, int $clientId, string $projectName, string $userStartDate, bool $assignSameUsers): bool|int
    {
        $projectName = $this->requiredName($projectName);

        if (! empty($userStartDate)) {

            try {
                $startDate = dtHelper()->parseUserDateTime($userStartDate)->startOfDay();
            } catch (\Exception) {
                $startDate = dtHelper()->userNow()->startOfDay();
            }

        }

        // Ignoring
        // Comments, files, timesheets, personalCalendar EventDispatcher
        $oldProjectId = $projectId;

        // Copy project Entry
        $projectValues = $this->getProject($projectId);

        $copyProject = [
            'name' => $projectName,
            'clientId' => $clientId,
            'details' => $projectValues['details'],
            'state' => $projectValues['state'],
            'hourBudget' => $projectValues['hourBudget'],
            'dollarBudget' => $projectValues['dollarBudget'],
            'psettings' => $projectValues['psettings'],
            'assignedUsers' => [],
        ];

        if ($assignSameUsers) {
            $projectUsers = $this->projectRepository->getUsersAssignedToProject($projectId);

            foreach ($projectUsers as $user) {
                $copyProject['assignedUsers'][] = ['id' => $user['id'], 'projectRole' => $user['projectRole']];
            }
        }

        $projectSettingsKeys = ['retrolabels', 'ticketlabels', 'idealabels'];
        $newProjectId = $this->projectRepository->addProject($copyProject);

        // The copy gets the same modules switched on and off.
        $sourceModules = $this->projectRepository->getModuleOverrides($projectId);
        $this->projectRepository->updateModuleOverrides($newProjectId, fn (array $modules): array => $sourceModules);

        // ProjectSettings
        foreach ($projectSettingsKeys as $key) {
            $setting = $this->settingsRepo->getSetting('projectsettings.'.$projectId.'.'.$key);

            if ($setting !== false) {
                $this->settingsRepo->saveSetting('projectsettings.'.$newProjectId.'.'.$key, $setting);
            }
        }

        // Duplicate all todos without dependent Ticket set
        $allTickets = $this->ticketRepository->getAllByProjectId($projectId);

        // Only work starts and due dates can anchor the copy, even if they are all in the future.
        $oldestTicket = null;
        foreach ($allTickets as $ticket) {
            foreach ([$ticket->editFrom, $ticket->dateToFinish] as $date) {
                if (dtHelper()->isValidDateString($date)) {
                    $candidate = dtHelper()->parseDbDateTime($date);
                    if ($oldestTicket === null || $candidate < $oldestTicket) {
                        $oldestTicket = $candidate;
                    }
                }
            }
        }

        $projectStart = $startDate ?? dtHelper()->userNow()->startOfDay();
        $firstDay = $oldestTicket?->setToUserTimezone()->startOfDay() ?? $projectStart;

        // Keep the diff for projectDuplicated. Adding its months to each To-Do would change the gaps.
        $interval = $firstDay->diff($projectStart);
        $daysToShift = (int) round($firstDay->diffInDays($projectStart, false));

        // oldId = > newId
        $ticketIdList = [];

        // Create all tickets first
        foreach ($allTickets as $ticket) {
            $dates = [];
            foreach (['dateToFinish', 'editFrom', 'editTo'] as $field) {
                $dates[$field] = dtHelper()->isValidDateString($ticket->$field)
                    ? dtHelper()->parseDbDateTime($ticket->$field)->setToUserTimezone()->addDays($daysToShift)->formatDateTimeForDb()
                    : '';
            }

            $ticketValues = [
                'headline' => $ticket->headline,
                'type' => $ticket->type,
                'description' => $ticket->description,
                'projectId' => $newProjectId,
                'editorId' => $ticket->editorId,
                'userId' => session('userdata.id'),
                'date' => dtHelper()->dbNow()->formatDateTimeForDb(),
                'dateToFinish' => $dates['dateToFinish'],
                'status' => $ticket->status,
                'storypoints' => $ticket->storypoints,
                'hourRemaining' => $ticket->hourRemaining,
                'planHours' => $ticket->planHours,
                'priority' => $ticket->priority,
                'sprint' => '',
                'acceptanceCriteria' => $ticket->acceptanceCriteria,
                'tags' => $ticket->tags,
                'editFrom' => $dates['editFrom'],
                'editTo' => $dates['editTo'],
                'dependingTicketId' => '',
                'milestoneid' => '',
            ];

            $newTicketId = $this->ticketRepository->addTicket($ticketValues);

            $ticketIdList[$ticket->id] = $newTicketId;
        }

        // Point each copy at the copies of its milestone and parent. The originals are never
        // touched: patching $ticket->id here used to move the source project's To-Dos onto the
        // new project's milestones and left the copies without any.
        foreach ($allTickets as $ticket) {

            $copiedTicketId = $ticketIdList[$ticket->id] ?? null;

            if (empty($copiedTicketId)) {
                continue;
            }

            $values = [];

            if (! empty($ticket->milestoneid)) {
                $copiedMilestoneId = $ticketIdList[$ticket->milestoneid] ?? null;

                if ($copiedMilestoneId === null) {
                    Log::warning('Issue copying project. New Milestone was not found.');
                } else {
                    $values['milestoneid'] = $copiedMilestoneId;
                }
            }

            if (! empty($ticket->dependingTicketId)) {
                $copiedParentId = $ticketIdList[$ticket->dependingTicketId] ?? null;

                if ($copiedParentId === null) {
                    Log::warning('Issue copying project. New ticket dependency was not found.');
                } else {
                    $values['dependingTicketId'] = $copiedParentId;
                }
            }

            if ($values !== []) {
                $this->ticketRepository->patchTicket($copiedTicketId, $values);
            }
        }

        // Ideas
        $this->duplicateCanvas(
            repository: IdeaRepository::class,
            originalProjectId: $projectId,
            newProjectId: $newProjectId
        );

        $this->duplicateCanvas(
            repository: GoalcanvaRepository::class,
            originalProjectId: $projectId,
            newProjectId: $newProjectId
        );

        $this->duplicateCanvas(
            repository: Wiki::class,
            originalProjectId: $projectId,
            newProjectId: $newProjectId,
            canvasTypeName: 'wiki'
        );

        $this->duplicateCanvas(
            repository: BlueprintsRepository::class,
            originalProjectId: $projectId,
            newProjectId: $newProjectId,
            canvasTypeName: 'leancanvas'
        );

        self::dispatchEvent('projectDuplicated', ['projectId' => $projectId, 'newProjectId' => $newProjectId, 'startDate' => $projectStart, 'interval' => $interval]);

        return $newProjectId;
    }

    /**
     * Duplicate a canvas from one project to another.
     *
     * @param  string  $repository  The repository class to use for CRUD operations
     * @param  int  $originalProjectId  The ID of the original project
     * @param  int  $newProjectId  The ID of the new project
     * @param  string  $canvasTypeName  The canvas type name (optional)
     * @return bool True if the canvas is duplicated successfully, false otherwise
     */
    private function duplicateCanvas(string $repository, int $originalProjectId, int $newProjectId, string $canvasTypeName = ''): bool
    {

        // Source item id => its copy. Kept across boards, so a parent on another board is found.
        $copies = [];
        $canvasRepo = app()->make($repository);
        $canvasBoards = $canvasRepo->getAllCanvas($originalProjectId, $canvasTypeName);

        // The consolidated Blueprints repository derives its comment module from
        // the canvas type and requires it to be passed explicitly to
        // getCanvasItemsById(). Legacy domain repositories (Ideas, Goalcanvas,
        // Wiki) take a single id argument and derive the module themselves, so
        // only build/pass the module for "<slug>canvas" types.
        $commentModule = str_ends_with($canvasTypeName, 'canvas')
            ? $canvasTypeName.'item'
            : null;

        foreach ($canvasBoards as $canvas) {
            $canvasValues = [
                'title' => $canvas['title'],
                'author' => session('userdata.id'),
                'projectId' => $newProjectId,
                'description' => $canvas['description'] ?? '',
            ];

            $newCanvasId = $canvasRepo->addCanvas($canvasValues, $canvasTypeName);

            $canvasItems = $commentModule === null
                ? $canvasRepo->getCanvasItemsById($canvas['id'])
                : $canvasRepo->getCanvasItemsById($canvas['id'], $commentModule);

            if ($canvasItems && count($canvasItems) > 0) {
                // Build parent Array
                // oldId => newId
                $idMap = [];

                foreach ($canvasItems as $item) {

                    $milestoneId = '';
                    if (isset($idMap[$item['milestoneId']])) {
                        $milestoneId = $idMap[$item['milestoneId']];
                    }

                    // A goal's "kpi" is the goal it adds up into. The copy is not part of that goal:
                    // it is linked below, and only when the parent goal was copied too.
                    $isGoal = ($item['box'] ?? '') === 'goal';

                    $canvasItemValues = [
                        'description' => $item['description'] ?? '',
                        'assumptions' => $item['assumptions'] ?? '',
                        'data' => $item['data'] ?? '',
                        'conclusion' => $item['conclusion'] ?? '',
                        'box' => $item['box'] ?? '',
                        'author' => $item['author'] ?? '',

                        'canvasId' => $newCanvasId,
                        'sortindex' => $item['sortindex'] ?? '',
                        'status' => $item['status'] ?? '',
                        'relates' => $item['relates'] ?? '',
                        'milestoneId' => $milestoneId,
                        'title' => $item['title'] ?? '',
                        'parent' => $item['parent'] ?? '',
                        'featured' => $item['featured'] ?? '',
                        'tags' => $item['tags'] ?? '',
                        'kpi' => $isGoal ? '' : ($item['kpi'] ?? ''),
                        'data1' => $item['data1'] ?? '',
                        'data2' => $item['data2'] ?? '',
                        'data3' => $item['data3'] ?? '',
                        'data4' => $item['data4'] ?? '',
                        'data5' => $item['data5'] ?? '',
                        'startDate' => '',
                        'endDate' => '',
                        'setting' => $item['setting'] ?? '',
                        'metricType' => $item['metricType'] ?? '',
                        'startValue' => '',
                        'currentValue' => '',
                        'endValue' => $item['endValue'] ?? '',
                        'impact' => $item['impact'] ?? '',
                        'effort' => $item['effort'] ?? '',
                        'probability' => $item['probability'] ?? '',
                        'action' => $item['action'] ?? '',
                        'assignedTo' => $item['assignedTo'] ?? '',
                    ];

                    $newId = $canvasRepo->addCanvasItem($canvasItemValues);
                    $idMap[$item['id']] = $newId;
                    $copies[$item['id']] = ['id' => (int) $newId, 'parent' => (int) ($item['parent'] ?? 0), 'parentGoal' => $isGoal ? (int) ($item['kpi'] ?? 0) : 0];
                }
            }
        }

        // Point each copy at the copy of its parent. The originals are never written: patching
        // them here blanked their parent and relates values.
        foreach ($copies as $copy) {
            if (isset($copies[$copy['parent']])) {
                $canvasRepo->patchCanvasItem($copy['id'], ['parent' => $copies[$copy['parent']]['id']]);
            }
            if (isset($copies[$copy['parentGoal']])) {
                $canvasRepo->patchCanvasItem($copy['id'], ['kpi' => $copies[$copy['parentGoal']]['id']]);
            }
        }

        return true;
    }

    /**
     * Patches a project with partial updates.
     *
     * Unlike editProject(), this method only updates the fields provided in $params,
     * preserving all other existing values including the project type.
     *
     * Recommended for API usage to avoid accidentally overwriting fields.
     *
     * A plain day for start or end (2026-12-31) is that day in the caller's timezone, from its start
     * or up to its end. An ISO 8601 date and time is that moment, in the caller's timezone unless it
     * has an offset. YYYY-MM-DD HH:MM:SS, the format a project is read in, is UTC.
     *
     * @param  int  $id  The ID of the project.
     * @param  array  $params  Fields to update (only these fields will be changed).
     * @return bool Returns true if the project was successfully updated, false otherwise.
     *
     * @throws ValidationException When name is sent empty, or start or end is not a real day.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function patch($id, $params): bool
    {
        // Mirrors the attribute in-body: MCP tools and other in-process callers bypass the gate.
        $this->authorize(ProjectsPermissions::EDIT, null, true);

        if (array_key_exists('name', $params)) {
            $params['name'] = $this->requiredName($params['name']);
        }

        $params = $this->rejectCyclicParent((int) $id, $params);
        $params = self::detailsAsHtml($params);
        $params = self::projectDatesForDb($params);

        // The repository reports success for zero affected rows, so only a project that
        // existed before the write can transition into archived.
        $previousProject = array_key_exists('state', $params)
            ? $this->projectRepository->getProject((int) $id)
            : false;

        $patched = $this->projectRepository->patch($id, $params);

        if ($patched && is_array($previousProject)) {
            $this->dispatchArchivedOnTransition((int) $id, $previousProject['state'] ?? null, $params['state']);
        }

        return $patched;
    }

    /** Settings key recording the onboarding default project created for a user. */
    public const ONBOARDING_PROJECT_SETTING = 'user.%d.onboardingProjectId';

    /** Fields the first-login onboarding steps may change on a project. */
    private const ONBOARDING_PATCHABLE_FIELDS = ['name', 'details'];

    /**
     * Patch the name/details of a project from the first-login onboarding wizard.
     *
     * Unlike patch() this does not require the company-wide projects.edit capability, because the
     * wizard is shown to any newly signed-up user. It is NOT a bypass: the caller must either hold
     * projects.edit, or the project must be the onboarding default project that was created for
     * the session user (recorded at creation time) AND the user must still be assigned to it.
     * Only `name` and `details` are written. A denial is logged and returns false so onboarding
     * never traps the user.
     *
     * @param  int  $projectId  The project to patch (the session's current project in the wizard).
     * @param  array<string, mixed>  $params  Fields to update; anything but name/details is dropped.
     * @return bool True when the project was patched.
     *
     * @internal Onboarding wizard only. Not exposed over JSON-RPC.
     */
    public function patchOnboardingProject(int $projectId, array $params): bool
    {
        $params = array_intersect_key($params, array_flip(self::ONBOARDING_PATCHABLE_FIELDS));

        if ($projectId <= 0 || $params === []) {
            return false;
        }

        if (! $this->userMayPatchOnboardingProject($projectId)) {
            Log::info('Onboarding project patch denied for project '.$projectId.' (user '.(session('userdata.id') ?? 'guest').')');

            return false;
        }

        return $this->projectRepository->patch($projectId, $params);
    }

    /**
     * Whether the session user may change $projectId through the onboarding wizard: company-wide
     * project editors always; otherwise only the user's own onboarding default project, while
     * they are still assigned to it.
     *
     * @param  int  $projectId  The project the wizard wants to change.
     */
    private function userMayPatchOnboardingProject(int $projectId): bool
    {
        if ($this->can(ProjectsPermissions::EDIT, null, true)) {
            return true;
        }

        $userId = $this->currentUserId();
        if ($userId === null || $userId <= 0) {
            return false;
        }

        $onboardingProjectId = (int) $this->settingsRepo->getSetting(sprintf(self::ONBOARDING_PROJECT_SETTING, $userId));

        return $onboardingProjectId === $projectId
            && $this->isUserAssignedToProject($userId, $projectId);
    }

    /**
     * Drops a parent assignment that would make the project its own ancestor.
     *
     * A project pointing at itself (or at one of its descendants) creates a cycle in
     * the hierarchy, which used to hang the project selector on every page. Invalid
     * assignments are removed from the value set so the stored parent stays unchanged.
     *
     * @param  int  $projectId  The project being written.
     * @param  array  $values  The values about to be persisted.
     * @return array The values with any cyclic parent assignment removed.
     */
    private function rejectCyclicParent(int $projectId, array $values): array
    {
        if (empty($values['parent'])) {
            return $values;
        }

        $current = (int) $values['parent'];
        $steps = 0;

        while ($current > 0 && $steps < 100) {
            if ($current === $projectId) {
                Log::warning("Rejected parent assignment for project {$projectId}: parent {$values['parent']} would create a hierarchy cycle.");
                unset($values['parent']);

                return $values;
            }

            $parentProject = $this->projectRepository->getProject($current);
            $current = (int) ($parentProject['parent'] ?? 0);
            $steps++;
        }

        return $values;
    }

    /**
     * Retrieves the avatar for a project.
     *
     * @param  mixed  $id  The ID of the project.
     * @return SVG|Response|string Returns either an SVG file, a file response or a path to a file
     *
     * Needs view rights in the project.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::VIEW, projectIdParam: 'id')]
    public function getProjectAvatar($id): SVG|Response|string
    {
        $project = $this->projectRepository->getProjectAvatar($id);

        if (empty($project)) {
            return $this->avatarcreator->getAvatar('🦄');
        }

        $this->avatarcreator->setFilePrefix('project');
        $this->avatarcreator->setBackground('#555555');

        // If user uploaded return uploaded file
        if (! empty($project['avatar'])) {

            $file = $this->fileService->getFileById($project['avatar']);
            if ($file) {
                return $file;
            }

        }

        $avatar = $this->avatarcreator->getAvatar($project['name']);

        return self::dispatch_filter('afterGettingAvatar', $avatar, ['projectId' => $id]);
    }

    /**
     * Sets the avatar for a project.
     *
     * @param  mixed  $file  The file containing the avatar.
     * @param  mixed  $projectId  The id of the project.
     * @return bool Indicates whether the avatar was successfully set.
     *
     * @throws BindingResolutionException
     *
     * @internal Not @api: invoked only by Projects\Controllers\ProjectImage, which
     *           authorizes the upload (manager+ on the target project). Exposing a
     *           setter that trusts a caller-supplied $projectId over JSON-RPC would
     *           let any user overwrite another project's avatar.
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function setProjectAvatar($file, $projectId): bool
    {

        $project = $this->projectRepository->getProject($projectId);

        // Save the path to the old picture
        $oldPicture = null;
        if (isset($project['avatar']) && $project['avatar'] > 0) {
            $oldPicture = $project['avatar'];
        }

        $leantimeFile = $this->fileService->upload($file, 'project', $projectId);

        if ($leantimeFile
            && $this->projectRepository->setPicture($leantimeFile['fileId'], $projectId)
            && $oldPicture) {

            try {
                $this->fileService->deleteFile($oldPicture);
            } catch (\Exception $e) {
                Log::warning('Could not delete old profile picture: '.$e->getMessage());
                Log::warning($e);
            }

        }

        return true;
    }

    /**
     * Retrieves all projects.
     *
     * @return array The projects.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function getAllProjects()
    {
        return $this->projectRepository->getAll();
    }

    /**
     * Gets all strategy projects.
     *
     * Admins/owners see every strategy; everyone else only the ones they can access.
     *
     * @return array Strategies with their details
     *
     * @api
     */
    public function getAllStrategies(): array
    {
        return $this->filterToAccessibleProjects($this->projectRepository->getProjectsByType('strategy'));
    }

    /**
     * Gets all program projects.
     *
     * Admins/owners see every program; everyone else only the ones they can access.
     *
     * @return array Programs with their details
     *
     * @api
     */
    public function getAllPrograms(): array
    {
        return $this->filterToAccessibleProjects($this->projectRepository->getProjectsByType('program'));
    }

    /**
     * Reduce a project list to the projects the session user has access to. Admins/owners
     * (who access every project) get the list unchanged.
     *
     * @param  array|false  $projects  Project rows (each with an `id`).
     * @return array The visible project rows, re-indexed.
     */
    private function filterToAccessibleProjects(array|false $projects): array
    {
        if (! is_array($projects)) {
            return [];
        }

        if (Roles::seesAllProjects(session('userdata.role'))) {
            return $projects;
        }

        $accessibleProjects = $this->getProjectsUserHasAccessTo() ?: [];
        $accessibleIds = array_flip(array_map(intval(...), array_column($accessibleProjects, 'id')));

        return array_values(array_filter(
            $projects,
            static fn ($project): bool => isset($accessibleIds[(int) ($project['id'] ?? 0)])
        ));
    }

    /**
     * Retrieves the setup checklist for a project.
     *
     * @param  int  $projectId  The ID of the project.
     * @return array The setup checklist for the project
     */
    #[RequiresPermission(ProjectsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getProjectSetupChecklist($projectId): array
    {
        $progressSteps = [
            'define' => [
                'title' => 'label.define',
                'description' => 'checklist.define.description',
                'tasks' => [
                    'description' => [
                        'title' => 'label.projectDescription',
                        'status' => '',
                        'link' => BASE_URL.'/projects/showProject/'.session('currentProject').'',
                        'description' => 'checklist.define.tasks.description',
                    ],
                    'defineTeam' => [
                        'title' => 'label.defineTeam',
                        'status' => '',
                        'link' => BASE_URL.'/projects/showProject/'.session('currentProject').'#team',
                        'description' => 'checklist.define.tasks.defineTeam',
                    ],
                    'createBlueprint' => [
                        'title' => 'label.createBlueprint',
                        'status' => '',
                        'link' => BASE_URL.'/blueprints/showBoards/',
                        'description' => 'checklist.define.tasks.createBlueprint',
                    ],
                ],
                'status' => '',
            ],
            'goals' => [
                'title' => 'label.setGoals',
                'description' => 'checklist.goals.description',
                'tasks' => [
                    'setGoals' => [
                        'title' => 'label.setGoals',
                        'status' => '',
                        'link' => BASE_URL.'/goalcanvas/dashboard',
                        'description' => 'checklist.goals.tasks.setGoals',
                    ],
                ],
                'status' => '',
            ],
            'timeline' => [
                'title' => 'label.setTimeline',
                'description' => 'checklist.timeline.description',
                'tasks' => [
                    'createMilestones' => [
                        'title' => 'label.createMilestones',
                        'status' => '',
                        'link' => BASE_URL.'/tickets/roadmap',
                        'description' => 'checklist.timeline.tasks.createMilestones',
                    ],

                ],
                'status' => '',
            ],
            'implementation' => [
                'title' => 'label.implement',
                'description' => 'checklist.implementation.description',
                'tasks' => [
                    'createTasks' => [
                        'title' => 'label.createTasks',
                        'status' => '', 'link' => BASE_URL.'/tickets/showAll',
                        'description' => 'checklist.implementation.tasks.createTasks ',
                    ],
                    'finish80percent' => [
                        'title' => 'label.finish80percent',
                        'status' => '',
                        'link' => BASE_URL.'/reports/show',
                        'description' => 'checklist.implementation.tasks.finish80percent',
                    ],
                ],
                'status' => '',
            ],
        ];

        // Todo determine tasks that are done.
        $project = $this->getProject($projectId);
        // Project Description
        if ($project['details'] != '') {
            $progressSteps['define']['tasks']['description']['status'] = 'done';
        }

        /*
        if ($project['numUsers'] > 1) {
            $progressSteps["define"]["tasks"]["defineTeam"]["status"] = "done";
        }

        if ($project['numDefinitionCanvas'] >= 1) {
            $progressSteps["define"]["tasks"]["createBlueprint"]["status"] = "done";
        }*/

        $goals = app()->make(GoalcanvaRepository::class);
        $allCanvas = $goals->getAllCanvas($projectId);

        $totalGoals = 0;
        foreach ($allCanvas as $goalsCanvas) {
            $totalGoals = $totalGoals + $goalsCanvas['boxItems'];
        }
        if ($totalGoals > 0) {
            $progressSteps['define']['goals']['setGoals']['status'] = 'done';
        }

        /*
        if ($project['numberMilestones'] >= 1) {
            $progressSteps["timeline"]["tasks"]["createMilestones"]["status"] = "done";
        }

        if ($project['numberOfTickets'] >= 1) {
            $progressSteps["implementation"]["tasks"]["createTasks"]["status"] = "done";
        }*/

        $percentDone = $this->getProjectProgress($projectId);
        if ($percentDone['percent'] >= 80) {
            $progressSteps['implementation']['tasks']['finish80percent']['status'] = 'done';
        }

        // Add overrides
        if (! $stepsCompleted = $this->settingsRepo->getSetting("projectsettings.$projectId.stepsComplete")) {
            $stepsCompleted = [];
        } else {
            $stepsCompleted = safe_unserialize($stepsCompleted, []);
        }

        $stepsCompleted = array_map(fn ($status): string => 'done', $stepsCompleted);

        $halfStep = (1 / count($progressSteps)) / 2 * 100;
        $position = 0;
        $debug = [];
        foreach ($progressSteps as $name => $step) {
            // set the "left" css position for the step on the progress bar
            $progressSteps[$name]['positionLeft'] = ($position++ / count($progressSteps) * 100) + $halfStep;

            // set the status based on the stepsCompleted setting
            data_set(
                $progressSteps,
                "$name.tasks",
                collect(data_get($progressSteps, "$name.tasks"))
                    ->map(function ($task, $key) use ($stepsCompleted) {
                        $task['status'] = $stepsCompleted[$key] ?? '';

                        return $task;
                    })
                    ->toArray()
            );

            // check for any open tasks
            if (in_array('', data_get($progressSteps, "$name.tasks.*.status"))) {
                if (
                    $name == array_key_first($progressSteps)
                    || ($previousValue['stepType'] ?? '') == 'complete'
                ) {
                    $progressSteps[$name]['stepType'] = 'current';
                } else {
                    $progressSteps[$name]['stepType'] = '';
                }

                $progressSteps[$name]['status'] = '';
                $previousValue = $progressSteps[$name];

                continue;
            }

            // otherwise, set the step as completed
            $progressSteps[$name]['status'] = 'done';
            if (
                ! in_array($previousValue['stepType'] ?? null, ['current', ''])
                || $name == array_key_first($progressSteps)
            ) {
                $progressSteps[$name]['stepType'] = 'complete';
            } else {
                $progressSteps[$name]['stepType'] = '';
            }
            $previousValue = $progressSteps[$name];
        }

        // Set the Percentage done of the progress Bar
        $numberDone = count(array_filter(data_get($progressSteps, '*.stepType'), fn ($status): bool => $status == 'complete'));
        $stepsTotal = count($progressSteps);
        $percentDone = $numberDone == $stepsTotal ? 100 : $numberDone / $stepsTotal * 100 + $halfStep;

        return [
            $progressSteps,
            $percentDone,
        ];
    }

    /**
     * Updates the progress of a project.
     *
     * @param  string|array  $stepsComplete  The steps completed for the project.
     * @param  int  $projectId  The ID of the project.
     */
    public function updateProjectProgress($stepsComplete, $projectId): void
    {
        if (empty($stepsComplete)) {
            return;
        }

        $stepsDoneArray = [];
        if (is_string($stepsComplete)) {
            parse_str($stepsComplete, $stepsDoneArray);
        } else {
            $stepsDoneArray = $stepsComplete;
        }

        $settingKey = "projectsettings.$projectId.stepsComplete";
        $stepsDone = serialize($stepsDoneArray);

        // Two quick first ticks save at the same time: only one of them may create the row.
        $isFirstTick = $this->settingsRepo->getSetting($settingKey) === false;
        if ($isFirstTick && $this->settingsRepo->addSettingIfAbsent($settingKey, $stepsDone)) {
            return;
        }

        $this->settingsRepo->saveSetting($settingKey, $stepsDone);
    }

    /**
     * Edits the project relations of a user.
     *
     * @param  int  $id  The ID of the user.
     * @param  array  $projects  The projects to be edited.
     * @return bool True if the project relations were successfully edited, false otherwise.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function editUserProjectRelations($id, $projects): bool
    {
        $previousProjectIds = array_map(
            static fn (array $relation): int => (int) $relation['projectId'],
            $this->projectRepository->getUserProjectRelation((int) $id)
        );

        $result = $this->projectRepository->editUserProjectRelations($id, $projects);

        foreach (array_unique(array_map(intval(...), (array) $projects)) as $projectId) {
            if ($projectId > 0 && ! in_array($projectId, $previousProjectIds, true)) {
                ProjectMemberAdded::dispatch(projectId: $projectId, userId: (int) $id);
            }
        }

        return $result;
    }

    /**
     * Adds a single user to a project, leaving their other project
     * relations untouched.
     *
     * Exists because {@see self::editUserProjectRelations()} is a full
     * REPLACE — it deletes any relation not present in the array it is
     * given. Callers that only want to add one membership had to read the
     * user's current projects, append, and write the whole set back; if
     * that read returned an incomplete list for any reason, the write
     * silently deleted every other assignment the user had. This method
     * removes the need for that read-modify-write entirely.
     *
     * Idempotent: an existing membership is left alone and reported as
     * false rather than inserted twice. The check matters because
     * `zp_relationuserproject` has no unique index on
     * (userId, projectId) — a blind insert would produce duplicate rows
     * and show the person twice on the project team.
     *
     * Permission is deliberately identical to editUserProjectRelations
     * (global projects.edit, i.e. manager+). Assigning users to projects
     * is a company-scoped action; gating this per-project instead would
     * let a project-scoped editor grant access to a project, which is
     * more power than they have today.
     *
     * @param  int  $userId  The user to add.
     * @param  int  $projectId  The project to add them to.
     * @param  string  $projectRole  Optional per-project role.
     * @return bool True when a relation was created, false when the user
     *              was already a member (or the ids were invalid).
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function addUserToProject(int $userId, int $projectId, string $projectRole = ''): bool
    {
        if ($userId <= 0 || $projectId <= 0) {
            return false;
        }

        // Fail closed on ids that don't resolve to a real row. isUserMemberOfProject()
        // returns false for a missing user or project, so without this guard
        // addProjectRelation() would blindly write an orphan relation row —
        // corrupting zp_relationuserproject and breaking downstream listeners that
        // assume both ids resolve.
        if (empty($this->userRepo->getUser($userId)) || empty($this->projectRepository->getProject($projectId))) {
            return false;
        }

        // Idempotence is a check-then-insert. zp_relationuserproject has no unique
        // index on (userId, projectId), so two concurrent adds could both pass this
        // check and each insert. That's bounded (a duplicate membership row, not
        // corruption); a unique index is the real fix and is left as a follow-up.
        // isUserMemberOfProject, NOT isUserAssignedToProject: the latter
        // answers "can this user reach the project", which is true for
        // every admin and owner regardless of any relation row. Using it
        // here would make the method a silent no-op for exactly those
        // users — an admin could never be added to a project team, and
        // callers would get false ("already a member") for someone who
        // isn't on the team at all. Membership is what we're writing, so
        // membership is what we check.
        if ($this->projectRepository->isUserMemberOfProject($userId, $projectId)) {
            return false;
        }

        $this->projectRepository->addProjectRelation($userId, $projectId, $projectRole);

        ProjectMemberAdded::dispatch(projectId: $projectId, userId: $userId);

        return true;
    }

    /**
     * Removes one user from one project's team, leaving their other projects alone.
     *
     * The counterpart of addUserToProject(), with the same permission.
     *
     * @param  int  $userId  The user to remove.
     * @param  int  $projectId  The project to remove them from.
     * @return bool True when a membership was removed; false when they weren't on the team (or the ids were invalid).
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function removeUserFromProject(int $userId, int $projectId): bool
    {
        if ($userId <= 0 || $projectId <= 0 || ! $this->projectRepository->isUserMemberOfProject($userId, $projectId)) {
            return false;
        }

        $this->projectRepository->deleteProjectRelation($userId, $projectId);

        return true;
    }

    /**
     * Removes all project relations for a given user.
     *
     * @param  int  $userId  The user ID
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function deleteAllUserProjectRelations(int $userId): void
    {
        $this->projectRepository->deleteAllProjectRelations($userId);
    }

    /**
     * Retrieves the project relations for a given user.
     *
     * Callers read their OWN relations (the userId is pinned to the session user) unless they see all
     * projects or manage users, see resolveMembershipUserId().
     *
     * @param  int  $userId  The user ID
     * @param  int|null  $projectId  Optional project ID filter
     * @return array The project relations
     *
     * @api
     */
    public function getUserProjectRelation(int $userId, ?int $projectId = null): array
    {
        $userId = $this->resolveMembershipUserId($userId);

        return $this->projectRepository->getUserProjectRelation($userId, $projectId);
    }

    /**
     * Retrieves the ID of a project by its name.
     *
     * @param  array  $allProjects  The array of all projects.
     * @param  string  $projectName  The name of the project to retrieve the ID for.
     * @return mixed The ID of the project if found, or false if not found.
     *
     *  @api
     */
    public function getProjectIdbyName(?array $allProjects, string $projectName)
    {
        if ($allProjects == null) {
            $allProjects = $this->getAll();
        }

        foreach ($allProjects as $project) {
            if (strtolower(trim($project['name'])) == strtolower(trim($projectName))) {
                return $project['id'];
            }
        }

        return false;
    }

    /**
     * Updates the sorting of multiple projects and tickets in Program Timeline.
     *
     * Handles mixed payload from Program Timeline Gantt chart which contains both:
     * - Project IDs prefixed with "pgm-" (e.g., "pgm-123")
     * - Ticket IDs prefixed with "ticket-" (e.g., "ticket-456")
     *
     * @param  array  $params  The array containing IDs as keys and sort positions as values.
     * @return bool Returns true if the sorting update was successful, false otherwise.
     */
    public function updateProjectSorting($params): bool
    {
        $projectUpdates = [];
        $ticketUpdates = [];

        // Separate projects from tickets based on ID prefix
        foreach ($params as $id => $sortPosition) {
            if (str_starts_with($id, 'pgm-')) {
                // Extract numeric project ID
                $projectId = (int) substr($id, 4);
                $projectUpdates[$projectId] = $sortPosition;
            } elseif (str_starts_with($id, 'ticket-')) {
                // Extract numeric ticket ID
                $ticketId = (int) substr($id, 7);
                $ticketUpdates[$ticketId] = $sortPosition;
            } else {
                // Legacy: plain numeric IDs are projects
                $projectUpdates[$id] = $sortPosition;
            }
        }

        // Update projects
        foreach ($projectUpdates as $projectId => $sortPosition) {
            if ($this->projectRepository->patch($projectId, ['sortIndex' => $sortPosition * 100]) === false) {
                return false;
            }
        }

        // Update tickets (milestones) using the Tickets service
        if ($ticketUpdates !== []) {
            $ticketService = app()->make(\Leantime\Domain\Tickets\Services\Tickets::class);
            if (! $ticketService->updateTicketSorting($ticketUpdates)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Edits a project.
     *
     * Every field is saved at once. A field that isn't in $values keeps its stored value; a field
     * sent empty is saved empty. So the web form (which sends every field) can clear a field,
     * and a partial edit (MCP, JSON-RPC, imports) changes only what it sends. The name is the
     * exception: it can be changed, but not emptied.
     *
     * A plain day for start or end (2026-12-31) is that day in the caller's timezone, from its start
     * or up to its end. An ISO 8601 date and time is that moment, in the caller's timezone unless it
     * has an offset. YYYY-MM-DD HH:MM:SS, the format a project is read in, is UTC.
     *
     * @param  mixed  $values  The values to be updated in the project.
     * @param  int  $id  The ID of the project to be edited.
     * @return void
     *
     * @throws ValidationException When name is sent empty, clientId names no client, or start or end is not a real day.
     *
     *  @api
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function editProject($values, $id)
    {
        // Mirrors the attribute in-body: MCP tools and other in-process callers bypass the gate.
        $this->authorize(ProjectsPermissions::EDIT, null, true);

        $values = $this->rejectCyclicParent((int) $id, $values);
        $values = self::detailsAsHtml($values);
        $values = self::projectDatesForDb($values);
        // 0 stays allowed: projects saved without a client before keep saving.
        if (! empty($values['clientId'])) {
            $values['clientId'] = $this->knownClientId($values['clientId']);
        }

        $previousProject = $this->projectRepository->getProject((int) $id);

        // The repository saves a missing field as empty, so fill the fields not sent from the
        // stored project: a rename must not clear the client, budgets, dates, settings or parent.
        if (is_array($previousProject)) {
            $values += array_intersect_key($previousProject, array_flip(self::EDIT_PROJECT_FIELDS));
        }

        // A project that already has no name can still be saved as it was read, such as to move it.
        $nameUnchanged = is_array($previousProject) && ($values['name'] ?? null) === ($previousProject['name'] ?? null);
        if (! $nameUnchanged) {
            $values['name'] = $this->requiredName($values['name'] ?? null);
        }
        $values['type'] ??= 'project';

        $this->projectRepository->editProject($values, $id);

        $this->dispatchArchivedOnTransition(
            (int) $id,
            is_array($previousProject) ? ($previousProject['state'] ?? null) : null,
            $values['state'] ?? null
        );
    }

    /**
     * A sent start and end date as stored: in UTC. A plain day (2026-12-31) is that day in the
     * caller's timezone. A value already in the database format (2026-12-31 08:00:00) is a stored
     * UTC date, as the project settings form and a project read from the API pass it, and stays.
     *
     * @param  array<string, mixed>  $values  Project values that may hold start and end.
     * @return array<string, mixed> The values with those dates in the database format.
     *
     * @throws ValidationException When a date can't be read or isn't a real day.
     */
    private static function projectDatesForDb(array $values): array
    {
        $sent = array_filter(
            array_intersect_key($values, ['start' => true, 'end' => true]),
            static fn (mixed $date): bool => $date !== false && (! is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $date) !== 1),
        );

        return array_replace($values, DateFields::forDb($sent, ['start' => 'start', 'end' => 'end']));
    }

    /**
     * Sent project details as HTML: plain text from JSON-RPC or MCP keeps its line breaks and
     * lists (Str::textToHtml); editor HTML and fields not sent stay as they are.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function detailsAsHtml(array $values): array
    {
        if (isset($values['details']) && is_string($values['details'])) {
            $values['details'] = Str::textToHtml($values['details']);
        }

        return $values;
    }

    /**
     * Fire {@see ProjectArchived} when a write moved a project INTO the closed/archived state (-1)
     * from any other state. Re-saving an already closed project does not fire.
     *
     * @param  int  $projectId  The project that was written.
     * @param  mixed  $previousState  The state before the write.
     * @param  mixed  $newState  The state that was written.
     */
    private function dispatchArchivedOnTransition(int $projectId, mixed $previousState, mixed $newState): void
    {
        $isClosedState = static fn (mixed $state): bool => is_numeric($state) && (int) $state === -1;

        if (! $isClosedState($newState) || $isClosedState($previousState)) {
            return;
        }

        ProjectArchived::dispatch(projectId: $projectId);
    }

    /**
     * Deletes a project and all associated user relations.
     *
     * Managers and above (manager/admin/owner) can delete any project, company-wide
     * (projects.delete is a global, manager+ capability).
     *
     * @param  int  $id  The project ID to delete
     * @return bool True if deleted, false if unauthorized
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::DELETE, global: true)]
    public function deleteProject(int $id): bool
    {
        if (! $this->can(ProjectsPermissions::DELETE)) {
            return false;
        }

        $this->projectRepository->deleteProject($id);
        $this->projectRepository->deleteAllUserRelations($id);

        return true;
    }

    /**
     * Checks if a project has any tickets.
     *
     * @param  int  $id  The project ID
     * @return bool True if the project has tickets
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::VIEW, projectIdParam: 'id')]
    public function hasTickets(int $id): bool
    {
        return $this->projectRepository->hasTickets($id);
    }

    /**
     * Saves a project integration webhook setting.
     *
     * @param  int  $projectId  The project ID
     * @param  string  $key  The setting key suffix (e.g. 'mattermostWebhookURL')
     * @param  mixed  $value  The setting value
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function saveProjectSetting(int $projectId, string $key, mixed $value): void
    {
        $this->settingsRepo->saveSetting('projectsettings.'.$projectId.'.'.$key, $value);
    }

    /**
     * Gets a project integration setting.
     *
     * @param  int  $projectId  The project ID
     * @param  string  $key  The setting key suffix
     * @return mixed The setting value
     */
    #[RequiresPermission(ProjectsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getProjectSetting(int $projectId, string $key): mixed
    {
        return $this->settingsRepo->getSetting('projectsettings.'.$projectId.'.'.$key);
    }

    /**
     * Saves project user assignments and roles.
     *
     * @param  int  $projectId  The project ID
     * @param  array  $assignedUsers  Array of user IDs
     * @param  array  $projectRoles  Array of role data from POST
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function updateProjectUsers(int $projectId, array $assignedUsers, array $projectRoles): void
    {
        $values = [
            'assignedUsers' => $assignedUsers,
            'projectRoles' => $projectRoles,
        ];

        $previousMembers = $this->projectRepository->getUsersAssignedToProject($projectId, true);
        $previousUserIds = is_array($previousMembers)
            ? array_map(static fn (array $member): int => (int) $member['id'], $previousMembers)
            : [];

        $this->projectRepository->editProjectRelations($values, $projectId);

        foreach (array_unique(array_map(intval(...), $assignedUsers)) as $userId) {
            if ($userId > 0 && ! in_array($userId, $previousUserIds, true)) {
                ProjectMemberAdded::dispatch(projectId: $projectId, userId: $userId);
            }
        }
    }

    /**
     * Updates the status and sorting of projects.
     *
     * @param  array  $params  An associative array representing the project status and sorting.
     *                         The key is the status and the value is the serialized project list.
     * @param  null  $handler  Optional parameter for handling the project update process.
     * @return bool Returns true if the update process is successful, false otherwise.
     */
    public function updateProjectStatusAndSorting($params, $handler = null): bool
    {

        // Jquery sortable serializes the array for kanban in format
        // statusKey: item[]=X&item[]=X2...,
        // statusKey2: item[]=X&item[]=X2...,
        // This represents status & kanban sorting
        foreach ($params as $status => $projectList) {
            if (is_numeric($status) && ! empty($projectList)) {
                $projects = explode('&', $projectList);

                foreach ($projects as $key => $projectString) {
                    $id = substr($projectString, 7);

                    // Only a move into the closed column can archive; skip the lookup otherwise.
                    $previousState = (int) $status === -1
                        ? ($this->projectRepository->getProject((int) $id)['state'] ?? null)
                        : null;

                    $this->projectRepository->patch($id, ['sortIndex' => $key * 100, 'state' => $status]);

                    if ((int) $status === -1) {
                        $this->dispatchArchivedOnTransition((int) $id, $previousState, $status);
                    }
                }
            }
        }

        return true;
    }

    /**
     * Authorization gate for managing (sorting/restatusing/patching) a project.
     *
     * The project kanban/timeline management UI (Projects\Controllers\ShowAll) is
     * gated on projects.edit, so the JSON-RPC entry points below must enforce the same.
     * Roles that see all projects (projects.viewAll) manage every project; others must be
     * assigned to it.
     * Not @api: this is an internal authorization helper, reachable by the relocated
     * image controllers, never callable over JSON-RPC.
     *
     * @param  int  $projectId  The project to authorize against
     * @return bool True if the current user may manage the project
     */
    public function userCanManageProject(int $projectId): bool
    {
        if (! $this->can(ProjectsPermissions::EDIT)) {
            return false;
        }

        if (Roles::seesAllProjects(session('userdata.role'))) {
            return true;
        }

        if ($projectId <= 0) {
            return false;
        }

        return $this->isUserAssignedToProject((int) session('userdata.id'), $projectId);
    }

    /**
     * A project's messenger settings hold credentials: reading or changing them needs
     * projects.edit and access to that project, the same as the project settings page.
     *
     * @throws AuthorizationException
     */
    private function assertCanManageIntegrations(int $projectId): void
    {
        if (! $this->userCanManageProject($projectId)) {
            throw new AuthorizationException('You cannot manage this project\'s integrations.');
        }
    }

    /**
     * Authorized JSON-RPC entry point for kanban status + sort of projects.
     *
     * The JSON-RPC endpoint has no controller-level role gate, so this wrapper
     * enforces manager+ and per-project access for every project in the batch
     * (prevents re-statusing/re-sorting projects the caller cannot manage), then
     * delegates to the internal updateProjectStatusAndSorting().
     *
     * @param  array  $params  Associative status => jQuery-sortable-serialized project list
     * @param  string|null  $handler  Optional drag handler id (unused by the update)
     * @return bool True on success (false only if the underlying write fails)
     *
     * @throws AuthorizationException If the caller cannot manage any project in the batch
     *
     * @api
     */
    public function patchProjectStatusAndSorting(array $params, ?string $handler = null): bool
    {
        foreach ($params as $status => $projectList) {
            if (! is_numeric($status) || empty($projectList)) {
                continue;
            }

            foreach (explode('&', $projectList) as $projectString) {
                // jQuery sortable serializes ids as "item[]=ID" (strip the 7-char prefix).
                $projectId = (int) substr($projectString, 7);
                if ($projectId <= 0) {
                    continue;
                }
                if (! $this->userCanManageProject($projectId)) {
                    throw new AuthorizationException('You are not allowed to re-sort one or more of these projects.');
                }
            }
        }

        return $this->updateProjectStatusAndSorting($params, $handler);
    }

    /**
     * Authorized JSON-RPC entry point for Program Timeline (Gantt) re-sorting.
     *
     * Validates manager+ access for every entity in the mixed payload (pgm-/ticket-
     * prefixed and legacy numeric ids) before delegating to updateProjectSorting().
     * Ticket ids are resolved to their project so the same manage-access rule applies.
     *
     * @param  array  $params  Map of (pgm-{id}|ticket-{id}|{id}) => sort position
     * @return bool True on success (false only if the underlying write fails)
     *
     * @throws NotFoundException If a ticket-{id} key references a ticket that does not exist
     * @throws AuthorizationException If the caller cannot manage any item in the payload
     *
     * @api
     */
    public function sortProjects(array $params): bool
    {
        foreach (array_keys($params) as $id) {
            if (str_starts_with((string) $id, 'ticket-')) {
                $ticket = $this->ticketRepository->getTicket((int) substr((string) $id, 7));
                if (! $ticket) {
                    throw new NotFoundException('A task referenced in the sort order could not be found.');
                }
                $projectId = (int) $ticket->projectId;
            } elseif (str_starts_with((string) $id, 'pgm-')) {
                $projectId = (int) substr((string) $id, 4);
            } else {
                $projectId = (int) $id;
            }

            if (! $this->userCanManageProject($projectId)) {
                throw new AuthorizationException('You are not allowed to re-sort one or more of these items.');
            }
        }

        return $this->updateProjectSorting($params);
    }

    /**
     * Authorized JSON-RPC entry point for patching a single project (e.g. Gantt
     * date/sort changes from the Program Timeline).
     *
     * Enforces manager+ access on the target project, strips framework/control
     * fields, then delegates to the internal patch(), which says how dates are read.
     *
     * @param  int  $id  The project id to patch
     * @param  array  $values  Fields to update (e.g. start, end, sortIndex)
     * @return bool True on success (false only if the underlying write fails)
     *
     * @throws AuthorizationException If the caller cannot manage the target project
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function patchProject(int $id, array $values): bool
    {
        if (! $this->userCanManageProject($id)) {
            throw new AuthorizationException('You are not allowed to edit this project.');
        }

        // Drop control fields that may leak in from the request envelope.
        unset($values['id'], $values['act'], $values['request_parts']);

        return $this->patch($id, $values);
    }

    /**
     * Retrieves the projects for a client manager.
     *
     * Callers without projects.viewAll are pinned to their own user id AND their own session
     * client — they can never list another client's projects by passing a foreign clientId.
     * Needs projects.edit, like the project list page that uses it.
     *
     * @param  int  $userId  The ID of the user.
     * @param  int  $clientId  The ID of the client.
     * @param  bool  $showClosedProjects  (optional) Set to false to leave out closed projects.
     * @return array The projects for the client manager.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function getClientManagerProjects(int $userId, int $clientId, bool $showClosedProjects = true): array
    {
        $userId = $this->resolveScopedUserId($userId);

        if (! Roles::seesAllProjects(session('userdata.role'))) {
            $clientId = (int) session('userdata.clientId');
        }

        $clientProjects = $this->projectRepository->getClientProjects($clientId) ?: [];
        $userProjects = $this->projectRepository->getUserProjects($userId) ?: [];

        $allProjects = [];

        foreach ([...$clientProjects, ...$userProjects] as $project) {
            if (isset($allProjects[$project['id']])) {
                continue;
            }

            $projectIsClosed = (int) ($project['state'] ?? 0) === -1;
            if ($projectIsClosed && ! $showClosedProjects) {
                continue;
            }

            $allProjects[$project['id']] = $project;
        }

        return $allProjects;
    }

    /**
     * Gets all the projects for the current user.
     * By default, closed projects are not included.
     *
     * @param  bool  $showClosedProjects  (optional) Set to true to include closed projects.
     * @return array Returns an array of projects.
     *
     * @api
     */
    public function getAll(bool $showClosedProjects = false): array
    {
        $projectStatus = $showClosedProjects ? 'all' : 'open';

        return $this->projectRepository->getUserProjects(
            userId: session('userdata.id'),
            projectStatus: $projectStatus,
            accessStatus: 'all',
            projectTypes: 'project') ?: [];
    }

    /**
     * Finds projects based on a search term.
     *
     * @param  string  $term  The search term (optional)
     * @return array The filtered projects that match the search term
     *
     * @api
     */
    public function findProject(string $term = '')
    {
        $projects = $this->projectRepository->getUserProjects(
            userId: session('userdata.id'),
            accessStatus: 'all',
            projectTypes: 'project');

        $filteredProjects = [];
        foreach ($projects as $key => $project) {

            if (Str::contains($projects[$key]['name'], $term, ignoreCase: true) || $term == '') {
                $projects[$key] = $this->prepareDatesForApiResponse($project);
                $filteredProjects[] = $projects[$key];
            }
        }

        return $filteredProjects;
    }

    /**
     * Polls for new projects for the current user session.
     * Retrieves all projects for the current user and prepares the dates for API response.
     *
     * @return array An array of projects with prepared dates for API response.
     *
     * @api
     */
    public function pollForNewProjects()
    {

        $projects = $this->projectRepository->getUserProjects(userId: session('userdata.id'), accessStatus: 'all');

        foreach ($projects as $key => $project) {
            $projects[$key] = $this->prepareDatesForApiResponse($project);
        }

        return $projects;

    }

    /**
     * Polls for updated projects.
     * Retrieves all the projects the current user has access to and prepares them for API response.
     * Adds the modified timestamp to the project ID for tracking updates.
     *
     *
     * @api
     */
    public function pollForUpdatedProjects(): array
    {
        $projects = $this->projectRepository->getUserProjects(userId: session('userdata.id'), accessStatus: 'all');

        foreach ($projects as $key => $project) {
            $projects[$key] = $this->prepareDatesForApiResponse($project);
            $projects[$key]['id'] = $project['id'].'-'.$project['modified'];

        }

        return $projects;
    }

    /**
     * Returns all users in the system.
     *
     * Thin passthrough so controllers do not have to inject the user repository.
     *
     * @param  bool  $activeOnly  When true only active users are returned.
     * @return array List of users.
     *
     * @api
     */
    #[RequiresPermission(UsersPermissions::VIEW, global: true)]
    public function getAllUsers(bool $activeOnly = false): array
    {
        return $this->userRepo->getAll($activeOnly);
    }

    /**
     * Returns all users flagged as employees.
     *
     * Thin passthrough so controllers do not have to inject the user repository.
     *
     * @return array List of employee users.
     *
     * @api
     */
    #[RequiresPermission(UsersPermissions::VIEW, global: true)]
    public function getEmployees(): array
    {
        return $this->userRepo->getEmployees();
    }

    /**
     * Builds the default value set used to render the new-project form.
     *
     * @param  string  $parent  Optional parent project id pre-fill.
     * @return array Default project value structure.
     *
     * @api
     */
    public function getNewProjectDefaults(string $parent = ''): array
    {
        // The client of the program or strategy it is made in, so the form doesn't start on
        // whichever client is first in the alphabet.
        $parentProject = ctype_digit($parent) ? $this->getProject((int) $parent) : false;
        $isContainer = is_array($parentProject) && in_array($parentProject['type'] ?? '', self::CONTAINER_TYPES, true);
        $clientId = ($isContainer ? (int) ($parentProject['clientId'] ?? 0) : 0) ?: $this->defaultClientId();

        return [
            'id' => '',
            'name' => '',
            'details' => '',
            'clientId' => $clientId > 0 ? (string) $clientId : '',
            'hourBudget' => '',
            'assignedUsers' => [session('userdata.id')],
            'dollarBudget' => '',
            'state' => '',
            'type' => 'project',
            'parent' => $parent,
            'psettings' => '',
            'start' => '',
            'end' => '',
        ];
    }

    /**
     * Notifies assigned project users that a new project was created.
     *
     * Loads the project's assigned users, filters them by their notification
     * preference, builds the localized email body and queues the message.
     *
     * @param  int  $projectId  The newly created project id.
     * @param  string  $projectName  The project name (used in the message body).
     * @param  string  $authorName  The display name of the user who created the project.
     *
     * @internal Not exposed over JSON-RPC (called by the NewProject controller after creation);
     *           a caller must not be able to send forged notification emails.
     */
    public function notifyProjectCreated(int $projectId, string $projectName, string $authorName): void
    {
        $users = $this->getUsersAssignedToProject($projectId);

        $actualLink = BASE_URL.'/projects/showProject/'.$projectId;
        // The message is an HTML email body: user-controlled names must be escaped.
        $message = sprintf(
            $this->language->__('email_notifications.project_created_message'),
            $actualLink,
            $projectId,
            e(strip_tags($projectName)),
            e(strip_tags($authorName))
        );

        $to = [];
        foreach ($users as $user) {
            if ($user['notifications'] != 0) {
                $to[] = $user['username'];
            }
        }

        $this->queueRepo->queueMessageToUsers(
            $to,
            $message,
            $this->language->__('email_notifications.project_created_subject'),
            $projectId
        );
    }

    /**
     * Builds the data needed to render the project hub for a user.
     *
     * Collects the user's open projects, derives the unique client map across
     * all of them and filters the displayed projects by the optionally selected
     * client. Used by both the standard and the HTMX project-hub endpoints.
     *
     * @param  int  $userId  The user whose projects should be loaded.
     * @param  int|null  $clientId  Optional client id to filter the project list.
     * @return array{allProjects: array, clients: array, currentClientName: string, currentClient: int|string}
     *
     * @api
     */
    public function getProjectHubData(int $userId, ?int $clientId = null): array
    {
        $userId = $this->resolveScopedUserId($userId);
        $currentClientName = '';
        $currentClient = $clientId ?? '';

        if (! empty($clientId)) {
            $client = $this->clientRepo->getClient($clientId);
            if (is_array($client) && count($client) > 0) {
                $currentClientName = $client['name'];
            }
        }

        $allProjects = $this->getProjectsAssignedToUser($userId, 'open');
        $clients = [];
        $projectResults = [];
        $i = 0;

        foreach ($allProjects as $project) {
            if (! array_key_exists($project['clientId'], $clients)) {
                $clients[$project['clientId']] = ['name' => $project['clientName'], 'id' => $project['clientId']];
            }

            if (empty($clientId) || $project['clientId'] == $clientId) {
                $projectResults[$i] = $project;
                $i++;
            }
        }

        return [
            'allProjects' => $projectResults,
            'clients' => $clients,
            'currentClientName' => $currentClientName,
            'currentClient' => $currentClient,
        ];
    }

    /**
     * Builds the progress view-model for a single project card.
     *
     * Combines the project's completion progress, assigned team and most recent
     * project comment (used as the "last update" / status) into one structure
     * for the project-card progress bar partial.
     *
     * @param  int  $projectId  The project id to assemble card data for.
     * @return array The project card data including id, progress, team, lastUpdate and status.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getProjectCardData(int $projectId): array
    {
        return $this->buildProjectCardData($projectId);
    }

    /**
     * Maximum number of distinct project ids getProjectsCardData() processes per call.
     */
    public const PROJECT_CARD_BATCH_LIMIT = 100;

    /**
     * Builds the progress view-model for several project cards in one call.
     *
     * Batch form of getProjectCardData() for clients that render a list of project cards
     * (one request and one bootstrap instead of one per project). Each entry has exactly the
     * shape getProjectCardData() returns.
     *
     * Ids are int-cast; non-positive and duplicate ids are dropped, and only the first
     * PROJECT_CARD_BATCH_LIMIT (100) distinct ids are processed — the rest are ignored.
     *
     * Authorization is per project: each id is checked for projects.view (role + membership)
     * on its own. Projects that do not exist or that the caller cannot view are left out of
     * the result instead of failing the whole batch.
     *
     * @param  array<int, mixed>  $projectIds  The project ids to assemble card data for, in display order (JSON ints or numeric strings).
     * @return array<int, array> A list of project card data (id, progress, team, lastUpdate, status), in the order requested.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::VIEW, entityScoped: true)]
    public function getProjectsCardData(array $projectIds): array
    {
        $ids = [];

        foreach ($projectIds as $rawId) {
            if (! is_int($rawId) && ! is_string($rawId) && ! is_float($rawId)) {
                continue;
            }

            $id = (int) $rawId;

            if ($id <= 0 || isset($ids[$id])) {
                continue;
            }

            $ids[$id] = $id;

            if (count($ids) >= self::PROJECT_CARD_BATCH_LIMIT) {
                break;
            }
        }

        if ($ids === []) {
            return [];
        }

        $existing = array_flip($this->projectRepository->getExistingProjectIds(array_values($ids)));

        $cards = [];

        foreach ($ids as $id) {
            if (! isset($existing[$id]) || ! $this->can(ProjectsPermissions::VIEW, $id)) {
                continue;
            }

            $cards[] = $this->buildProjectCardData($id);
        }

        return $cards;
    }

    /**
     * Assembles one project card (progress, team, latest status update). Callers authorize first.
     *
     * @return array The project card data including id, progress, team, lastUpdate and status.
     */
    private function buildProjectCardData(int $projectId): array
    {
        $project = ['id' => $projectId];

        $project['progress'] = $this->getProjectProgress($projectId);
        $project['team'] = $this->getUsersAssignedToProject($projectId);

        // Decisions and summaries show in the feed but don't set the project's status.
        $lastUpdate = CommentKind::latestStatusUpdate($this->commentRepo->getComments('project', $projectId) ?: []);

        if ($lastUpdate !== null) {
            $project['lastUpdate'] = $lastUpdate;
            $project['status'] = $lastUpdate['status'];
        } else {
            $project['lastUpdate'] = false;
            $project['status'] = '';
        }

        return $project;
    }

    /**
     * Persists the Mattermost webhook for a project.
     *
     * @param  int  $projectId  The project id.
     * @param  string  $webhookUrl  The raw webhook URL from the request.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function saveMattermostWebhook(int $projectId, string $webhookUrl): void
    {
        $this->assertCanManageIntegrations($projectId);

        $this->saveProjectSetting($projectId, 'mattermostWebhookURL', strip_tags($webhookUrl));
    }

    /**
     * Persists the Slack webhook for a project.
     *
     * @param  int  $projectId  The project id.
     * @param  string  $webhookUrl  The raw webhook URL from the request.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function saveSlackWebhook(int $projectId, string $webhookUrl): void
    {
        $this->assertCanManageIntegrations($projectId);

        $this->saveProjectSetting($projectId, 'slackWebhookURL', strip_tags($webhookUrl));
    }

    /**
     * Validates and persists the Zulip webhook configuration for a project.
     *
     * All five fields are required. When every field is empty, the stored hook is
     * removed, which switches the integration off. The sanitized hook is returned so
     * the caller can re-render the form with the submitted values.
     *
     * @param  int  $projectId  The project id.
     * @param  array  $hookData  Raw hook fields (zulipURL, zulipEmail, zulipBotKey, zulipStream, zulipTopic).
     * @return array{hook: array, saved: bool, removed: bool} The sanitized hook, whether it was persisted, and whether the integration was switched off.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function saveZulipWebhook(int $projectId, array $hookData): array
    {
        $this->assertCanManageIntegrations($projectId);

        $zulipHook = [
            'zulipURL' => strip_tags($hookData['zulipURL'] ?? ''),
            'zulipEmail' => strip_tags($hookData['zulipEmail'] ?? ''),
            'zulipBotKey' => strip_tags($hookData['zulipBotKey'] ?? ''),
            'zulipStream' => strip_tags($hookData['zulipStream'] ?? ''),
            'zulipTopic' => strip_tags($hookData['zulipTopic'] ?? ''),
        ];

        // Decide "cleared" from the raw input: a field that sanitizes to empty was still filled in.
        if ($this->allFieldsEmpty($hookData, array_keys($zulipHook))) {
            $this->settingsRepo->deleteSetting('projectsettings.'.$projectId.'.zulipHook');

            return ['hook' => $zulipHook, 'saved' => true, 'removed' => true];
        }

        $saved = false;

        if (
            $zulipHook['zulipURL'] != '' &&
            $zulipHook['zulipEmail'] != '' &&
            $zulipHook['zulipBotKey'] != '' &&
            $zulipHook['zulipStream'] != '' &&
            $zulipHook['zulipTopic'] != ''
        ) {
            $this->saveProjectSetting($projectId, 'zulipHook', serialize($zulipHook));
            $saved = true;
        }

        return ['hook' => $zulipHook, 'saved' => $saved, 'removed' => false];
    }

    /**
     * Validates and persists the Telegram bot configuration for a project.
     *
     * Requires a bot token. When every field is empty, the stored hook is removed,
     * which switches the integration off. If no chat id is supplied, calls Telegram's getUpdates
     * API to auto-detect the most recent chat that has messaged the bot. If a chat
     * id is supplied directly (group/topic mode), it is used as-is and no API call
     * is made.
     *
     * @param  int  $projectId  The project id.
     * @param  array  $hookData  Raw hook fields (telegramBotToken, telegramChatId, telegramTopicId).
     * @return array{hook: array, saved: bool, removed: bool, error: string|null}
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function saveTelegramWebhook(int $projectId, array $hookData): array
    {
        $this->assertCanManageIntegrations($projectId);

        $rawTopicId = trim(strip_tags($hookData['telegramTopicId'] ?? ''));
        $telegramTopicId = (is_numeric($rawTopicId) && (int) $rawTopicId > 0) ? (string) (int) $rawTopicId : '';

        $telegramHook = [
            'telegramBotToken' => trim(strip_tags($hookData['telegramBotToken'] ?? '')),
            'telegramChatId' => trim(strip_tags($hookData['telegramChatId'] ?? '')),
            'telegramTopicId' => $telegramTopicId,
        ];

        // Decide "cleared" from the raw input: an invalid topic id normalizes to '' but was still filled in.
        if ($this->allFieldsEmpty($hookData, array_keys($telegramHook))) {
            $this->settingsRepo->deleteSetting('projectsettings.'.$projectId.'.telegramHook');

            return ['hook' => $telegramHook, 'saved' => true, 'removed' => true, 'error' => null];
        }

        if ($telegramHook['telegramBotToken'] === '') {
            return ['hook' => $telegramHook, 'saved' => false, 'removed' => false, 'error' => 'missing_token'];
        }

        if ($telegramHook['telegramChatId'] === '') {
            $detected = $this->detectTelegramChatId($telegramHook['telegramBotToken']);

            if ($detected === null) {
                return ['hook' => $telegramHook, 'saved' => false, 'removed' => false, 'error' => 'chat_not_found'];
            }

            $telegramHook['telegramChatId'] = $detected['chatId'];
            if ($telegramHook['telegramTopicId'] === '' && ! empty($detected['topicId'])) {
                $telegramHook['telegramTopicId'] = (string) $detected['topicId'];
            }
        }

        $this->saveProjectSetting($projectId, 'telegramHook', serialize($telegramHook));

        return ['hook' => $telegramHook, 'saved' => true, 'removed' => false, 'error' => null];
    }

    /**
     * True when every listed field of the submitted form is missing or blank, before any sanitizing.
     */
    private function allFieldsEmpty(array $hookData, array $keys): bool
    {
        foreach ($keys as $key) {
            if (trim((string) ($hookData[$key] ?? '')) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Calls Telegram's getUpdates API and returns the detected chat id and topic id (if present)
     * of the most recent message sent to the bot, or null if none is found / the call fails.
     *
     * Internal helper for saveTelegramWebhook(), which carries the permission gate. Kept private
     * so it stays off the JSON-RPC surface: it makes the server issue an outbound request with a
     * caller-supplied token, which is not something to expose as an @api method.
     */
    private function detectTelegramChatId(string $botToken): ?array
    {
        try {
            $response = $this->httpClient->get(
                "https://api.telegram.org/bot{$botToken}/getUpdates",
                [
                    'allow_redirects' => OutboundUrlGuard::redirectOptions(),
                    'connect_timeout' => 5,
                    'timeout' => 10,
                    'query' => ['limit' => 100],
                ]
            );

            $body = json_decode((string) $response->getBody(), true);
            $result = is_array($body) ? ($body['result'] ?? []) : [];

            if (is_array($result)) {
                foreach (array_reverse($result) as $update) {
                    if (is_array($update) && isset($update['message']['chat']['id'])) {
                        $chatId = $update['message']['chat']['id'];
                        $topicId = $update['message']['message_thread_id'] ?? null;

                        return [
                            'chatId' => (string) $chatId,
                            'topicId' => $topicId !== null ? (string) $topicId : null,
                        ];
                    }
                }
            }

            return null;
        } catch (\Throwable $e) {
            Log::warning('Telegram getUpdates failed', ['exception' => get_class($e)]);

            return null;
        }
    }

    /**
     * Persists the (up to three) Discord webhooks for a project.
     *
     * @param  int  $projectId  The project id.
     * @param  array  $postData  The raw request data containing discordWebhookURL1..3.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function saveDiscordWebhooks(int $projectId, array $postData): void
    {
        $this->assertCanManageIntegrations($projectId);

        for ($i = 1; $i <= 3; $i++) {
            $webhook = trim(strip_tags($postData['discordWebhookURL'.$i] ?? ''));
            $this->saveProjectSetting($projectId, 'discordWebhookURL'.$i, $webhook);
        }
    }

    /**
     * Loads and de-serializes the integration webhook settings for a project.
     *
     * Returns the Mattermost and Slack URLs, the three Discord URLs and the
     * (safely unserialized) Zulip hook configuration ready for the template.
     * Needs the same rights as saving them (projects.edit), since the values are credentials.
     *
     * @param  int  $projectId  The project id.
     * @return array The integration settings keyed by template variable name.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function getProjectIntegrationSettings(int $projectId): array
    {
        $this->assertCanManageIntegrations($projectId);

        $settings = [
            'mattermostWebhookURL' => $this->getProjectSetting($projectId, 'mattermostWebhookURL'),
            'slackWebhookURL' => $this->getProjectSetting($projectId, 'slackWebhookURL'),
        ];

        for ($i = 1; $i <= 3; $i++) {
            $settings['discordWebhookURL'.$i] = $this->getProjectSetting($projectId, 'discordWebhookURL'.$i);
        }

        $zulipWebhook = $this->getProjectSetting($projectId, 'zulipHook');
        if ($zulipWebhook == '') {
            $settings['zulipHook'] = [
                'zulipURL' => '',
                'zulipEmail' => '',
                'zulipBotKey' => '',
                'zulipStream' => '',
                'zulipTopic' => '',
            ];
        } else {
            $settings['zulipHook'] = safe_unserialize($zulipWebhook, []);
        }

        $telegramHook = $this->getProjectSetting($projectId, 'telegramHook');
        if ($telegramHook == '') {
            $settings['telegramHook'] = [
                'telegramBotToken' => '',
                'telegramChatId' => '',
                'telegramTopicId' => '',
            ];
        } else {
            $settings['telegramHook'] = safe_unserialize($telegramHook, []);
        }

        return $settings;
    }

    /**
     * Edits a project and notifies its users about the update.
     *
     * Persists the project changes via editProject and then assembles and
     * dispatches the "project updated" notification to the project's users.
     *
     * @param  array  $values  The project values to persist.
     * @param  int  $projectId  The project id being edited.
     * @param  array  $project  The current project entity (used in the notification).
     * @param  string  $currentUrl  The current request URL (used as notification CTA target).
     * @param  int  $authorId  The id of the user performing the edit.
     * @param  string  $authorName  The display name of the user performing the edit.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function editProjectAndNotify(
        array $values,
        int $projectId,
        array $project,
        string $currentUrl,
        int $authorId,
        string $authorName
    ): void {
        $this->editProject($values, $projectId);

        $subject = sprintf($this->language->__('email_notifications.project_update_subject'), $projectId, $values['name']);
        $message = sprintf(
            $this->language->__('email_notifications.project_update_message'),
            $authorName,
            strip_tags($values['name'])
        );

        $notification = app()->make(Notification::class);
        $notification->url = [
            'url' => $currentUrl,
            'text' => $this->language->__('email_notifications.project_update_cta'),
        ];
        // The project as saved, so a rename is told with its new name.
        $notification->entity = array_merge($project, $values, ['id' => $projectId]);
        $notification->module = 'projects';
        $notification->action = 'updated';
        $notification->projectId = session('currentProject');
        $notification->subject = $subject;
        $notification->authorId = $authorId;
        $notification->message = $message;

        $this->notifyProjectUsers($notification);
    }

    /**
     * Prepares date values in a project for API response.
     *
     * The method takes a project array and converts the 'modified', 'start',
     * and 'end' date values into ISO 8601 Zulu string format. If a date value
     * is not a valid string, it sets it to null.
     *
     * @param  array  $project  The project array to be modified.
     * @return array The modified project array with formatted date values.
     *
     * @internal
     */
    private function prepareDatesForApiResponse(array $project)
    {

        if (dtHelper()->isValidDateString($project['modified'])) {
            $project['modified'] = dtHelper()->parseDbDateTime($project['modified'])->toIso8601ZuluString();
        } else {
            $project['modified'] = null;
        }

        if (dtHelper()->isValidDateString($project['start'])) {
            $project['start'] = dtHelper()->parseDbDateTime($project['start'])->toIso8601ZuluString();
        } else {
            $project['start'] = null;
        }

        if (dtHelper()->isValidDateString($project['end'])) {
            $project['end'] = dtHelper()->parseDbDateTime($project['end'])->toIso8601ZuluString();
        } else {
            $project['end'] = null;
        }

        return $project;

    }
}
