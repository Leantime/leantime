<?php

namespace Leantime\Domain\Notifications\Services;

use Illuminate\Support\Facades\Log;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Http\TrustedAppUrl;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Mailer as MailerCore;
use Leantime\Core\Support\NameSanitizer;
use Leantime\Core\Support\UserLocales;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Domain\Projects\Repositories\Projects as ProjectRepository;
use Leantime\Domain\Queue\Repositories\Queue as QueueRepository;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Tickets\Events\TicketAssigned;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Users\Repositories\Users as UserRepository;

/**
 * "Assigned to you": tells the new assignee of a to-do, and nobody else.
 *
 * Fired from {@see TicketAssigned}, which Tickets dispatches on creation with an
 * assignee and whenever the assignee changes to a different user, from the web
 * and the mobile app alike. The first notification about the recipient rather
 * than the project: it goes to one person, so it skips the project fan-out
 * (relevance level, category switch, mute) that Projects::notifyProjectUsers
 * applies. Being assigned is a direct action, like an @mention.
 *
 * Channels and the switches they honour:
 *   - inbox (zp_notifications, type 'assigned'): always
 *   - email, through the digest queue: "Receive email notifications"
 *   - mobile push: the per-user push switch (usersettings.{id}.pushNotifications)
 *
 * Nothing is sent when someone assigns a to-do to themselves, when the assignee
 * is deactivated or has no access to the to-do's project (skipping the
 * preference filters never skips authorization), or when the to-do can't be
 * read back.
 *
 * The due date in the push is formatted for the assignee: their timezone,
 * date format and language, not the acting user's. A calendar-only due date
 * (stored as midnight, see Tickets::prepareTicketDates) is never shifted.
 */
class AssignmentNotifier
{
    public const TYPE = 'assigned';

    public function __construct(
        private TicketRepository $ticketRepository,
        private UserRepository $userRepository,
        private ProjectRepository $projectRepository,
        private Notifications $notificationService,
        private QueueRepository $queueRepository,
        private SettingRepository $settingsRepository,
        private LanguageCore $language,
        private Push $push,
        private TrustedAppUrl $trustedAppUrl,
        private Environment $config,
        private PermissionService $permissions,
        private ?UserLocales $locales = null,
    ) {}

    public function notify(TicketAssigned $event): void
    {
        if ($event->assignedToSelf) {
            return;
        }

        $ticket = $this->ticketRepository->getTicket($event->ticketId);
        if ($ticket === false) {
            return;
        }

        $assignee = $this->userRepository->getUser($event->assigneeId);
        if ($assignee === false || strtolower((string) ($assignee['status'] ?? '')) !== 'a') {
            return;
        }

        // The assignee must be able to see the to-do: an assignment can name anyone, and the
        // headline and due date must not leak to someone outside the project, or to a member
        // whose role in it can't view to-dos.
        $projectId = (int) ($ticket->projectId ?: ($event->projectId ?? 0));
        if ($projectId <= 0 || ! $this->projectRepository->isUserAssignedToProject($event->assigneeId, $projectId)) {
            return;
        }
        if (! $this->canViewTodos($assignee, $event->assigneeId, $projectId)) {
            return;
        }

        $actorId = (int) session('userdata.id');
        $actorName = $this->actorName($actorId);
        $headline = trim(strip_tags((string) $ticket->headline));

        // The link is emailed and pushed: point it at the trusted app URL, not the request host.
        $url = $this->trustedAppUrl->rebase(BASE_URL.'/dashboard/home#/tickets/showTicket/'.$event->ticketId);

        $message = sprintf($this->language->__('text.x_assigned_you'), $actorName, $headline);

        // Inbox, always.
        $this->notificationService->addNotifications([[
            'userId' => $event->assigneeId,
            'read' => '0',
            'type' => self::TYPE,
            'module' => 'tickets',
            'moduleId' => $event->ticketId,
            'message' => $message,
            'datetime' => dtHelper()->dbNow()->formatDateTimeForDb(), // UTC; date() is the user's tz here (#3201)
            'url' => $url,
            'authorId' => $actorId,
        ]]);

        // Email, through the same digest queue as project notifications, when the assignee kept email on.
        if ((int) ($assignee['notifications'] ?? 0) !== 0) {
            $emailUrl = MailerCore::notificationEmailUrl($url, 'tickets');
            $this->queueRepository->queueMessageToUsers(
                [$event->assigneeId],
                $message.' <a href="'.$emailUrl.'">'.$this->language->__('text.click_here').'</a>',
                sprintf($this->language->__('email_notifications.assigned_subject'), $headline),
                $projectId,
                'tickets',
                $event->ticketId,
                // The digest's wording: the same lines the push shows.
                [
                    'group' => 'tickets:'.$event->ticketId,
                    'title' => $headline,
                    'line' => sprintf($this->language->__('notification.push_assigned_body'), $actorName),
                    'detail' => $this->dueText($ticket->dateToFinish, $event->assigneeId),
                    'url' => $emailUrl,
                    'actor' => $actorName,
                    'actorId' => $actorId,
                ]
            );
        }

        // Push, when the assignee kept push on. A push outage never breaks the inbox or email above.
        if (! $this->pushEnabled($event->assigneeId)) {
            return;
        }

        try {
            $body = sprintf($this->language->__('notification.push_assigned_body'), $actorName);
            $due = $this->dueText($ticket->dateToFinish, $event->assigneeId);
            if ($due !== '') {
                $body .= ' · '.$due;
            }

            $this->push->send([$event->assigneeId], $headline !== '' ? $headline : 'Leantime', $body, [
                'module' => 'tickets',
                'moduleId' => (string) $event->ticketId,
                'projectId' => (string) $projectId,
                'type' => self::TYPE,
                'threadId' => 'ticket-'.$event->ticketId,
                'url' => $url,
                // Directly for one person: arrives with sound and ranks first in a summary.
                'tier' => Push::TIER_DIRECT,
                'category' => Push::CATEGORY_TASK,
            ]);
            // The project notification about this same write ("added / updated this task")
            // then skips the assignee's phone: this push already says it.
            Push::markAssigned($event->assigneeId, $event->ticketId);
        } catch (\Throwable $e) {
            Log::warning('Assignment push failed: '.$e->getMessage());
        }
    }

