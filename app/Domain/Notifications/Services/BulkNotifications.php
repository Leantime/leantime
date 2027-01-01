<?php

namespace Leantime\Domain\Notifications\Services;

use Illuminate\Support\Facades\Log;
use Leantime\Core\Language as LanguageCore;
use Leantime\Domain\Notifications\Models\Notification;
use Leantime\Domain\Notifications\Services\Notifications as NotificationService;
use Leantime\Domain\Projects\Repositories\Projects as ProjectRepository;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Tickets\Events\TicketAssigned;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;

/**
 * Holds to-do notifications during a bulk write, such as an import, and sends one summary
 * per project afterwards.
 *
 * Without this, every saved row notifies the whole team (inbox, email, push, webhooks) and
 * its assignee: 1,000 imported rows in a 20-person project queue about 19,000 emails.
 *
 * While held, Projects::notifyProjectUsers() records to-do notifications here instead of
 * sending them, and NotifyAssignee holds back "assigned to you". When the outermost hold()
 * ends, each project that got open to-dos or milestones gets one notification. Items in a
 * done status (Done, Archived) are counted in it but don't cause one: a file of finished work
 * isn't news. Every other status counts as open, "Don't report" included.
 *
 * The summary goes through the normal project notification path, so everyone's preferences
 * apply (mute, categories, the email switch, the push switch). The assignees, creators and
 * collaborators of the open items count as involved in it, so it reaches people who follow
 * only their own work, on every channel they kept on. Assignee and creator are read as saved
 * once the batch is done, so someone a later row unassigned isn't told. Collaborators keep the filter bypass a
 * per-row notification gives them.
 *
 * Only to-do (module 'tickets') notifications are held; others are sent as usual.
 *
 * People mentioned in the items count as involved in the summary, and each gets one "mentioned
 * you" notice for the batch (Notifications::notifyBatchMention()) instead of one per item.
 *
 * People the batch assigned open to-dos to get one notice too, instead of "assigned to you" per
 * to-do: "Ada added you to 12 imported to-dos in Website Redesign" (AssignmentNotifier::
 * notifyBatch()). It reaches people who can open the project without being on its team, whom
 * the summary doesn't, and tells them to ask for a place on it.
 *
 * Used by the import, and by the MCP bulkAddTasks tool when an assistant adds a batch of to-dos.
 * Nothing else holds notifications: edits in the app, bulk edits and single changes send theirs
 * as before.
 */
class BulkNotifications
{
    /** An import of a file: "Ada imported 24 open to-dos into Website Redesign". */
    public const IMPORTED = 'imported';

    /** A batch an assistant added (MCP bulkAddTasks): "Ada added 20 open to-dos to Website Redesign". */
    public const ADDED = 'added';

    /** How many hold() calls are running; nested holds send once, at the end of the outermost. */
    private static int $depth = 0;

    /** What the outermost hold is for (IMPORTED or ADDED), for the summary's wording. */
    private static string $reason = self::IMPORTED;

    /**
     * Tells this batch's summaries apart from an earlier batch's with the same wording, so the
     * push for each gets through (Push::sendFromNotification() skips a repeat it just sent).
     */
    private static string $batchId = '';

    /**
     * What was saved while held, per item. An item counts once, in the project it was last
     * saved into: two rows that move one item to different projects don't count it in both.
     *
     * @var array<int, array{projectId: int, status: mixed, type: string, collaborators: array<int, int>, mentioned: array<int, int>}>
     */
    private static array $items = [];

    /** @var array<int, int> To-dos imported without a value the person skipped ("Skip for now"): item id => project id. */
    private static array $unfinished = [];

    /**
     * Who the batch assigned each item to (item id => person), from TicketAssigned. Checked
     * against the item as saved when the batch ends: a later row can reassign or unassign it.
     *
     * @var array<int, int>
     */
    private static array $assigned = [];

