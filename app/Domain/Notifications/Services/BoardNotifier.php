<?php

namespace Leantime\Domain\Notifications\Services;

use Leantime\Core\Http\TrustedAppUrl;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Mailer as MailerCore;
use Leantime\Domain\Projects\Repositories\Projects as ProjectRepository;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Queue\Repositories\Queue as QueueRepository;

/**
 * "A new board was created / imported": the email the project's team gets when someone adds a
 * board (canvas, goal, blueprint or idea board). One place for every board type, so they all:
 *
 *   - skip the person who added the board (you don't get an email about your own action),
 *   - name the project in the subject ("New board in Website relaunch"), not "one of your
 *     projects" or the "Board successfully created" toast,
 *   - read as one sentence: "… The title of the board is 'Roadmap'." (the period after the
 *     quote, not a period and a line break inside it).
 *
 * Recipients are the project's active members who kept email notifications on
 * ({@see ProjectService::getUsersToNotify()}). Nothing is queued when that leaves nobody.
 */
class BoardNotifier
{
    public function __construct(
        private readonly ProjectService $projectService,
        private readonly ProjectRepository $projectRepository,
        private readonly QueueRepository $queueRepository,
        private LanguageCore $language,
        private readonly TrustedAppUrl $trustedAppUrl,
    ) {}

    /**
     * Queue the board email for the project's team, minus the person who did it.
     *
     * @param  string  $title  The board's title (tags are stripped).
     * @param  int  $projectId  The project the board belongs to.
     * @param  string  $messageKey  Body string: sprintf(name, linked title).
     * @param  string  $subjectKey  Subject string: sprintf(project name).
     * @param  string  $linkContext  The link's notification context (analytics tag).
     */
    public function notify(string $title, int $projectId, string $messageKey, string $subjectKey, string $linkContext = 'board_created'): void
    {
        // Whole-number ids: the queue skips anything that isn't an int or an email address, so an
        // id read back as a string would be dropped without a word.
        $actorId = (int) session('userdata.id');
        $recipients = array_values(array_filter(
            array_map(intval(...), $this->projectService->getUsersToNotify($projectId)),
            fn (int $id): bool => $id > 0 && $id !== $actorId
        ));
        if ($recipients === []) {
            return;
        }

        $project = $this->projectRepository->getProject($projectId);
        $projectName = is_array($project) ? trim(strip_tags((string) ($project['name'] ?? ''))) : '';
        $subject = sprintf($this->language->__($subjectKey), $projectName);

        $link = "<a href='".MailerCore::notificationEmailUrl($this->trustedAppUrl->rebase(CURRENT_URL), $linkContext)."'>"
            .htmlspecialchars(strip_tags($title), ENT_QUOTES, 'UTF-8').'</a>';
        $message = sprintf($this->language->__($messageKey), (string) session('userdata.name'), $link);

        $this->queueRepository->queueMessageToUsers($recipients, $message, $subject, $projectId);
    }
}