    /**
     * Whether the assignee's effective role in the project holds tickets.view. Resolved for
     * the ASSIGNEE, not the session user: PermissionService::currentUserCan() and
     * RoleResolver answer for whoever is logged in (the assigner), and Projects::getProjectRole()
     * pins a non-admin caller to their own id. Same resolution as RoleResolver::effectiveRoleForProject():
     * manager and above keep their global role; otherwise an explicit, assignable project role
     * wins and anything else inherits the global role.
     *
     * @param  array<string, mixed>  $assignee  zp_user row
     */
    private function canViewTodos(array $assignee, int $userId, int $projectId): bool
    {
        $globalRole = Roles::getRoleString((int) ($assignee['role'] ?? 0));
        if ($globalRole === false) {
            return false;
        }

        $role = $globalRole;
        if (! Roles::isAtLeast($globalRole, Roles::$manager)) {
            $projectRole = (string) ($this->projectRepository->getUserProjectRelation($userId, $projectId)[0]['projectRole'] ?? '');
            if (ctype_digit($projectRole) && isset(Roles::getProjectAssignableRoles()[(int) $projectRole])) {
                $role = Roles::getProjectAssignableRoles()[(int) $projectRole];
            } elseif ($projectRole !== '' && in_array($projectRole, Roles::getRoles(), true)) {
                $role = $projectRole;
            }
        }

        return $this->permissions->roleHasPermission($role, TicketsPermissions::VIEW);
    }

    private function actorName(int $actorId): string
    {
        $actor = $actorId > 0 ? $this->userRepository->getUser($actorId) : false;
        $name = $actor === false ? '' : NameSanitizer::clean($actor['firstname'] ?? '');

        return $name !== '' ? $name : $this->language->__('label.someone');
    }

    /**
     * The per-user push switch: on unless stored as '0'. Reads the setting the
     * "separate push on/off" change introduces; nothing is stored until a user
     * switches push off, so this is on for everyone until then.
     */
    private function pushEnabled(int $userId): bool
    {
        $stored = $this->settingsRepository->getSetting('usersettings.'.$userId.'.pushNotifications');

        return $stored === false || $stored === null || $stored === '' || (string) $stored === '1';
    }

    /**
     * "Due <date>" for the assignee, or '' when there is no due date.
     *
     * Exactly what the web shows the assignee (Format::date → formatDateForUser): the stored UTC
     * value in the assignee's timezone, language and date format. A midnight value is not treated
     * as a calendar-only date, because a timed deadline can land on UTC midnight too (17:00 in Los
     * Angeles) and the web makes no such distinction either.
     */
    private function dueText(mixed $dateToFinish, int $assigneeId): string
    {
        if (! is_string($dateToFinish) || $dateToFinish === '' || str_starts_with($dateToFinish, '0000-00-00')) {
            return '';
        }

        try {
            $formatted = dtHelper()->parseDbDateTime($dateToFinish)->formatDateForUser($this->locales()->forUser($assigneeId));
        } catch (\Throwable) {
            return '';
        }

        return sprintf($this->language->__('notification.push_due'), $formatted);
    }

    /** The assignee's date settings, not the signed-in assigner's. */
    private function locales(): UserLocales
    {
        return $this->locales ??= new UserLocales($this->settingsRepository, $this->config);
    }
}