    /**
     * The services are only needed to send a summary, so they are resolved then: holding
     * notifications around an import that sends none needs no project, ticket or language
     * services (or a database). Tests pass stubs.
     */
    public function __construct(
        private ?ProjectService $projectService = null,
        private ?TicketRepository $ticketRepository = null,
        private ?LanguageCore $language = null,
        private ?ProjectRepository $projectRepository = null,
        private ?NotificationService $notificationService = null,
        private ?AssignmentNotifier $assignmentNotifier = null,
    ) {}

    /**
     * Runs $work with to-do notifications held, then sends the summaries.
     *
     * The summaries are sent even when $work throws, for the rows saved before it did.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @param  string  $reason  What the batch is (IMPORTED or ADDED); the outermost hold's words the summary.
     * @return T What $work returned.
     */
    public function hold(callable $work, string $reason = self::IMPORTED): mixed
    {
        if (self::$depth === 0) {
            self::$reason = $reason === self::ADDED ? self::ADDED : self::IMPORTED;
            self::$batchId = bin2hex(random_bytes(8));
        }
        self::$depth++;

        try {
            return $work();
        } finally {
            self::$depth--;

            if (self::$depth === 0) {
                $this->sendSummaries();
            }
        }
    }

    /**
     * Whether to-do notifications are being held.
     */
    public static function isHolding(): bool
    {
        return self::$depth > 0;
    }

    /**
     * Notes a to-do imported without a value the person skipped on the check step, so its
     * project's summary says how many still need finishing. Each item counts once, in the
     * project its last row saved it into; project 0 (a later row gave the value) clears it.
     */
    public static function recordUnfinished(int $itemId, int $projectId): void
    {
        if (! self::isHolding() || $itemId <= 0) {
            return;
        }
        if ($projectId > 0) {
            self::$unfinished[$itemId] = $projectId;
        } else {
            unset(self::$unfinished[$itemId]);
        }
    }

    /**
     * Records a to-do notification instead of sending it.
     *
     * @return bool True when it was recorded (don't send it), false when nothing is held, it
     *              isn't a to-do notification, or it names no item or project (send it as usual).
     */
    public static function record(Notification $notification): bool
    {
        if (! self::isHolding() || $notification->module !== 'tickets') {
            return false;
        }

        // The entity is an array or an object (a ticket model): its public values either way.
        $entity = match (true) {
            is_object($notification->entity) && method_exists($notification->entity, 'toArray') => (array) $notification->entity->toArray(),
            is_object($notification->entity) => get_object_vars($notification->entity),
            default => (array) $notification->entity,
        };
        $itemId = (int) ($entity['id'] ?? 0);
        $projectId = (int) $notification->projectId;

        // Without an item id or project there is nothing to summarise: it is sent as usual
        // rather than lost.
        if ($itemId <= 0 || $projectId <= 0) {
            return false;
        }

        $known = self::$items[$itemId] ?? null;
        // Moved to another project by a later row: what was known in the old project (status ids,
        // collaborators, mentions) says nothing here, and its people may not see this project.
        $sameProject = $known !== null && $known['projectId'] === $projectId;
        $knownStatus = $sameProject ? $known['status'] : null;
        $knownPeople = $sameProject ? $known : [];
        $collaborators = self::ids(is_array($entity['collaborators'] ?? null) ? $entity['collaborators'] : []);
        self::$items[$itemId] = [
            'projectId' => $projectId,
            // An update that leaves the status out keeps the last one known.
            'status' => array_key_exists('status', $entity) ? $entity['status'] : $knownStatus,
            'type' => strtolower((string) ($entity['type'] ?? $known['type'] ?? '')),
            // Assignee and creator aren't kept: a later row can change or clear them, so the
            // summary reads them as saved.
            'collaborators' => array_values(array_unique(array_merge($knownPeople['collaborators'] ?? [], $collaborators))),
            // People mentioned in the description: the summary reaches them, and each gets one
            // "mentioned you" notice for the batch instead of one per item.
            'mentioned' => array_values(array_unique(array_merge($knownPeople['mentioned'] ?? [], ProjectService::mentionedUserIds($notification)))),
        ];

        return true;
    }

