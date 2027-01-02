<?php

namespace Unit\app\Domain\Notifications\Services;

use Leantime\Core\Http\TrustedAppUrl;
use Leantime\Core\Language as LanguageCore;
use Leantime\Domain\Notifications\Services\BoardNotifier;
use Leantime\Domain\Projects\Repositories\Projects as ProjectRepository;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Queue\Repositories\Queue as QueueRepository;
use Unit\TestCase;

/**
 * "A new board was created": the project's team hears about it, the person who added the board
 * doesn't, the subject names the project, and the sentence ends after the quoted title.
 */
final class BoardNotifierTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const STRINGS = [
        'email_notifications.idea_board_created_subject' => 'New idea board in %1$s',
        'email_notifications.idea_board_created_message' => "A new idea board was created by %1\$s. The title of the board is '%2\$s'.",
        'email_notifications.board_created_subject' => 'New board in %1$s',
        'email_notifications.canvas_created_message' => "A new canvas board was created by %1\$s. The title of the board is '%2\$s'.",
    ];

    /** @var array<int, array{recipients: array<int, mixed>, message: string, subject: string, projectId: int}> */
    private array $queued = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('CURRENT_URL')) {
            define('CURRENT_URL', 'http://localhost/ideas/showBoards');
        }
        session(['userdata' => ['id' => 1, 'name' => 'Gloria']]);
        $this->queued = [];
    }

    /**
     * @param  array<int, mixed>  $toNotify  What getUsersToNotify returns.
     */
    private function notifier(array $toNotify): BoardNotifier
    {
        return new BoardNotifier(
            $this->make(ProjectService::class, ['getUsersToNotify' => fn () => $toNotify]),
            $this->make(ProjectRepository::class, [
                'getProject' => fn ($id): array|bool => (int) $id === 5 ? ['id' => 5, 'name' => 'Website <b>relaunch</b>'] : false,
            ]),
            $this->make(QueueRepository::class, [
                'queueMessageToUsers' => function (array $recipients, string $message, string $subject = '', int $projectId = 0): void {
                    $this->queued[] = compact('recipients', 'message', 'subject', 'projectId');
                },
            ]),
            $this->make(LanguageCore::class, ['__' => fn ($key) => self::STRINGS[$key] ?? $key]),
            $this->make(TrustedAppUrl::class, ['rebase' => fn ($url) => $url]),
        );
    }

    public function test_the_person_who_added_the_board_is_not_emailed(): void
    {
        // ids can come back as strings from the database
        $this->notifier(['1', 2, '3'])->notify('Program ideas', 5, 'email_notifications.idea_board_created_message', 'email_notifications.idea_board_created_subject', 'idea_board_created');

        $this->assertCount(1, $this->queued);
        // ...and go to the queue as ints, which is all it accepts besides email addresses.
        $this->assertSame([2, 3], $this->queued[0]['recipients']);
        $this->assertSame(5, $this->queued[0]['projectId']);
    }

    public function test_nothing_is_queued_when_only_the_actor_would_get_it(): void
    {
        $this->notifier([1])->notify('Program ideas', 5, 'email_notifications.idea_board_created_message', 'email_notifications.idea_board_created_subject');

        $this->assertSame([], $this->queued);
    }

    public function test_the_subject_names_the_project_as_plain_text(): void
    {
        $this->notifier([2])->notify('Roadmap', 5, 'email_notifications.canvas_created_message', 'email_notifications.board_created_subject');

        $this->assertSame('New board in Website relaunch', $this->queued[0]['subject']);
    }

    public function test_the_sentence_ends_after_the_quoted_title(): void
    {
        $this->notifier([2])->notify('Program ideas', 5, 'email_notifications.idea_board_created_message', 'email_notifications.idea_board_created_subject', 'idea_board_created');

        $message = $this->queued[0]['message'];
        $this->assertStringStartsWith('A new idea board was created by Gloria. The title of the board is \'<a href=\'', $message);
        $this->assertStringEndsWith(">Program ideas</a>'.", $message);
        $this->assertStringNotContainsString('<br', $message);
    }

    public function test_the_title_is_text_not_markup(): void
    {
        $this->notifier([2])->notify('<b>Q1</b> & "goals"', 5, 'email_notifications.canvas_created_message', 'email_notifications.board_created_subject');

        $this->assertStringContainsString('>Q1 &amp; &quot;goals&quot;</a>', $this->queued[0]['message']);
    }
}
