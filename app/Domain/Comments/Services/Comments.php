<?php

namespace Leantime\Domain\Comments\Services;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Str;
use Leantime\Core\Auth\AccountStatus;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Domains\BaseService;
use Leantime\Core\Exceptions\NotFoundException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Support\Format;
use Leantime\Domain\Comments\Enums\CommentKind;
use Leantime\Domain\Comments\Events\CommentAdded;
use Leantime\Domain\Comments\Permissions\CommentsPermissions;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Notifications\Models\Notification;
use Leantime\Domain\Notifications\Services\Notifications as NotificationService;
use Leantime\Domain\Notifications\Services\RecipientAccess;
use Leantime\Domain\Projects\Events\ProjectStatusUpdatePosted;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Reactions\Services\Reactions as ReactionsService;
use Leantime\Domain\Wiki\Services\Wiki as WikiService;

/**
 * @api
 */
class Comments extends BaseService
{
    /** Most options a decision can list. */
    private const MAX_DECISION_OPTIONS = 10;

    /** How much of a question its notice quotes, in characters. */
    private const QUESTION_NOTICE_LENGTH = 140;

    private readonly CommentRepository $commentRepository;

    private ProjectService $projectService;

    private LanguageCore $language;

    private readonly ReactionsService $reactionsService;

    public function __construct(
        CommentRepository $commentRepository,
        ProjectService $projectService,
        LanguageCore $language,
        ReactionsService $reactionsService
    ) {
        $this->commentRepository = $commentRepository;
        $this->projectService = $projectService;
        $this->language = $language;
        $this->reactionsService = $reactionsService;
    }