    /**
     * Holds back "assigned to you" for an item saved in the batch, and notes who it went to:
     * when the batch ends, each person gets one notice for the items still assigned to them as
     * saved (a later row can reassign or unassign an item, or move it to another project).
     *
     * @return bool True when it is held (don't send it), false when nothing is held.
     */
    public static function recordAssignment(TicketAssigned $event): bool
    {
        if (! self::isHolding()) {
            return false;
        }

        if ($event->assignedToSelf) {
            unset(self::$assigned[$event->ticketId]);
        } elseif ($event->ticketId > 0 && $event->assigneeId > 0) {
            self::$assigned[$event->ticketId] = $event->assigneeId;
        }

        return true;
    }

    /**
     * Sends one summary per project that got open items, and clears what was recorded.
     */
    private function sendSummaries(): void
    {
        $items = self::$items;
        $assigned = self::$assigned;
        self::$items = [];
        $unfinished = array_count_values(self::$unfinished);
        self::$unfinished = [];
        self::$assigned = [];

        if ($items === []) {
            return;
        }

        $this->projectService ??= app()->make(ProjectService::class);
        $this->projectRepository ??= app()->make(ProjectRepository::class);
        $this->ticketRepository ??= app()->make(TicketRepository::class);
        $this->language ??= app()->make(LanguageCore::class);
        $this->notificationService ??= app()->make(NotificationService::class);
        $this->assignmentNotifier ??= app()->make(AssignmentNotifier::class);

        $byProject = [];
        foreach ($items as $itemId => $item) {
            $byProject[$item['projectId']][$itemId] = $item;
        }

        foreach ($byProject as $projectId => $projectItems) {
            try {
                $this->sendSummary($projectId, $projectItems, $assigned, $unfinished[$projectId] ?? 0);
            } catch (\Throwable $e) {
                // The rows are saved; a failed summary must not turn the import into an error.
                Log::error('Import summary notification failed for project #'.$projectId.' ('.get_class($e).')');
            }
        }
    }

