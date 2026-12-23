<?php

namespace Unit\app\Domain\Notifications\Services;

use Leantime\Core\Language;
use Leantime\Domain\Notifications\Models\Notification;
use Leantime\Domain\Notifications\Services\AssignmentNotifier;
use Leantime\Domain\Notifications\Services\BulkNotifications;
use Leantime\Domain\Notifications\Services\Notifications as NotificationService;
use Leantime\Domain\Projects\Repositories\Projects as ProjectRepository;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Tickets\Events\TicketAssigned;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Unit\TestCase;

/**
 * An import sends one summary per project instead of a notification per row.
 */
final class BulkNotificationsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<int, Notification> Notifications that were sent. */
    private array $sent = [];

    /** @var array<int, array{0: int, 1: string, 2: int}> notifyBatchMention() calls: person, message, project. */
    private array $mentionNotices = [];

    /** @var array<int, array<int, int>> Ticket ids of each stored-people lookup. */
    private array $peopleLookups = [];

    /** @var array<int, array<int, int>> To-do => its assignee and creator as saved. */
    private array $stored = [6 => [12, 13]];

    /** @var array<int, array<int, int>> Person => to-dos they already had a mention notice for. */
    private array $mentionedBefore = [];

    /** @var array<int, array<int, int>> Person => to-dos the last notice recorded. */
    private array $recordedFor = [];

    /** @var array<int, int> People who can't open the projects. */
    private array $outsiders = [];

    /** @var array<int, array{0: int, 1: int, 2: array<int, int>, 3: bool}> notifyBatch() calls: person, project, items, imported. */
    private array $assignmentNotices = [];

    private function bulk(string $actor = 'Ada', ?string $projectName = null): BulkNotifications
    {
        $this->sent = [];
        $this->mentionNotices = [];
        $this->assignmentNotices = [];
        session(['userdata.id' => 1, 'userdata.name' => $actor]);

        return new BulkNotifications(
            $this->make(Projects::class, [
                'notifyProjectUsers' => function (Notification $notification): void {
                    $this->sent[] = $notification;
                },
                'getProjectName' => fn ($id): string => $projectName ?? 'Project '.$id,
                'withProjectAccess' => fn (array $userIds, int $projectId): array => array_values(array_diff(array_unique($userIds), $this->outsiders)),
            ]),
            $this->make(TicketRepository::class, [
                // 3 new, 4 in progress, 5 "Don't report", 0 done, -1 archived (DONE type).
                'getStateLabels' => fn ($projectId = null): array => [
                    3 => ['statusType' => 'NEW'],
                    4 => ['statusType' => 'INPROGRESS'],
                    5 => ['statusType' => 'NONE'],
                    0 => ['statusType' => 'DONE'],
                    -1 => ['statusType' => 'DONE'],
                ],
            ]),
            $this->make(Language::class, [
                '__' => fn (string $index, string $default = ''): string => str_starts_with($index, 'email_notifications.import_closed_note') || str_starts_with($index, 'email_notifications.import_unfinished_note')
                    ? $index.'|%1$s'
                    : $index.'|%1$s|%2$s|%3$s',
            ]),
            // Assignee and creator of to-dos as saved.
            $this->make(ProjectRepository::class, [
                'getTicketsPeopleIds' => function (array $ticketIds): array {
                    $this->peopleLookups[] = $ticketIds;

                    return array_intersect_key($this->stored, array_flip($ticketIds));
                },
                'getTicketsAssignees' => fn (array $ticketIds): array => array_map(fn (array $people): int => (int) ($people[0] ?? 0), array_intersect_key($this->stored, array_flip($ticketIds))),
            ]),
            $this->make(NotificationService::class, [
                'notifyBatchMention' => function (int $userId, string $message, string $url, int $authorId, int $projectId, array $itemIds = []): void {
                    $this->mentionNotices[] = [$userId, $message, $projectId];
                    $this->recordedFor[$userId] = $itemIds;
                },
                'mentionedItems' => fn (string $module, array $userIds, array $itemIds): array => array_map(
                    fn (array $ids): array => array_values(array_intersect($ids, $itemIds)),
                    array_intersect_key($this->mentionedBefore, array_flip($userIds)),
                ),
            ]),
            $this->make(AssignmentNotifier::class, [
                'notifyBatch' => function (int $assigneeId, int $projectId, array $ticketIds, string $actorName, string $projectName, bool $imported = true): void {
                    $this->assignmentNotices[] = [$assigneeId, $projectId, $ticketIds, $imported];
                },
            ]),
        );
    }

    /**
     * @param  array<string, mixed>  $extra  More entity values (editorId, userId, collaborators).
     */
    private function saved(int $id, mixed $status, string $action = 'created', int $projectId = 9, string $type = 'task', array $extra = []): Notification
    {
        $notification = new Notification;
        $notification->module = 'tickets';
        $notification->action = $action;
        $notification->projectId = $projectId;
        $notification->entity = ['id' => $id, 'status' => $status, 'type' => $type, 'projectId' => $projectId] + $extra;

        return $notification;
    }

    private function assigned(int $ticketId, int $assigneeId): TicketAssigned
    {
        return new TicketAssigned(ticketId: $ticketId, projectId: 9, assigneeId: $assigneeId, previousAssigneeId: null, assignedToSelf: false);
    }

    public function test_an_import_sends_one_summary_that_counts_only_open_items(): void
    {
        $bulk = $this->bulk();
        // To-do 1 is saved assigned to 7, to-do 3 to 8; Ada (1) created both.
        $this->stored = [1 => [7, 1], 3 => [8, 1]];

        $bulk->hold(function (): void {
            $this->assertTrue(BulkNotifications::record($this->saved(1, 3)));
            $this->assertTrue(BulkNotifications::record($this->saved(2, 4)));
            $this->assertTrue(BulkNotifications::record($this->saved(3, 0)));
            $this->assertTrue(BulkNotifications::record($this->saved(4, -1)));
            $this->assertTrue(BulkNotifications::recordAssignment($this->assigned(1, 7)));
            $this->assertTrue(BulkNotifications::recordAssignment($this->assigned(3, 8)));
            $this->assertSame([], $this->sent, 'nothing is sent while the rows are saved');
        });

        $this->assertCount(1, $this->sent);
        $summary = $this->sent[0];
        $this->assertSame(9, $summary->projectId);
        $this->assertSame('email_notifications.import_todos_subject|Ada|2|Project 9', $summary->subject);
        $this->assertStringContainsString('email_notifications.import_closed_note|2', $summary->message);
        $this->assertSame([7], $summary->involvedUserIds, 'the assignee of an open item is involved; the assignee of a done one is not');
        $this->assertSame([], $summary->entity['collaborators'], 'assignees go through everyone\'s preferences, including the email switch');
        $this->assertFalse(BulkNotifications::isHolding());
    }

    public function test_people_the_batch_assigned_open_items_to_get_one_notice_each(): void
    {
        $bulk = $this->bulk();
        // As saved: 1 and 2 are Ben's (7), 3 is done, 4 is Ada's own, 5 ended with Cy (10),
        // 6 was unassigned again by a later row.
        $this->stored = [1 => [7, 1], 2 => [7, 1], 3 => [8, 1], 4 => [1, 1], 5 => [10, 1], 6 => [0, 1]];

        $bulk->hold(function (): void {
            foreach ([1 => 3, 2 => 4, 3 => 0, 4 => 3, 5 => 3, 6 => 3] as $id => $status) {
                BulkNotifications::record($this->saved($id, $status));
            }
            BulkNotifications::recordAssignment($this->assigned(1, 7));
            BulkNotifications::recordAssignment($this->assigned(2, 7));
            BulkNotifications::recordAssignment($this->assigned(3, 8));
            BulkNotifications::recordAssignment(new TicketAssigned(ticketId: 4, projectId: 9, assigneeId: 1, previousAssigneeId: null, assignedToSelf: true));
            BulkNotifications::recordAssignment($this->assigned(5, 9));
            BulkNotifications::recordAssignment($this->assigned(5, 10));
            BulkNotifications::recordAssignment($this->assigned(6, 11));
        });

        $this->assertSame([[7, 9, [1, 2], true], [10, 9, [5], true]], $this->assignmentNotices, 'one notice per person for the open items still theirs; none for a done item, their own, or one taken away again');
        $this->assertCount(1, $this->sent, 'and the summary as before');

        // A batch an assistant added says so.
        $bulk = $this->bulk();
        $bulk->hold(function (): void {
            BulkNotifications::record($this->saved(1, 3));
            BulkNotifications::recordAssignment($this->assigned(1, 7));
        }, BulkNotifications::ADDED);
        $this->assertSame([[7, 9, [1], false]], $this->assignmentNotices);
    }

    public function test_the_summary_names_what_its_open_items_are(): void
    {
        $bulk = $this->bulk();
        $this->stored = [];

        // Two open milestones and a done to-do.
        $bulk->hold(function (): void {
            BulkNotifications::record($this->saved(1, 3, type: 'milestone'));
            BulkNotifications::record($this->saved(2, 3, type: 'milestone'));
            BulkNotifications::record($this->saved(3, 0));
        });

        $this->assertStringStartsWith('email_notifications.import_milestones_subject|Ada|2|', $this->sent[0]->subject, 'milestones, not to-dos: the done to-do is in the closed note');
        $this->assertStringContainsString('email_notifications.import_closed_note_one|1', $this->sent[0]->message);
    }

    public function test_an_object_entity_is_read_and_a_notification_naming_no_item_is_sent_as_usual(): void
    {
        $bulk = $this->bulk();
        $this->stored = [];

        $bulk->hold(function (): void {
            // A ticket model as the entity: its id is read like an array's.
            $model = $this->saved(1, 3);
            $model->entity = (object) ['id' => 1, 'status' => 3, 'type' => 'task', 'projectId' => 9];
            $this->assertTrue(BulkNotifications::record($model));

            // No item id: nothing to summarise, so it is sent as usual instead of lost.
            $noItem = $this->saved(0, 3);
            $this->assertFalse(BulkNotifications::record($noItem));
        });

        $this->assertCount(1, $this->sent, 'the summary for the object entity');
    }

    public function test_names_in_the_summary_carry_no_markup(): void
    {
        // The email puts the message into its HTML as it is, so a name with a link or image in it
        // would become a link or image in everyone's email.
        $bulk = $this->bulk('Ada <img src="https://tracker.example/p.gif">', 'Q&A <a href="https://evil.example">Click</a>');

        $bulk->hold(function (): void {
            BulkNotifications::record($this->saved(1, 3));
        });

        $summary = $this->sent[0];
        foreach ([$summary->subject, $summary->message] as $text) {
            $this->assertStringNotContainsString('<', $text);
            $this->assertStringContainsString('Q&A Click', $text, 'plain text stays readable for push and chat');
        }
    }

    public function test_a_batch_an_assistant_added_is_worded_as_added_and_an_import_after_it_as_imported(): void
    {
        $bulk = $this->bulk();

        $bulk->hold(function (): void {
            BulkNotifications::record($this->saved(1, 3));
            BulkNotifications::record($this->saved(2, 4));
        }, BulkNotifications::ADDED);

        $this->assertSame('email_notifications.bulk_added_todos_subject|Ada|2|Project 9', $this->sent[0]->subject);
        $this->assertSame(BulkNotifications::ADDED, $this->sent[0]->action);

        $this->sent = [];
        $bulk->hold(function (): void {
            BulkNotifications::record($this->saved(3, 3));
        });
        $this->assertSame('email_notifications.import_todo_subject|Ada|1|Project 9', $this->sent[0]->subject);
    }

    public function test_mentioned_people_get_the_summary_and_one_notice_for_the_batch(): void
    {
        $bulk = $this->bulk();
        $mention = fn (int $userId): string => '<p>Ask <a data-tagged-user-id="'.$userId.'">@someone</a></p>';

        $bulk->hold(function () use ($mention): void {
            BulkNotifications::record($this->saved(1, 3, extra: ['description' => $mention(8)]));
            BulkNotifications::record($this->saved(2, 4, extra: ['description' => $mention(8).$mention(9)]));
            // Done, so no summary for it, but Eve was still mentioned.
            BulkNotifications::record($this->saved(3, 0, extra: ['description' => $mention(8)]));
            // Mentioning yourself is no news.
            BulkNotifications::record($this->saved(4, 3, extra: ['description' => $mention(1)]));
        });

        $summary = $this->sent[0];
        $this->assertContains(8, $summary->involvedUserIds, 'a mentioned person gets the summary even with "My work"');
        $this->assertContains(9, $summary->entity['collaborators'], 'and passes every filter');
        $this->assertSame([
            [8, 'email_notifications.import_mentioned|Ada|3|Project 9', 9],
            [9, 'email_notifications.import_mentioned_one|Ada|1|Project 9', 9],
        ], $this->mentionNotices, 'one notice per person, counting every to-do that mentions them');
    }

    public function test_people_mentioned_who_cant_open_the_project_hear_nothing_about_it(): void
    {
        $bulk = $this->bulk();
        // Person 10 isn't on this private project's team.
        $this->outsiders = [10];
        $mention = fn (int $userId): string => '<p>Ask <a data-tagged-user-id="'.$userId.'">@someone</a></p>';

        $bulk->hold(function () use ($mention): void {
            BulkNotifications::record($this->saved(1, 3, extra: ['description' => $mention(8).$mention(10)]));
        });

        $summary = $this->sent[0];
        $this->assertNotContains(10, $summary->entity['collaborators'], 'the summary names the project: not for them');
        $this->assertNotContains(10, $summary->involvedUserIds);
        $this->assertContains(8, $summary->entity['collaborators']);
        $this->assertSame([[8, 'email_notifications.import_mentioned_one|Ada|1|Project 9', 9]], $this->mentionNotices, 'and no mention notice');
        $this->outsiders = [];
    }

    public function test_a_mention_counts_only_in_the_project_the_item_ends_in(): void
    {
        $bulk = $this->bulk();

        $bulk->hold(function (): void {
            // Eve is mentioned while to-do 1 is in project 9; a later row moves it to project 10
            // and no longer mentions her.
            BulkNotifications::record($this->saved(1, 3, 'updated', 9, extra: ['description' => '<a data-tagged-user-id="8">@Eve</a>', 'collaborators' => [8]]));
            BulkNotifications::record($this->saved(1, 3, 'updated', 10, extra: ['description' => 'No mention']));
        });

        $this->assertSame([], $this->mentionNotices, 'Eve is not told about project 10');
        $this->assertNotContains(8, $this->sent[0]->involvedUserIds);
        $this->assertNotContains(8, $this->sent[0]->entity['collaborators'], 'nor let past its filters');
    }

    public function test_people_already_told_about_a_to_do_are_not_told_again(): void
    {
        $bulk = $this->bulk();
        // Eve had a mention notice for to-do 1 (an earlier import or an ordinary edit).
        $this->mentionedBefore = [8 => [1]];
        $mention = '<a data-tagged-user-id="8">@Eve</a>';

        $bulk->hold(function () use ($mention): void {
            BulkNotifications::record($this->saved(1, 3, 'updated', extra: ['description' => $mention]));
            BulkNotifications::record($this->saved(2, 3, extra: ['description' => $mention]));
        });
        $this->assertSame([[8, 'email_notifications.import_mentioned_one|Ada|1|Project 9', 9]], $this->mentionNotices, 'only the new to-do counts');
        $this->assertSame([2], $this->recordedFor[8], 'and it is recorded, so the next import finds it');

        // Importing the same file again: nothing new to tell her.
        $this->mentionedBefore = [8 => [1, 2]];
        $bulk = $this->bulk();
        $bulk->hold(function () use ($mention): void {
            BulkNotifications::record($this->saved(1, 3, 'updated', extra: ['description' => $mention]));
            BulkNotifications::record($this->saved(2, 3, 'updated', extra: ['description' => $mention]));
        });
        $this->assertSame([], $this->mentionNotices);
    }

    public function test_a_batch_of_done_items_still_tells_the_people_mentioned(): void
    {
        $bulk = $this->bulk();

        $bulk->hold(function (): void {
            BulkNotifications::record($this->saved(1, 0, extra: ['description' => '<a data-tagged-user-id="8">@Eve</a>']));
        }, BulkNotifications::ADDED);

        $this->assertSame([], $this->sent);
        $this->assertSame([[8, 'email_notifications.bulk_added_mentioned_one|Ada|1|Project 9', 9]], $this->mentionNotices);
    }

    public function test_items_in_a_dont_report_status_count_as_open(): void
    {
        $bulk = $this->bulk();

        $bulk->hold(function (): void {
            // "Don't report" is neither done nor archived.
            BulkNotifications::record($this->saved(1, 5));
            BulkNotifications::record($this->saved(2, 5));
        });

        $this->assertCount(1, $this->sent, 'a batch of them still gets a summary');
        $this->assertSame('email_notifications.import_todos_subject|Ada|2|Project 9', $this->sent[0]->subject);
        $this->assertStringNotContainsString('import_closed_note', $this->sent[0]->message, 'and none is described as finished');
    }

    public function test_the_summary_reaches_the_assignee_as_saved_not_an_earlier_one(): void
    {
        $bulk = $this->bulk();
        // As saved after the batch: to-do 1 unassigned, to-do 2 assigned to Ada herself, to-do
        // 3 reassigned to 9. Each was created by 13.
        $this->stored = [1 => [13], 2 => [1, 13], 3 => [9, 13]];

        $bulk->hold(function (): void {
            // Assigned to 7 in project 9, then moved to project 10 and unassigned.
            BulkNotifications::record($this->saved(1, 3, 'updated', 9, extra: ['editorId' => 7]));
            BulkNotifications::recordAssignment($this->assigned(1, 7));
            BulkNotifications::record($this->saved(1, 3, 'updated', 10, extra: ['editorId' => '']));
            // Assigned to 7, then moved to project 10 and assigned to Ada, who is importing.
            BulkNotifications::record($this->saved(2, 3, 'updated', 9, extra: ['editorId' => 7]));
            BulkNotifications::recordAssignment($this->assigned(2, 7));
            BulkNotifications::record($this->saved(2, 3, 'updated', 10, extra: ['editorId' => 1]));
            BulkNotifications::recordAssignment(new TicketAssigned(ticketId: 2, projectId: 10, assigneeId: 1, previousAssigneeId: 7, assignedToSelf: true));
            // Assigned to 8, then to 9, in the same project.
            BulkNotifications::record($this->saved(3, 3, 'updated', 10, extra: ['editorId' => 8]));
            BulkNotifications::recordAssignment($this->assigned(3, 8));
            BulkNotifications::record($this->saved(3, 3, 'updated', 10, extra: ['editorId' => 9]));
            BulkNotifications::recordAssignment($this->assigned(3, 9));
        });

        $this->assertCount(1, $this->sent);
        $ids = $this->sent[0]->involvedUserIds;
        sort($ids);
        $this->assertSame([9, 13], $ids, 'neither 7 nor 8 is involved any more');
    }

    public function test_each_batch_carries_its_own_identity_and_no_item_id(): void
    {
        $bulk = $this->bulk();
        $bulk->hold(fn (): bool => BulkNotifications::record($this->saved(1, 3)));
        $bulk->hold(fn (): bool => BulkNotifications::record($this->saved(2, 3)));

        $this->assertCount(2, $this->sent);
        $this->assertSame($this->sent[0]->subject, $this->sent[1]->subject, 'the same wording');
        $this->assertNull($this->sent[0]->entity['id']);
        $this->assertNull($this->sent[1]->entity['id']);
        $this->assertNotSame('', $this->sent[0]->entity['batchId']);
        $this->assertNotSame($this->sent[0]->entity['batchId'], $this->sent[1]->entity['batchId'], 'so the second push is not taken for a repeat');
    }

    public function test_an_import_of_only_done_or_archived_items_sends_nothing(): void
    {
        $bulk = $this->bulk();

        $bulk->hold(function (): void {
            BulkNotifications::record($this->saved(1, 0));
            BulkNotifications::record($this->saved(2, -1));
        });

        $this->assertSame([], $this->sent);
    }

    public function test_each_project_gets_its_own_summary_and_an_item_counts_once(): void
    {
        $bulk = $this->bulk();

        $bulk->hold(function (): void {
            BulkNotifications::record($this->saved(1, 3));
            // Updated in the same import without a status: still one open item.
            BulkNotifications::record($this->saved(1, null, 'updated'));
            BulkNotifications::record($this->saved(5, 3, 'created', 10, 'milestone'));
        });

        $this->assertCount(2, $this->sent);
        $this->assertSame('email_notifications.import_todo_subject|Ada|1|Project 9', $this->sent[0]->subject);
        $this->assertSame('email_notifications.import_milestone_subject|Ada|1|Project 10', $this->sent[1]->subject);
    }

    public function test_an_item_moved_to_another_project_counts_once_in_the_project_it_ends_in(): void
    {
        $bulk = $this->bulk();

        $bulk->hold(function (): void {
            // Two rows update to-do 1: first into project 9, then into project 10.
            BulkNotifications::record($this->saved(1, 3, 'updated', 9));
            BulkNotifications::record($this->saved(1, null, 'updated', 10));
            BulkNotifications::record($this->saved(2, 4, 'created', 9));
        });

        $subjects = array_map(fn (Notification $summary): string => $summary->subject, $this->sent);
        sort($subjects);
        // Project 9 counts only to-do 2; to-do 1 counts in project 10 alone.
        $this->assertSame([
            'email_notifications.import_todo_subject|Ada|1|Project 10',
            'email_notifications.import_todo_subject|Ada|1|Project 9',
        ], $subjects);
    }

    public function test_the_summary_is_about_no_single_item_and_one_item_reads_singular(): void
    {
        $bulk = $this->bulk();

        $bulk->hold(function (): void {
            BulkNotifications::record($this->saved(9, 3));
            BulkNotifications::record($this->saved(10, 0));
        });

        $summary = $this->sent[0];
        // Not under the project's id (9), which is also to-do 9's.
        $this->assertArrayHasKey('id', $summary->entity);
        $this->assertNull($summary->entity['id']);
        $this->assertSame('email_notifications.import_todo_subject|Ada|1|Project 9', $summary->subject);
        $this->assertStringContainsString('email_notifications.import_closed_note_one|1', $summary->message);
    }

    public function test_outside_an_import_and_for_other_modules_notifications_are_sent_as_usual(): void
    {
        $bulk = $this->bulk();

        $this->assertFalse(BulkNotifications::record($this->saved(1, 3)));
        $this->assertFalse(BulkNotifications::recordAssignment($this->assigned(1, 7)));

        $bulk->hold(function (): void {
            $project = new Notification;
            $project->module = 'projects';
            $project->projectId = 9;
            $this->assertFalse(BulkNotifications::record($project));
        });
    }

    public function test_nested_holds_send_once_and_a_failed_import_still_sends_what_was_saved(): void
    {
        $bulk = $this->bulk();

        try {
            $bulk->hold(function () use ($bulk): never {
                $bulk->hold(fn (): bool => BulkNotifications::record($this->saved(1, 3)));
                $this->assertSame([], $this->sent, 'the inner hold does not send');

                throw new \RuntimeException('row 2 failed');
            });
            $this->fail('the exception is passed on');
        } catch (\RuntimeException $e) {
            $this->assertSame('row 2 failed', $e->getMessage());
        }

        $this->assertCount(1, $this->sent);
        $this->assertFalse(BulkNotifications::isHolding());
    }

    public function test_the_people_of_open_items_are_involved_and_collaborators_keep_their_bypass(): void
    {
        $bulk = $this->bulk();
        $this->peopleLookups = [];
        // As saved: to-do 1 assigned to 5 and created by Ada (1), to-do 6 assigned to 12 and
        // created by 13, to-do 7 assigned to 14.
        $this->stored = [1 => [5, 1], 6 => [12, 13], 7 => [14]];

        $bulk->hold(function (): void {
            // Added by Ada (1), assigned to 5, with collaborator 11.
            BulkNotifications::record($this->saved(1, 3, 'created', 9, 'task', ['editorId' => 5, 'userId' => 1, 'collaborators' => [11]]));
            // Updated: updateTicket() sends the assignee but never the creator.
            BulkNotifications::record($this->saved(6, 4, 'updated', 9, 'task', ['editorId' => 12]));
            // Done: its people are not involved.
            BulkNotifications::record($this->saved(7, 0, 'created', 9, 'task', ['editorId' => 14, 'collaborators' => [15]]));
        });

        $summary = $this->sent[0];
        $ids = $summary->involvedUserIds;
        sort($ids);
        $this->assertSame([5, 11, 12, 13], $ids, 'the author is not involved in their own import');
        $this->assertSame([11], $summary->entity['collaborators']);
        $this->assertSame([[1, 6]], $this->peopleLookups, 'the open items\' people are read as saved, in one lookup');
    }

    public function test_stored_people_of_many_updated_items_are_read_in_one_lookup(): void
    {
        $this->bulk()->hold(function (): void {
            foreach (range(100, 599) as $id) {
                BulkNotifications::record($this->saved($id, 4, 'updated', 9, 'task', ['editorId' => 5]));
            }
        });

        $this->assertCount(1, $this->sent);
        $this->assertCount(1, $this->peopleLookups, 'one lookup for the project, not one per item');
        $this->assertCount(500, $this->peopleLookups[0]);
    }

    public function test_the_summary_says_how_many_to_dos_still_need_a_skipped_value(): void
    {
        $bulk = $this->bulk();
        $this->stored = [];

        $bulk->hold(function (): void {
            BulkNotifications::record($this->saved(1, 3));
            BulkNotifications::record($this->saved(2, 3));
            BulkNotifications::record($this->saved(3, 3));
            BulkNotifications::recordUnfinished(1, 9);
            BulkNotifications::recordUnfinished(2, 9);
            // The same to-do again counts once; a later row that gave the value clears it.
            BulkNotifications::recordUnfinished(1, 9);
            BulkNotifications::recordUnfinished(3, 9);
            BulkNotifications::recordUnfinished(3, 0);
        });

        $this->assertStringContainsString('email_notifications.import_unfinished_note|2', $this->sent[0]->message);

        // Not holding: nothing is counted, and the next summary doesn't inherit it.
        BulkNotifications::recordUnfinished(4, 9);
        $this->bulk()->hold(fn (): bool => BulkNotifications::record($this->saved(3, 3)));
        $this->assertStringNotContainsString('import_unfinished_note', $this->sent[0]->message);
    }
}