    /**
     * Resolve the entity object backing a comment when the caller didn't
     * pass one. Web controllers usually already have the entity loaded
     * before invoking addComment(); RPC callers don't, and shouldn't
     * have to pre-fetch the entire ticket just to leave a comment.
     */
    private function loadEntityForComment(string $module, int $entityId)
    {
        try {
            if ($module === 'ticket') {
                $ticketService = app()->make(\Leantime\Domain\Tickets\Services\Tickets::class);
                $ticket = $ticketService->getTicket($entityId);

                return $ticket ?: null;
            }
            if ($module === 'project') {
                $projectService = app()->make(\Leantime\Domain\Projects\Services\Projects::class);

                return $projectService->getProject($entityId) ?: null;
            }

            // Canvas-family targets (wiki articles, ideas, *canvasitem). The notification path for
            // these only needs the item's project, so a minimal record is enough; without it the
            // comment was permission-checked and then silently discarded (#3756). A missing item
            // resolves to no project and stays null.
            if ($module === 'article' || $module === 'idea' || str_ends_with($module, 'canvasitem')) {
                // Another user's draft is not found for this user, so it takes no comments either.
                if ($this->isOnHiddenArticle($module, $entityId)) {
                    return null;
                }

                $projectId = $this->commentRepository->resolveModuleProjectId($module, $entityId);

                return $projectId !== null ? ['id' => $entityId, 'projectId' => $projectId] : null;
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /**
     * The people a ticket comment concerns besides the commenter: the ticket's assignee, creator
     * and collaborators. "My work" checks these, so a comment on your task reaches you.
     *
     * @param  string  $module  The comment module.
     * @param  mixed  $entity  The loaded host entity.
     * @return array<int>
     */
    private function ticketPeople(string $module, mixed $entity): array
    {
        if ($module !== 'ticket' || ! is_object($entity)) {
            return [];
        }

        $ids = [$entity->editorId ?? null, $entity->userId ?? null];
        foreach (is_array($entity->collaborators ?? null) ? $entity->collaborators : [] as $collaborator) {
            $ids[] = $collaborator;
        }

        $ids = array_map(intval(...), array_filter($ids, fn ($id) => is_scalar($id) && is_numeric($id)));

        return array_values(array_unique(array_filter($ids, fn ($id) => $id > 0)));
    }

    /**
     * Get the comments of an entity.
     *
     * Accepts the same module aliases as addComment() (e.g. "tickets"), so a comment written
     * through an alias can be read back through it.
     *
     * @param  string  $module  ticket, project, article, idea, {type}canvasitem (or an alias).
     * @param  int  $entityId  The entity id.
     * @param  int  $commentOrder  Sort order flag passed to the repository.
     * @param  int  $parent  Parent comment id: 0 = top-level comments only, -1 = every comment
     *                       including replies (each row's commentParent says which comment it answers).
     * @param  bool  $strict  Reject modules other than ticket, project, article, idea and {type}canvasitem
     *                        (API/MCP callers); web callers also read client and plugin modules.
     * @return false|array The comments.
     *
     * @throws ValidationException When $strict and the module is unknown, or the entity id is invalid.
     * @throws NotFoundException When a ticket/article/idea/canvas item with that id does not exist,
     *                           or the article is another user's draft.
     *
     * @api
     */
    #[RequiresPermission(CommentsPermissions::VIEW, entityScoped: true)]
    public function getComments($module, $entityId, int $commentOrder = 0, int $parent = 0, bool $strict = false): false|array
    {
        $module = $this->normalizeCommentModule($module);
        $isKnownModule = is_string($module) && $this->isResolvableCommentModule($module);

        if ($strict && ! $isKnownModule) {
            $message = "Unknown comment module '{$module}'. Expected one of: ticket, project, article, idea, {type}canvasitem.";

            throw new ValidationException(['module' => [$message]], $message);
        }

        if ($strict && (int) $entityId <= 0) {
            $message = 'entityId must be a positive id.';

            throw new ValidationException(['entityId' => [$message]], $message);
        }

        // A project id always "resolves" to itself, so check it really exists and is visible.
        if ($strict && $module === 'project' && ! $this->projectService->getProject((int) $entityId)) {
            throw new NotFoundException("Could not find project #{$entityId}, or you do not have access to it.");
        }

        // IDOR fence: comments are read by (module, entityId) with no project scoping in the repo,
        // so authorize VIEW against the host entity's REAL project — a foreign id can no longer leak
        // another project's comment thread over RPC. A null project (client/company-scoped target or
        // an unknown module) falls back to a session-scoped capability check (unchanged behavior).
        $projectId = $this->commentRepository->resolveModuleProjectId((string) $module, (int) $entityId);

        // A known entity type whose id does not resolve does not exist (or is another canvas type):
        // report that instead of an empty thread (#3704).
        if ($isKnownModule && $module !== 'project' && (int) $entityId > 0 && $projectId === null) {
            throw new NotFoundException("Could not find {$module} #{$entityId}, or you do not have access to it.");
        }

        $this->authorize(CommentsPermissions::VIEW, $projectId);

        // The thread of another user's draft is as private as the draft (#4056): not found.
        if ($this->isOnHiddenArticle((string) $module, (int) $entityId)) {
            throw new NotFoundException("Could not find {$module} #{$entityId}, or you do not have access to it.");
        }

        return $this->commentRepository->getComments($module, $entityId, $parent, $commentOrder);
    }

    /**
     * Whether a comment target is a Docs article the current user cannot see: another user's
     * draft. Its comments, replies and reactions are as private as the draft itself.
     *
     * @param  string  $module  The (normalized) comment module
     * @param  int  $entityId  The entity id
     */
    private function isOnHiddenArticle(string $module, int $entityId): bool
    {
        if ($module !== 'article') {
            return false;
        }

        // Resolved on use: the wiki service is only needed for article comments.
        return ! app()->make(WikiService::class)->isArticleVisibleToCurrentUser($entityId);
    }

    /**
     * Whether a stored comment hangs off another user's draft article.
     *
     * @param  array  $comment  The comment row (module, moduleId)
     */
    private function isCommentOnHiddenArticle(array $comment): bool
    {
        return $this->isOnHiddenArticle((string) ($comment['module'] ?? ''), (int) ($comment['moduleId'] ?? 0));
    }

    /**
     * Map common plural/alias spellings of a comment module to the stored module name.
     *
     * API clients naturally guess "tickets" or "projects"; those used to fail silently (#3704).
     * Goal comments are stored on the goal canvas item. Known modules come back lowercase.
     */
    private function normalizeCommentModule(mixed $module): mixed
    {
        if (! is_string($module)) {
            return $module;
        }

        $aliases = [
            'tickets' => 'ticket',
            'task' => 'ticket',
            'tasks' => 'ticket',
            'projects' => 'project',
            'articles' => 'article',
            'ideas' => 'idea',
            'goal' => 'goalcanvasitem',
            'goalcanvas' => 'goalcanvasitem',
            'goals' => 'goalcanvasitem',
        ];

        $lowerModule = strtolower(trim($module));

        if (isset($aliases[$lowerModule])) {
            return $aliases[$lowerModule];
        }

        // Known modules are stored lowercase. Canonicalize their spelling too ("ARTICLE"), so a
        // mixed-case module can't skip the checks below while a case-insensitive collation still
        // matches the stored rows.
        return $this->isResolvableCommentModule($lowerModule) ? $lowerModule : $module;
    }

    /**
     * Whether comments can be attached to this module without the caller supplying the entity.
     */
    private function isResolvableCommentModule(string $module): bool
    {
        return in_array($module, ['ticket', 'project', 'article', 'idea'], true) || str_ends_with($module, 'canvasitem');
    }

    /**
     * Add a comment to an entity (API entry point).
     *
     * The module is validated and the entity is ALWAYS loaded (and access-checked) server-side from
     * (module, entityId); a caller-supplied entity is ignored, so an RPC/MCP caller cannot attach a
     * comment to an arbitrary module/id by shipping a fake entity. An unknown module or a
     * missing/inaccessible entity raises a ValidationException / NotFoundException (JSON-RPC
     * -32602 / -32002) instead of returning a silent false (#3704).
     *
     * @param  array  $values  Comment values: text (required), father/parentId, status, questionFor (the id of the
     *                         person a new comment on a to-do or milestone asks; not for replies).
     * @param  string  $module  ticket, project, article, idea, {type}canvasitem (aliases such as "tickets" are accepted).
     * @param  int  $entityId  The id of the entity being commented on.
     * @param  mixed  $entity  Ignored; kept for backwards compatibility of the RPC signature.
     * @return int|false The new comment's id; false when the comment text is empty or the write fails.
     *
     * @throws BindingResolutionException
     * @throws ValidationException When the module is unknown, the entity id is invalid, or the comment
     *                             being answered (father/parentId) isn't a comment on the same entity,
     *                             or questionFor isn't someone who can be asked here.
     * @throws NotFoundException When the entity does not exist or is not accessible.
     *
     * @api
     */
    #[RequiresPermission(CommentsPermissions::CREATE, entityScoped: true)]
    public function addComment($values, $module, $entityId, $entity = null): int|false
    {
        $module = $this->normalizeCommentModule($module);

        if (! is_string($module) || ! $this->isResolvableCommentModule($module)) {
            $message = "Unknown comment module '".(is_scalar($module) ? $module : '')."'. Expected one of: ticket, project, article, idea, {type}canvasitem.";

            throw new ValidationException(['module' => [$message]], $message);
        }

        if ((int) $entityId <= 0) {
            $message = 'entityId must be a positive id.';

            throw new ValidationException(['entityId' => [$message]], $message);
        }

        $loadedEntity = $this->loadEntityForComment($module, (int) $entityId);
        if ($loadedEntity === null) {
            throw new NotFoundException("Could not find {$module} #{$entityId}, or you do not have access to it.");
        }

        return $this->storeComment($values, $module, (int) $entityId, $loadedEntity);
    }

    /**
     * Record a decision made in a chat as one comment, marked as a decision: the question, every
     * option that was on the table, the one picked and why. The decision is made in the chat, not
     * here; this keeps the record next to the work.
     *
     * @param  string  $module  ticket (to-dos and milestones) or project.
     * @param  int  $entityId  The to-do, milestone or project id.
     * @param  string  $question  What had to be decided.
     * @param  array<int, mixed>  $options  The options, as text (each may say what it would mean). 1 to 10.
     * @param  string  $chosen  The option picked, in its words or the person's own.
     * @param  string  $reason  Why it was picked (optional).
     * @return int|false The new comment's id, or false when nothing was stored.
     *
     * @throws ValidationException When the module isn't ticket or project, or a field is empty.
     * @throws NotFoundException When the entity does not exist or is not accessible.
     *
     * @api
     */
    #[RequiresPermission(CommentsPermissions::CREATE, entityScoped: true)]
    public function logDecision(string $module, int $entityId, string $question, array $options, string $chosen, string $reason = ''): int|false
    {
        $module = $this->recordModule($module);
        $question = trim($question);
        $chosen = trim($chosen);
        $options = array_values(array_filter(array_map(fn ($option) => is_string($option) ? trim($option) : '', $options), fn (string $option) => $option !== ''));

        $missing = match (true) {
            $question === '' => ['question', 'Give the question that was decided.'],
            $options === [] || count($options) > self::MAX_DECISION_OPTIONS => ['options', 'Give the options that were on the table (1 to '.self::MAX_DECISION_OPTIONS.').'],
            $chosen === '' => ['chosen', 'Give the option that was picked.'],
            default => null,
        };
        if ($missing !== null) {
            throw new ValidationException([$missing[0] => [$missing[1]]], $missing[1]);
        }

        $items = implode('', array_map(fn (string $option) => '<li>'.e($option).'</li>', $options));
        $text = '<p><strong>'.e($this->language->__('label.decision_question')).'</strong> '.e($question).'</p>'
            .'<p><strong>'.e($this->language->__('label.decision_options')).'</strong></p><ul>'.$items.'</ul>'
            .'<p><strong>'.e($this->language->__('label.decision_chosen')).'</strong> '.e($chosen).'</p>'
            .(trim($reason) !== '' ? '<p><strong>'.e($this->language->__('label.decision_reason')).'</strong> '.e(trim($reason)).'</p>' : '');

        return $this->addComment(['text' => $text, 'status' => CommentKind::Decision->value], $module, $entityId);
    }

    /**
     * Record finished work as one comment, marked as a summary: what changed and where, and how
     * long it took.
     *
     * @param  string  $module  ticket (to-dos and milestones) or project.
     * @param  int  $entityId  The to-do, milestone or project id.
     * @param  string  $summary  What was done, where the result is.
     * @param  int|null  $minutes  How long the work took, in minutes (optional).
     * @return int|false The new comment's id, or false when nothing was stored.
     *
     * @throws ValidationException When the module isn't ticket or project, the summary is empty or the minutes are negative.
     * @throws NotFoundException When the entity does not exist or is not accessible.
     *
     * @api
     */
    #[RequiresPermission(CommentsPermissions::CREATE, entityScoped: true)]
    public function logWorkSummary(string $module, int $entityId, string $summary, ?int $minutes = null): int|false
    {
        $module = $this->recordModule($module);
        $summary = trim($summary);
        if ($summary === '') {
            throw new ValidationException(['summary' => ['Give a summary of the work.']], 'Give a summary of the work.');
        }
        if ($minutes !== null && $minutes < 0) {
            throw new ValidationException(['minutes' => ['Minutes can\'t be negative.']], 'Minutes can\'t be negative.');
        }

        // Plain text keeps its line breaks and lists. No editor sends summaries, so a tag typed in
        // one is text and stays escaped.
        $text = Str::textToHtml($summary, true)
            .($minutes !== null ? '<p>'.e(sprintf($this->language->__('label.work_summary_minutes'), $minutes)).'</p>' : '');

        return $this->addComment(['text' => $text, 'status' => CommentKind::Summary->value], $module, $entityId);
    }

    /**
     * A project's decision log: its decision comments, newest first, each with what it is on
     * (the project, or a to-do or milestone and its headline) and a link to it.
     *
     * @param  int  $projectId  The project id.
     * @param  string|null  $from  Only decisions at or after this time (ISO 8601 or the user's format). A
     *                             date without a time starts at the beginning of that day.
     * @param  string|null  $until  Only decisions at or before this time. A date without a time runs to the
     *                              end of that day.
     * @param  int  $limit  Maximum decisions (1-200, default 50).
     * @return array<int, array{id: int, date: string, author: string, module: string, entityId: int, entityHeadline: string, link: string, text: string}>
     *                                                                                                                                                     date is ISO 8601 in the caller's timezone.
     *
     * @throws ValidationException When a date can't be read.
     * @throws \Leantime\Core\Exceptions\AuthorizationException When the caller may not view the project's comments.
     *
     * @api
     */
    #[RequiresPermission(CommentsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getDecisionLog(int $projectId, ?string $from = null, ?string $until = null, int $limit = 50): array
    {
        // MCP tools call services directly, so authorize in-body as well.
        $this->authorize(CommentsPermissions::VIEW, $projectId);

        $rows = $this->commentRepository->getRecordComments(
            $projectId,
            [CommentKind::Decision->value],
            $this->decisionLogDate($from, 'from'),
            $this->decisionLogDate($until, 'until'),
            max(1, min(200, $limit)),
        );

        return array_map(fn (array $row): array => [
            'id' => (int) $row['id'],
            'date' => self::userDate((string) $row['date']),
            'author' => trim(($row['firstname'] ?? '').' '.($row['lastname'] ?? '')),
            'module' => (string) $row['module'],
            'entityId' => (int) $row['moduleId'],
            'entityHeadline' => (string) ($row['entityHeadline'] ?? ''),
            // To-dos and milestones open as a dialog over the app, so their link is the app's hash
            // deep link; milestones have their own dialog.
            'link' => match (true) {
                $row['module'] !== 'ticket' => BASE_URL.'/projects/showProject/'.(int) $row['moduleId'],
                ($row['entityType'] ?? '') === 'milestone' => BASE_URL.'/#/tickets/editMilestone/'.(int) $row['moduleId'],
                default => BASE_URL.'/#/tickets/showTicket/'.(int) $row['moduleId'],
            },
            'text' => self::recordText((string) $row['text']),
        ], $rows);
    }

    /**
     * The modules a decision or summary can be recorded on.
     *
     * @throws ValidationException For any other module.
     */
    private function recordModule(string $module): string
    {
        $module = $this->normalizeCommentModule($module);
        if ($module !== 'ticket' && $module !== 'project') {
            $message = 'Decisions and summaries are recorded on a to-do, a milestone or a project (module ticket or project).';

            throw new ValidationException(['module' => [$message]], $message);
        }

        return $module;
    }

    /**
     * A decision log date filter as a UTC database datetime, or null.
     *
     * @throws ValidationException When the date can't be read.
     */
    private function decisionLogDate(?string $value, string $field): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            // A date without a time covers the whole day in the person's timezone; a given time is kept.
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value)) === 1) {
                $day = CarbonImmutable::createFromFormat('!Y-m-d', trim($value), dtHelper()->userNow()->getTimezone());
                // createFromFormat() rolls impossible dates over (2026-02-30 becomes March 2).
                if ($day === null || $day->format('Y-m-d') !== trim($value)) {
                    throw new \InvalidArgumentException('Not a calendar date.');
                }

                return ($field === 'until' ? $day->endOfDay() : $day->startOfDay())->setTimezone('UTC')->format('Y-m-d H:i:s');
            }