    /**
     * Sends the summary for one project, unless every item is in a done status.
     *
     * @param  array<int, array{projectId: int, status: mixed, type: string, collaborators: array<int, int>, mentioned: array<int, int>}>  $projectItems
     * @param  array<int, int>  $assigned  Who the batch assigned items to, by item id.
     * @param  int  $unfinished  Of them, the to-dos imported without a value the person skipped.
     */
    private function sendSummary(int $projectId, array $projectItems, array $assigned = [], int $unfinished = 0): void
    {
        // Done means a DONE status type (Done, Archived). Everything else is open, as in the
        // "not done" to-do filter: "Don't report" statuses too.
        $doneStatuses = [];
        foreach ($this->ticketRepository->getStateLabels($projectId) as $statusId => $label) {
            if (strtoupper((string) ($label['statusType'] ?? '')) === 'DONE') {
                $doneStatuses[] = (string) $statusId;
            }
        }

        $closed = 0;
        $openItems = [];
        foreach ($projectItems as $itemId => $item) {
            // An unknown status (an update that didn't change it) counts as open, so nobody
            // misses an item they still have to work on.
            $isOpen = $item['status'] === null || ! in_array((string) $item['status'], $doneStatuses, true);
            $isOpen ? $openItems[$itemId] = $item : $closed++;
        }

        // Names without markup: the email puts the message into its HTML as it is, while push,
        // chat and webhooks show it as plain text (so the names aren't HTML-escaped either).
        $actor = strip_tags((string) session('userdata.name'));
        $projectName = strip_tags((string) $this->projectService->getProjectName($projectId));

        // Only mentioned people who can open the project hear about the batch: the notice and
        // the summary name the project and count its to-dos.
        $mentioned = array_merge(...array_map(fn (array $item) => $item['mentioned'], array_values($projectItems)));
        $canOpen = $mentioned === [] ? [] : $this->projectService->withProjectAccess($mentioned, $projectId);
        foreach ($projectItems as $itemId => $item) {
            $projectItems[$itemId]['mentioned'] = array_values(array_intersect($item['mentioned'], $canOpen));
        }
        $openItems = array_intersect_key($projectItems, $openItems);

        // A mention is personal: each person mentioned gets one notice for the batch, even when
        // every item that mentions them is done.
        $this->sendMentionNotices($projectId, $projectItems, $actor, $projectName);

        $open = count($openItems);
        if ($open === 0) {
            return;
        }

        // Assigned is personal, like a mention: one notice per person for the open items the
        // batch assigned to them and that are still theirs as saved.
        $this->sendAssignmentNotices($projectId, $openItems, $assigned, $projectName);

        // Assignee and creator of the open items as saved, in one go: the rows may have changed
        // them more than once, and an update's row has no creator.
        $storedPeople = $this->projectRepository->getTicketsPeopleIds(array_keys($openItems));

        $involved = [];
        $collaborators = [];
        foreach ($openItems as $itemId => $item) {
            array_push($involved, ...($storedPeople[$itemId] ?? []), ...$item['collaborators']);
            array_push($collaborators, ...$item['collaborators']);
            // Mentioned people pass every filter, as a mention does on a single item.
            array_push($involved, ...$item['mentioned']);
            array_push($collaborators, ...$item['mentioned']);
        }

        // One item reads "1 open to-do", more "3 open to-dos".
        // The open items it counts say what they are: "3 open milestones" even when a done to-do
        // came in with them (the closed note counts that one).
        $allMilestones = count(array_filter($openItems, fn (array $item): bool => $item['type'] === 'milestone')) === $open;
        $kind = $open === 1 ? ($allMilestones ? 'milestone' : 'todo') : ($allMilestones ? 'milestones' : 'todos');

        // "imported … into" for a file, "added … to" for an assistant's batch.
        $prefix = self::$reason === self::ADDED ? 'email_notifications.bulk_added_' : 'email_notifications.import_';
        $message = sprintf($this->language->__($prefix.$kind.'_message'), $actor, $open, $projectName);
        if ($closed > 0) {
            $message .= ' '.sprintf($this->language->__($closed === 1 ? 'email_notifications.import_closed_note_one' : 'email_notifications.import_closed_note'), $closed);
        }
        if ($unfinished > 0) {
            $message .= ' '.sprintf($this->language->__($unfinished === 1 ? 'email_notifications.import_unfinished_note_one' : 'email_notifications.import_unfinished_note'), $unfinished);
        }

        $notification = new Notification;
        $notification->module = 'tickets';
        $notification->action = self::$reason;
        $notification->projectId = $projectId;
        $notification->authorId = session('userdata.id') ?? -1;
        $notification->subject = sprintf($this->language->__($prefix.$kind.'_subject'), $actor, $open, $projectName);
        $notification->message = $message;
        $notification->url = [
            'url' => BASE_URL.'/projects/changeCurrentProject/'.$projectId,
            'text' => $this->language->__('email_notifications.import_cta'),
        ];
        $notification->entity = [
            // About no single item: the inbox and the digest must not take it for the to-do
            // whose id is the project's (see Projects::notificationEntityId()).
            'id' => null,
            'projectId' => $projectId,
            // This batch's summary, so its push isn't taken for an earlier batch's.
            'batchId' => self::$batchId,
            // The per-row notifications let collaborators past the relevance and category filters.
            'collaborators' => array_values(array_unique($collaborators)),
        ];
        // The open items' people: they pass "My work" and get the push, as for their own item.
        $notification->involvedUserIds = array_values(array_diff(array_unique($involved), [(int) $notification->authorId]));

        $this->projectService->notifyProjectUsers($notification);
    }