            // In the person's date format (12/01/2026) a plain date covers the whole day too; a value
            // with a time falls through to the standard formats and keeps its time.
            return dtHelper()->parseUserDateTime($value, $field === 'until' ? 'end' : 'start')->formatDateTimeForDb();
        } catch (\Throwable) {
            $message = "{$field} must be a date, for example 2026-12-01.";

            throw new ValidationException([$field => [$message]], $message);
        }
    }

    /**
     * A stored comment date (UTC) as ISO 8601 in the person's timezone, as the other API readers
     * return dates.
     */
    private static function userDate(string $dbDate): string
    {
        try {
            return dtHelper()->parseDbDateTime($dbDate)->setToUserTimezone()->toIso8601String();
        } catch (\Throwable) {
            return $dbDate;
        }
    }

    /**
     * A recorded comment as plain text, one line per paragraph or list item.
     */
    private static function recordText(string $html): string
    {
        $text = preg_replace(['#<li[^>]*>#i', '#</(p|li|ul)>|<br\s*/?>#i'], ["\n- ", "\n"], $html) ?? $html;

        return trim(preg_replace("/\n{2,}/", "\n", html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5)) ?? '');
    }

    /**
     * Add a comment to an entity the calling controller has already loaded and authorized.
     *
     * Internal only (no @api, so not reachable over JSON-RPC): web controllers use it for modules
     * the API path does not resolve itself, such as client comments and plugin modules. Modules the
     * API path can resolve are still loaded server-side.
     *
     * @internal
     *
     * @param  array  $values  Comment values: text (required), father/parentId, status.
     * @param  string  $module  The comment module.
     * @param  int  $entityId  The id of the entity being commented on.
     * @param  mixed  $entity  The entity the controller loaded.
     * @return int|false The new comment's id, or false when nothing was stored.
     *
     * @throws BindingResolutionException
     */
    public function addCommentToLoadedEntity(array $values, string $module, int $entityId, mixed $entity): int|false
    {
        $module = (string) $this->normalizeCommentModule($module);

        if ($this->isResolvableCommentModule($module)) {
            return $this->addComment($values, $module, $entityId);
        }

        if ($entity === null || $entityId <= 0) {
            return false;
        }

        return $this->storeComment($values, $module, $entityId, $entity);
    }

    /**
     * Authorize against the entity's project and write the comment plus its notification.
     *
     * @param  array  $values  Comment values.
     * @param  string  $module  The (normalized) comment module.
     * @param  int  $entityId  The entity id.
     * @param  mixed  $entity  The trusted, loaded entity.
     * @return int|false The new comment's id, or false when nothing was stored.
     *
     * @throws BindingResolutionException
     * @throws ValidationException When the comment being answered isn't a comment on the same entity, or the
     *                             person asked can't be asked here.
     */
    private function storeComment(array $values, string $module, int $entityId, mixed $entity): int|false
    {
        // Commenting is a commenter+ capability. Resolve the host entity's project so the
        // check is scoped to it (ticket -> projectId; project -> its own id), then authorize.
        $projectId = is_object($entity) && isset($entity->projectId)
            ? (int) $entity->projectId
            : ($module === 'project' ? (int) $entityId : null);

        // Fall back to resolving the host entity's project by (module, id) so canvas-family and
        // other targets (whose $entity may be an array or unloaded) are also project-fenced.
        $projectId ??= $this->commentRepository->resolveModuleProjectId((string) $module, (int) $entityId);

        $this->authorize(CommentsPermissions::CREATE, $projectId);

        // Default father (parent comment id) to 0 if not provided. The
        // original code REQUIRED it via isset(), which forced every caller
        // to send a value even when there was no parent. 0 is the sentinel
        // for "top-level comment, no parent."
        $values['father'] ??= $values['parentId'] ?? 0;

        $values['father'] = $this->replyParent($values['father'], $module, $entityId);

        if (isset($values['text']) && $values['text'] != '' && isset($entity)) {
            // Plain text from JSON-RPC, MCP or the mobile app keeps its line breaks; editor HTML passes through.
            $text = Str::textToHtml((string) $values['text']);

            // The pill and the notice go together: only questionFor makes a comment a question.
            if (in_array($values['status'] ?? '', [CommentKind::Question->value, CommentKind::Answered->value], true)) {
                $message = 'Use questionFor to ask someone a question; its status is set for you.';

                throw new ValidationException(['status' => [$message]], $message);
            }

            $asked = $this->personAsked($values['questionFor'] ?? null, $module, $values['father'], (int) $projectId);
            if ($asked !== null) {
                $question = Str::limit(Format::plainText($text), self::QUESTION_NOTICE_LENGTH);
                $text = $this->questionText($text, $asked);
                $values['status'] = CommentKind::Question->value;
            }

            $mapper = [
                'text' => $text,
                'date' => dtHelper()->dbNow()->formatDateTimeForDb(),
                'userId' => (session('userdata.id')),
                'moduleId' => $entityId,
                'commentParent' => ($values['father']),
                'status' => $values['status'] ?? '',
            ];

            $comment = $this->commentRepository->addComment($mapper, $module);

            if ($comment) {
                $mapper['id'] = $comment;
                // The host entity's module ('ticket', 'project', ...), so notification channels
                // can tell what moduleId points at. Push uses it to open a ticket comment's task.
                // Milestones are stored as tickets and commented through the 'ticket' module
                // (Tickets::addMilestoneComment), but the app has no task to open for them, so
                // they are marked apart and keep the web URL fallback.
                $isMilestone = $module === 'ticket' && is_object($entity) && strtolower((string) ($entity->type ?? '')) === 'milestone';
                $mapper['module'] = $isMilestone ? 'milestone' : $module;

                CommentAdded::dispatch(
                    commentId: (int) $comment,
                    module: $module,
                    moduleId: $entityId,
                    projectId: $projectId !== null && $projectId > 0 ? (int) $projectId : null,
                    isReply: (int) $values['father'] > 0,
                    hasMention: str_contains($text, 'data-tagged-user-id'),
                );

                $this->answerQuestion($values['father']);

                // A project comment with a status is a project status update, unless it is one of
                // the recorded kinds (CommentKind).
                $postedStatus = (string) ($values['status'] ?? '');
                if ($module === 'project' && $postedStatus !== '' && CommentKind::tryFrom($postedStatus) === null) {
                    ProjectStatusUpdatePosted::dispatch(projectId: $entityId, commentId: (int) $comment, status: $postedStatus);
                }

                $currentUrl = CURRENT_URL;

                switch ($module) {
                    case 'ticket':
                        $subject = sprintf($this->language->__('email_notifications.new_comment_todo_with_type_subject'), $this->language->__('label.'.strtolower($entity->type)), $entity->id, strip_tags($entity->headline));
                        $message = sprintf($this->language->__('email_notifications.new_comment_todo_with_type_message'), session('userdata.name'), $this->language->__('label.'.strtolower($entity->type)), strip_tags($entity->headline), strip_tags($values['text']));
                        $linkLabel = $this->language->__('email_notifications.new_comment_todo_cta');
                        $currentUrl = BASE_URL.'#/tickets/showTicket/'.$entity->id;
                        break;
                    case 'project':
                        $subject = sprintf($this->language->__('email_notifications.new_comment_project_subject'), $entityId, strip_tags($entity['name']));
                        $message = sprintf($this->language->__('email_notifications.new_comment_project_message'), session('userdata.name'), strip_tags($entity['name']));
                        $linkLabel = $this->language->__('email_notifications.new_comment_project_cta');
                        break;
                    default:
                        $subject = $this->language->__('email_notifications.new_comment_general_subject');
                        $message = sprintf($this->language->__('email_notifications.new_comment_general_message'), session('userdata.name'));
                        $linkLabel = $this->language->__('email_notifications.new_comment_general_cta');
                        break;
                }

                $notification = app()->make(Notification::class);

                // Notify the project the comment was AUTHORIZED against (resolved from the host
                // entity above), not the ambient session project: an RPC call from a browser whose
                // current project is A, commenting on an item in B, must not send B's comment to
                // A's members or webhooks. The session project is only a last-resort fallback.
                $entityProjectId = is_object($entity)
                    ? ($entity->projectId ?? 0)
                    : (is_array($entity) ? ($entity['projectId'] ?? $entity['id'] ?? 0) : 0);
                $notificationProjectId = (int) ($projectId ?? ($entityProjectId ?: session('currentProject')));

                $urlQueryParameter = str_contains($currentUrl, '?') ? '&' : '?';
                $notification->url = [
                    'url' => $currentUrl.$urlQueryParameter.'projectId='.$notificationProjectId,
                    'text' => $linkLabel,
                ];

                $notification->entity = $mapper;
                $notification->involvedUserIds = $this->ticketPeople($module, $entity);
                $notification->module = 'comments';
                $notification->action = 'commented';
                $notification->projectId = $notificationProjectId;
                $notification->subject = $subject;
                $notification->authorId = session('userdata.id');
                $notification->message = $message;

                // Before the general notice: that one then sees the person was already told about
                // this comment, and doesn't add a second "mentioned you".
                if ($asked !== null) {
                    app()->make(NotificationService::class)->notifyQuestion(
                        userId: (int) $asked['id'],
                        authorId: (int) session('userdata.id'),
                        question: $question,
                        itemName: (string) (is_object($entity) ? ($entity->headline ?? '') : ($entity['name'] ?? '')),
                        commentId: (int) $comment,
                        // Milestones have their own window.
                        url: $isMilestone
                            ? BASE_URL.'/#/tickets/editMilestone/'.$entityId.'?projectId='.$notificationProjectId
                            : $notification->url['url'],
                        projectId: $notificationProjectId,
                    );
                }

                $this->projectService->notifyProjectUsers($notification);

                return (int) $comment;
            }
        }

        return false;
    }

    /**
     * The people a question can be for: active people who can comment in the project, and so
     * answer, except the one asking.
     *
     * @param  array<int, array<string, mixed>>  $projectUsers  The people with access to the project
     *                                                          (Projects::getUsersWithAccessToProject()).
     * @return array<int, array<string, mixed>> The same rows, narrowed.
     */
    private function questionPeople(array $projectUsers): array
    {
        $access = app()->make(RecipientAccess::class);

        return array_values(array_filter(
            $projectUsers,
            fn (array $user): bool => in_array($user['status'] ?? '', AccountStatus::ACTIVE_VALUES, true)
                && (int) $user['id'] !== (int) session('userdata.id')
                && $access->roleCan((string) ($user['role'] ?? ''), (string) ($user['projectRole'] ?? ''), CommentsPermissions::CREATE)
        ));
    }

    /**
     * The person a new comment asks, checked against the project the comment is in.
     *
     * @param  mixed  $questionFor  The requested person's id; null or empty when the comment is no question.
     * @param  string  $module  The (normalized) comment module.
     * @param  int  $father  The comment being answered, 0 for a new thread.
     * @param  int  $projectId  The project the comment was authorized against.
     * @return array<string, mixed>|null The person, or null when the comment is no question.
     *
     * @throws ValidationException When a question can't be asked here or of this person.
     */
    private function personAsked(mixed $questionFor, string $module, int $father, int $projectId): ?array
    {
        if ($questionFor === null || $questionFor === '') {
            return null;
        }

        $message = 'A question starts its own comment on a to-do or a milestone; it can\'t be a reply.';
        if ($module === 'ticket' && $father === 0) {
            $userId = is_bool($questionFor) ? false : filter_var($questionFor, FILTER_VALIDATE_INT);
            foreach ($userId ? $this->questionPeople($this->projectService->getUsersWithAccessToProject($projectId)) : [] as $person) {
                if ((int) $person['id'] === $userId) {
                    return $person;
                }
            }
            $message = 'questionFor must be the id of another active person who can comment in this project.';
        }

        throw new ValidationException(['questionFor' => [$message]], $message);
    }

    /**
     * A question's stored text, laid out like a decision: the question, then who it is for. The
     * person is stored as a mention, which is also how answerQuestion() knows who was asked.
     *
     * @param  string  $html  The comment as HTML.
     * @param  array<string, mixed>  $person  The person asked.
     */
    private function questionText(string $html, array $person): string
    {
        $label = '<strong>'.e($this->language->__('label.decision_question')).'</strong>';
        $html = str_starts_with($html, '<p>') ? '<p>'.$label.' '.substr($html, 3) : '<p>'.$label.'</p>'.$html;
        $name = trim(($person['firstname'] ?? '').' '.($person['lastname'] ?? ''));

        return $html.'<p><strong>'.e($this->language->__('label.question_for')).'</strong> '
            .'<a class="userMention" data-tagged-user-id="'.(int) $person['id'].'">@'.e($name).'</a></p>';
    }

    /**
     * Mark a question answered when the person it is for replies to it.
     *
     * @param  int  $parentId  The comment the new reply is on, 0 for none.
     */
    private function answerQuestion(int $parentId): void
    {
        $question = $parentId > 0 ? $this->commentRepository->getComment($parentId) : false;
        if (! $question || ($question['status'] ?? '') !== CommentKind::Question->value) {
            return;
        }

        if ((int) ($this->askedLine((string) $question['text'])['userId'] ?? 0) === (int) session('userdata.id')) {
            $this->commentRepository->markQuestionAnswered($parentId);
        }
    }

    /**
     * The "For:" line of a question: a label and a mention, the last one in the text. A mention
     * inside the question itself is not it.
     *
     * @param  string  $html  The question's stored text.
     * @return array{userId: int, label: string, html: string, at: int}|null Who was asked, the line's
     *                                                                       label, the line and its byte offset;
     *                                                                       null without one.
     */
    private function askedLine(string $html): ?array
    {
        preg_match_all('~<p[^>]*>\s*<strong>([^<]*)</strong>\s*<a\s[^>]*data-tagged-user-id="(\d+)".*?</p>~s', $html, $lines, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $last = end($lines);

        return $last === false ? null : [
            'userId' => (int) $last[2][0],
            'label' => trim($last[1][0]),
            'html' => $last[0][0],
            'at' => $last[0][1],
        ];
    }

    /**
     * The comment a reply attaches to. Threads are one level deep, as in the web app: answering a
     * reply attaches to the comment that reply answers. The comment answered must be on the same
     * entity, so a reply can't land in another to-do's thread.
     *
     * @param  mixed  $father  The requested parent comment id; 0 or empty for a new thread.
     * @param  string  $module  The (normalized) comment module.
     * @param  int  $entityId  The entity the new comment is on.
     * @return int The parent comment id, or 0 for a new thread.
     *
     * @throws ValidationException When the parent isn't a comment on the same entity.
     */
    private function replyParent(mixed $father, string $module, int $entityId): int
    {
        if ($father === null || $father === '' || $father === 0 || $father === '0') {
            return 0;
        }

        // Whole numbers only: 40.9 or "40.9" must not attach the reply to comment #40.
        $parentId = is_bool($father) ? 0 : (int) filter_var($father, FILTER_VALIDATE_INT, ['options' => ['default' => 0]]);
        $parent = $parentId > 0 ? $this->commentRepository->getComment($parentId) : false;
        if (! $parent || (string) $parent['module'] !== $module || (int) $parent['moduleId'] !== $entityId) {
            $which = $parentId > 0 ? "Comment #{$parentId}" : 'The comment to answer';
            $message = "{$which} isn't a comment on this {$module}, so the reply can't be added to its thread. Use getComments to find the comment to answer.";

            throw new ValidationException(['father' => [$message]], $message);
        }

        $rootId = (int) $parent['commentParent'];
        if ($rootId <= 0) {
            return $parentId;
        }

        // Older writes accepted any parent id, so check the thread's first comment too: it must be a
        // top-level comment on the same entity, or the reply would show up in another entity's thread.
        $root = $this->commentRepository->getComment($rootId);
        if (! $root || (int) $root['commentParent'] > 0 || (string) $root['module'] !== $module || (int) $root['moduleId'] !== $entityId) {
            $message = "Comment #{$parentId} belongs to a thread that isn't on this {$module}, so the reply can't be added to it. Add a new comment instead.";

            throw new ValidationException(['father' => [$message]], $message);
        }

        return $rootId;
    }

    /**
     * A comment ID as a positive whole number (7 or "7"), or null for anything else ("7abc", 0,
     * true, 4.5), so a malformed ID never reaches a comment.
     *
     * @param  mixed  $id  The ID as the caller sent it.
     */
    private static function commentId(mixed $id): ?int
    {
        if (! is_int($id) && ! is_string($id)) {
            return null;
        }

        $valid = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $valid === false ? null : $valid;
    }

    /**
     * Checks whether the current user is authorized to modify a comment: they must be able to
     * post comments where it lives (`comments.create`, which editComment/deleteComment declare)
     * and be its author or hold `comments.moderate` there. Comments on another user's draft
     * article are off limits, like the draft.
     *
     * Both checks are scoped to the comment's OWN project, so a manager in project A cannot
     * moderate a comment on an entity in project B by id. A null project (client/company-scoped
     * or unknown module) falls back to a session-scoped check (unchanged behavior for those targets).
     *
     * @param  int  $commentId  The comment ID to check
     * @return bool True if authorized, false otherwise
     */
    private function canModifyComment(int $commentId): bool
    {
        $comment = $this->commentRepository->getComment($commentId);

        if (! $comment || $this->isCommentOnHiddenArticle($comment)) {
            return false;
        }

        $projectId = $this->commentRepository->resolveModuleProjectId(
            (string) ($comment['module'] ?? ''),
            (int) ($comment['moduleId'] ?? 0)
        );

        if (! $this->can(CommentsPermissions::CREATE, $projectId)) {
            return false;
        }

        if ((int) $comment['userId'] === (int) session('userdata.id')) {
            return true;
        }

        return $this->can(CommentsPermissions::MODERATE, $projectId);
    }

    /**
     * Edit a comment's text. The caller must be the comment's author, or hold comments.moderate in
     * its project (see canModifyComment()). Plain text (from JSON-RPC, MCP or the mobile app)
     * keeps its line breaks, as when the comment is added; editor HTML is stored as sent.
     * A question keeps the person it was put to: that person was told, and their reply is the answer.
     *
     * @param  array  $values  text: the new comment text. Missing, not a string or only spaces
     *                         changes nothing: an edit can't empty a comment (delete it instead).
     * @param  int|string  $id  The comment's ID.
     * @return bool False when the text is empty, there is no such comment or the caller can't change it.
     *
     * @throws BindingResolutionException
     *
     * @api
     */
    #[RequiresPermission(CommentsPermissions::CREATE, entityScoped: true)]
    public function editComment($values, $id): bool
    {
        $text = $values['text'] ?? null;
        if (! is_string($text) || trim($text) === '') {
            return false;
        }

        $commentId = self::commentId($id);
        if ($commentId === null || ! $this->canModifyComment($commentId)) {
            return false;
        }

        $text = Str::textToHtml($text);
        $stored = $this->commentRepository->getComment($commentId);
        if ($stored && in_array($stored['status'] ?? '', [CommentKind::Question->value, CommentKind::Answered->value], true)) {
            $asked = $this->askedLine((string) $stored['text']);
            $edited = $this->askedLine($text);
            if ($asked !== null && ($edited['userId'] ?? 0) !== $asked['userId']) {
                // The same label with someone else's name is the line itself, changed: it goes, so only one is left.
                if ($edited !== null && $edited['label'] === $asked['label']) {
                    $text = substr_replace($text, '', $edited['at'], strlen($edited['html']));
                }
                $text .= $asked['html'];
            }
        }

        return $this->commentRepository->editComment($text, $commentId);
    }

    /**
     * Delete a comment and every reply in its thread. The caller must be the comment's author, or
     * hold comments.moderate in its project (see canModifyComment()). There is no undo.
     *
     * @param  int|string  $commentId  The comment's ID.
     * @return bool False when there is no such comment or the caller can't delete it.
     *
     * @api
     */
    #[RequiresPermission(CommentsPermissions::CREATE, entityScoped: true)]
    public function deleteComment($commentId): bool
    {
        $id = self::commentId($commentId);
        if ($id === null || ! $this->canModifyComment($id)) {
            return false;
        }

        return $this->commentRepository->deleteComment($id);
    }

    /**
     * Comments across the projects the user can access, newest data for polling clients.
     * Comments on other users' draft articles are left out (see the repository).
     *
     * @param  ?int  $projectId  Project ID
     * @param  ?int  $moduleId  Id of the entity to pull comments from
     * @return array
     *
     * @api
     */
    #[RequiresPermission(CommentsPermissions::VIEW, projectIdParam: 'projectId')]
    public function pollComments(?int $projectId = null, ?int $moduleId = null): array|false
    {

        $comments = $this->commentRepository->getAllAccountComments($projectId, $moduleId);

        foreach ($comments as $key => $comment) {
            if (dtHelper()->isValidDateString($comment['date'])) {
                $comments[$key]['date'] = dtHelper()->parseDbDateTime($comment['date'])->toIso8601ZuluString();
            } else {
                $comments[$key]['date'] = null;
            }
        }

        return $comments;
    }

    /**
     * Toggle a sentiment reaction on a comment for a given user.
     *
     * Enforces the domain rule that a user may only have one sentiment
     * reaction per comment: clicking the reaction the user already has
     * removes it (toggle off); clicking a different reaction removes any
     * existing reactions first, then adds the new one. Unknown reaction
     * types are rejected.
     *
     * @param  int  $userId  Ignored — reactions always act as the session user (kept for RPC
     *                       signature compatibility). See the in-body session pin.
     * @param  int  $commentId  The comment being reacted to
     * @param  string  $reaction  The reaction code (e.g. an emoji key)
     * @return bool True when the toggle was applied, false when the reaction
     *              type is unknown and nothing was changed
     *
     * @api
     */
    #[RequiresPermission(CommentsPermissions::CREATE, entityScoped: true)]
    public function toggleCommentReaction(int $userId, int $commentId, string $reaction): bool
    {
        // Reactions act on behalf of the SESSION user only. Ignore any caller-supplied id so a
        // client cannot toggle reactions as another user (the $userId param is kept for RPC
        // signature compatibility but is not trusted).
        $userId = (int) session('userdata.id');

        // Validate reaction against known types
        if ($this->reactionsService->getReactionType($reaction) === false) {
            return false;
        }

        // IDOR fence: gate against the comment's OWN project (null -> session-scoped fallback), so
        // reactions can't be toggled on another project's comment by id. SOFT-deny (same false
        // return as a missing comment) rather than throw, so a denied cross-project comment is
        // indistinguishable from a non-existent one — no commentId existence oracle.
        $comment = $this->commentRepository->getComment($commentId);
        if (! $comment || $this->isCommentOnHiddenArticle($comment)) {
            return false;
        }
        if (! $this->can(
            CommentsPermissions::CREATE,
            $this->commentRepository->resolveModuleProjectId(
                (string) ($comment['module'] ?? ''),
                (int) ($comment['moduleId'] ?? 0)
            )
        )) {
            return false;
        }

        // Check if user already has this exact reaction
        $existingSameReaction = $this->reactionsService->getUserReactions($userId, 'comment', $commentId, $reaction);

        if (! empty($existingSameReaction)) {
            // User clicked the same reaction - remove it (toggle off)
            $this->reactionsService->removeReaction($userId, 'comment', $commentId, $reaction);

            return true;
        }

        // User wants to add a reaction - first remove any existing reactions
        // (only one sentiment reaction allowed per user per comment)
        $allUserReactions = $this->reactionsService->getUserReactions($userId, 'comment', $commentId);
        if (is_array($allUserReactions)) {
            foreach ($allUserReactions as $existingReaction) {
                $this->reactionsService->removeReaction($userId, 'comment', $commentId, $existingReaction['reaction']);
            }
        }

        // Now add the new reaction
        $this->reactionsService->addReaction($userId, 'comment', $commentId, $reaction);

        return true;
    }

    /**
     * Build the reaction view data for a comment.
     *
     * Returns the grouped reactions (with user names for tooltips) plus a
     * flat list of the given user's reaction codes for the comment, ready
     * to be assigned to the template.
     *
     * @param  int  $commentId  The comment to load reactions for
     * @param  int  $userId  The current user id (0 when anonymous)
     * @return array{reactions: array, userReactions: list<string>} View data
     *
     * @api
     */
    #[RequiresPermission(CommentsPermissions::VIEW, entityScoped: true)]
    public function getCommentReactions(int $commentId, int $userId): array
    {
        // IDOR fence: gate VIEW against the comment's OWN project before exposing reactor
        // identities/sentiment, closing the cross-project reaction-read leak by comment id (RPC +
        // Hx). SOFT-deny (same empty payload as a missing comment) rather than throw, so a denied
        // cross-project comment is indistinguishable from a non-existent one — no existence oracle.
        $comment = $this->commentRepository->getComment($commentId);
        if (! $comment || $this->isCommentOnHiddenArticle($comment)) {
            return ['reactions' => [], 'userReactions' => []];
        }
        if (! $this->can(
            CommentsPermissions::VIEW,
            $this->commentRepository->resolveModuleProjectId(
                (string) ($comment['module'] ?? ''),
                (int) ($comment['moduleId'] ?? 0)
            )
        )) {
            return ['reactions' => [], 'userReactions' => []];
        }

        // Get reactions with user names for tooltips
        $reactionsWithUsers = $this->reactionsService->getEntityReactionsWithUsers('comment', $commentId);

        // Flatten the user's reactions for this comment into a list of codes
        $userReactionsList = [];
        if ($userId) {
            $userReactionsData = $this->reactionsService->getUserReactions($userId, 'comment', $commentId);
            if (is_array($userReactionsData)) {
                foreach ($userReactionsData as $r) {
                    $userReactionsList[] = $r['reaction'];
                }
            }
        }

        return [
            'reactions' => $reactionsWithUsers ?: [],
            'userReactions' => $userReactionsList,
        ];
    }
}