    /**
     * Sends each person mentioned in the batch one notice: "Ada mentioned you in 3 imported
     * to-dos in Website Redesign". Not to the person who imported (mentioning yourself is no
     * news), and not about to-dos the person was told about before (as the ordinary mention
     * path checks). A failed notice never stops the others or the summary.
     *
     * @param  array<int, array<string, mixed>>  $projectItems  The project's held items, by id.
     */
    private function sendMentionNotices(int $projectId, array $projectItems, string $actor, string $projectName): void
    {
        $authorId = (int) (session('userdata.id') ?? 0);
        $mentions = [];
        foreach ($projectItems as $itemId => $item) {
            foreach ($item['mentioned'] ?? [] as $userId) {
                if ((int) $userId !== $authorId) {
                    $mentions[(int) $userId][] = (int) $itemId;
                }
            }
        }
        if ($mentions === []) {
            return;
        }

        // One lookup for the batch: who was already notified about which of these to-dos.
        $before = $this->notificationService->mentionedItems('tickets', array_keys($mentions), array_keys($projectItems));
        $newItems = [];
        foreach ($mentions as $userId => $itemIds) {
            $new = array_values(array_diff($itemIds, $before[$userId] ?? []));
            if ($new !== []) {
                $newItems[$userId] = $new;
            }
        }

        $prefix = self::$reason === self::ADDED ? 'email_notifications.bulk_added_mentioned' : 'email_notifications.import_mentioned';
        foreach ($newItems as $userId => $itemIds) {
            $items = count($itemIds);
            try {
                $this->notificationService->notifyBatchMention(
                    $userId,
                    sprintf($this->language->__($items === 1 ? $prefix.'_one' : $prefix), $actor, $items, $projectName),
                    BASE_URL.'/projects/changeCurrentProject/'.$projectId,
                    $authorId,
                    $projectId,
                    $itemIds,
                );
            } catch (\Throwable $e) {
                Log::error('Import mention notice failed for user #'.$userId.' ('.get_class($e).')');
            }
        }
    }

    /**
     * Sends each person the batch assigned open items to one notice for them. Not to the
     * person who imported (assigning yourself is no news). A failed notice never stops the
     * others or the summary.
     *
     * @param  array<int, array<string, mixed>>  $openItems  The project's open items, by id.
     * @param  array<int, int>  $assigned  Who the batch assigned items to, by item id.
     */
    private function sendAssignmentNotices(int $projectId, array $openItems, array $assigned, string $projectName): void
    {
        $assigned = array_intersect_key($assigned, $openItems);
        if ($assigned === []) {
            return;
        }

        $authorId = (int) (session('userdata.id') ?? 0);
        $saved = $this->projectRepository->getTicketsAssignees(array_keys($assigned));
        $byPerson = [];
        foreach ($assigned as $itemId => $userId) {
            if ($userId !== $authorId && ($saved[$itemId] ?? 0) === $userId) {
                $byPerson[$userId][] = $itemId;
            }
        }

        $actor = strip_tags((string) session('userdata.name'));
        foreach ($byPerson as $userId => $itemIds) {
            try {
                $this->assignmentNotifier->notifyBatch($userId, $projectId, $itemIds, $actor, $projectName, self::$reason !== self::ADDED, self::$batchId);
            } catch (\Throwable $e) {
                Log::error('Import assignment notice failed for user #'.$userId.' ('.get_class($e).')');
            }
        }
    }

    /**
     * Positive user ids from a list of values.
     *
     * @param  array<int, mixed>  $values
     * @return array<int, int>
     */
    private static function ids(array $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            if (is_scalar($value) && is_numeric($value) && (int) $value > 0) {
                $ids[] = (int) $value;
            }
        }

        return $ids;
    }
}
