<?php

namespace Unit\app\Domain\Connector\Services;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Language;
use Leantime\Domain\Connector\Services\Connector;
use Leantime\Domain\Connector\Services\ReviewFixes;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Users\Services\Users;
use Unit\TestCase;

/**
 * Choices on the check step that change every row with the same value.
 */
final class ReviewFixesTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /**
     * @param  bool  $canCreateProjects  Whether the person importing may create projects.
     */
    private function fixes(bool $canCreateProjects = false): ReviewFixes
    {
        return new ReviewFixes(
            $this->make(Users::class, ['getAll' => fn (): array => [
                ['id' => 2, 'firstname' => 'Ben', 'lastname' => 'Ortiz', 'username' => 'ben@example.com'],
                // No name: shown by email address, not as a blank option.
                ['id' => 3, 'firstname' => '', 'lastname' => '', 'username' => 'ops@example.com'],
            ]]),
            $this->make(Projects::class, ['getAllProjects' => fn (): array => [['id' => 9, 'name' => 'Website']]]),
            $this->make(Tickets::class, [
                'getPriorityLabels' => fn (): array => ['1' => 'Critical', '2' => 'High'],
                'getTicketTypes' => fn (): array => ['task', 'subtask', 'story', 'bug'],
                'getEffortLabels' => fn (): array => ['1' => 'XS', '2' => 'S', '3' => 'M', '5' => 'L'],
            ]),
            $this->make(Language::class, ['__' => fn (string $key): string => match ($key) {
                'label.import_fix_value' => '"%1$s" in %2$s',
                'label.import_fix_empty' => 'Empty %s',
                'label.import_project_create' => 'Create "%s"',
                default => $key,
            }]),
            $this->make(PermissionService::class, ['currentUserCan' => fn (): bool => $canCreateProjects]),
        );
    }

    public function test_a_choice_changes_every_row_with_that_value_and_an_undone_choice_is_dropped(): void
    {
        $fixes = $this->fixes();
        $chosen = $fixes->fromRequest(['fixes' => [
            'a' => ['column' => 'Owner', 'from' => 'Zed Nobody', 'to' => 'ben@example.com'],
            'b' => ['column' => 'Due', 'from' => '', 'to' => '12/24/2026'],
            'c' => ['column' => 'Priority', 'from' => 'Urgent', 'to' => ''],
        ]]);

        $this->assertCount(2, $chosen, 'a choice left at Choose… changes nothing');

        $rows = $fixes->apply([
            ['Owner' => 'Zed Nobody', 'Due' => '', 'Priority' => 'Urgent'],
            ['Owner' => ' Zed Nobody ', 'Due' => '2026-12-01', 'Priority' => 'Low'],
            ['Owner' => 'Ada', 'Due' => '', 'Priority' => 'Urgent'],
        ], $chosen);
        $this->assertSame(['ben@example.com', 'ben@example.com', 'Ada'], array_column($rows, 'Owner'));
        $this->assertSame(['12/24/2026', '2026-12-01', '12/24/2026'], array_column($rows, 'Due'));

        $undone = $fixes->fromRequest(['fixes' => [
            'a' => ['column' => 'Owner', 'from' => 'Zed Nobody', 'to' => 'ben@example.com'],
        ], 'undoFix' => ReviewFixes::fixKey('Owner', 'Zed Nobody')]);
        $this->assertSame([], $undone);
    }

    public function test_choices_match_the_file_values_so_they_cannot_overwrite_each_other(): void
    {
        $fixes = $this->fixes();
        $chosen = $fixes->fromRequest(['fixes' => [
            'a' => ['column' => 'Owner', 'from' => 'Zed Nobody', 'to' => ReviewFixes::EMPTY],
            'b' => ['column' => 'Owner', 'from' => '', 'to' => 'ben@example.com'],
            'c' => ['column' => 'Priority', 'from' => 'Urgent', 'to' => 'High'],
            'd' => ['column' => 'Priority', 'from' => 'High', 'to' => '1'],
        ]]);

        $rows = $fixes->apply([
            ['Owner' => 'Zed Nobody', 'Priority' => 'Urgent'],
            ['Owner' => '', 'Priority' => 'High'],
        ], $chosen);

        $this->assertSame([ReviewFixes::EMPTY, 'ben@example.com'], array_column($rows, 'Owner'), 'Zed stays unassigned; only the empty cell gets Ben');
        $this->assertSame(['High', '1'], array_column($rows, 'Priority'), 'Urgent becomes High, not Critical');

        // Leaving empty cells empty changes nothing.
        $rows = $fixes->apply([['Owner' => '']], ['x' => ['column' => 'Owner', 'from' => '', 'to' => ReviewFixes::EMPTY]]);
        $this->assertSame('', $rows[0]['Owner']);
    }

    public function test_an_answer_for_empty_cells_is_for_new_rows_only(): void
    {
        $fixes = $this->fixes();
        $chosen = $fixes->fromRequest(['fixes' => [
            'p' => ['column' => 'Project', 'from' => '', 'to' => 'Website'],
            'o' => ['column' => 'Owner', 'from' => '', 'to' => 'ben@example.com'],
            'z' => ['column' => 'Owner', 'from' => 'Zed Nobody', 'to' => 'ben@example.com'],
        ]]);
        $fields = [['sourceField' => 'ID', 'leantimeField' => 'id'], ['sourceField' => 'Project', 'leantimeField' => 'projectName'], ['sourceField' => 'Owner', 'leantimeField' => 'editorId']];

        $rows = $fixes->apply([
            ['ID' => '', 'Project' => '', 'Owner' => ''],
            ['ID' => '12', 'Project' => '', 'Owner' => ''],
            ['ID' => '13', 'Project' => '', 'Owner' => 'Zed Nobody'],
        ], $chosen, $fields);

        $this->assertSame(['Website', '', ''], array_column($rows, 'Project'), 'an update with an empty Project cell stays in its project');
        $this->assertSame(['ben@example.com', '', 'ben@example.com'], array_column($rows, 'Owner'), 'and keeps its person; a value the file names still changes');

        // The count of empty cells to fill is of new rows too.
        $choices = $fixes->choices('tickets', $fields, [
            ['ID' => '', 'Project' => 'Website', 'Owner' => ''],
            ['ID' => '12', 'Project' => 'Website', 'Owner' => ''],
        ], [], [], ['editorId' => ['name' => 'Assigned To']]);
        $this->assertSame([1], array_column($choices['open'], 'rows'));
    }

    public function test_the_project_of_rows_without_one_is_a_question_not_an_optional_fill(): void
    {
        $fields = [['sourceField' => 'Project', 'leantimeField' => 'projectName']];
        $applied = [ReviewFixes::fixKey('Project', '') => ['column' => 'Project', 'from' => '', 'to' => 'Website']];

        $choices = $this->fixes()->choices('tickets', $fields, [['Project' => '']], [], $applied, ['projectName' => ['name' => 'Project']]);

        $this->assertSame(['project', false], [$choices['applied'][0]['kind'], $choices['applied'][0]['optional']], 'it counts as an answered question, and Ready lists it');
    }

    public function test_a_choice_whose_result_has_a_problem_is_offered_again_for_the_file_value(): void
    {
        $fixes = $this->fixes();
        $fields = [['sourceField' => 'Owner', 'leantimeField' => 'editorId']];
        $raw = [['Owner' => 'Zed Nobody'], ['Owner' => 'Zed Nobody'], ['Owner' => 'ben@example.com']];
        $zed = ReviewFixes::fixKey('Owner', 'Zed Nobody');
        $applied = [$zed => ['column' => 'Owner', 'from' => 'Zed Nobody', 'to' => 'ben@example.com']];
        // Ben isn't on the project's team: rows 2 and 3 have him because of the choice, row 4 from the file.
        $fixable = ['Owner' => ['notification.import_row_assignee_not_on_team' => ['ben@example.com' => [2, 3, 4]]]];

        $choices = $fixes->choices('tickets', $fields, $raw, $fixable, $applied, ['editorId' => ['name' => 'Assigned To']]);
        $open = array_column($choices['open'], null, 'label');

        $this->assertSame(['"Zed Nobody" in Assigned To', '"ben@example.com" in Assigned To'], array_keys($open));
        $this->assertSame([$zed, 'Zed Nobody', 2], [$open['"Zed Nobody" in Assigned To']['key'], $open['"Zed Nobody" in Assigned To']['from'], $open['"Zed Nobody" in Assigned To']['rows']]);
        $this->assertSame(1, $open['"ben@example.com" in Assigned To']['rows']);
        $this->assertTrue($choices['applied'][0]['replaced']);
        $this->assertSame('Ben Ortiz', $open['"Zed Nobody" in Assigned To']['chosen'], 'the choice says what was chosen before');
        $this->assertNull($open['"ben@example.com" in Assigned To']['chosen']);

        // A new choice replaces the earlier one; one left at Choose… keeps it.
        $posted = ['fixes' => [$zed => $applied[$zed]]];
        $this->assertSame('chloe@example.com', $fixes->fromRequest($posted + ['choose' => [$zed => ['column' => 'Owner', 'from' => 'Zed Nobody', 'to' => 'chloe@example.com']]])[$zed]['to']);
        $this->assertSame('ben@example.com', $fixes->fromRequest($posted + ['choose' => [$zed => ['column' => 'Owner', 'from' => 'Zed Nobody', 'to' => '']]])[$zed]['to']);

        $rows = $fixes->apply($raw, $fixes->fromRequest($posted + ['choose' => [$zed => ['column' => 'Owner', 'from' => 'Zed Nobody', 'to' => 'chloe@example.com']]]));
        $this->assertSame(['chloe@example.com', 'chloe@example.com', 'ben@example.com'], array_column($rows, 'Owner'));
    }

    public function test_choices_are_offered_per_problem_value_and_for_empty_assignees_and_due_dates(): void
    {
        $fields = [
            ['sourceField' => 'Owner', 'leantimeField' => 'editorId'],
            ['sourceField' => 'Priority', 'leantimeField' => 'priority'],
            ['sourceField' => 'Due', 'leantimeField' => 'dateToFinish'],
        ];
        $raw = [
            ['Owner' => 'Zed Nobody', 'Priority' => 'Urgent', 'Due' => ''],
            ['Owner' => 'Zed Nobody', 'Priority' => 'Urgent', 'Due' => ''],
            ['Owner' => '', 'Priority' => 'High', 'Due' => '2026-12-01'],
        ];
        $fixable = [
            'Owner' => ['notification.import_row_unknown_person' => ['Zed Nobody' => [2, 3]]],
            'Priority' => ['notification.import_row_invalid_priority' => ['Urgent' => [2, 3]]],
        ];
        $names = ['editorId' => ['name' => 'Assigned To'], 'priority' => ['name' => 'Priority'], 'dateToFinish' => ['name' => 'Due Date']];

        $choices = $this->fixes()->choices('tickets', $fields, $raw, $fixable, [], $names);
        $open = array_column($choices['open'], null, 'label');

        $this->assertSame(['"Zed Nobody" in Assigned To', '"Urgent" in Priority', 'Empty Assigned To', 'Empty Due Date'], array_keys($open));
        $this->assertSame(2, $open['"Zed Nobody" in Assigned To']['rows']);
        // No "Leave unassigned" option: Skip for now does that, and lists the to-dos to finish.
        $this->assertSame(['ben@example.com' => 'Ben Ortiz', 'ops@example.com' => 'ops@example.com'], $open['"Zed Nobody" in Assigned To']['options']);
        $this->assertSame(ReviewFixes::EMPTY, $open['"Zed Nobody" in Assigned To']['skip']);
        $this->assertFalse($open['"Zed Nobody" in Assigned To']['optional']);
        $this->assertSame(['1' => 'Critical', '2' => 'High'], $open['"Urgent" in Priority']['options']);
        $this->assertSame(['ben@example.com' => 'Ben Ortiz', 'ops@example.com' => 'ops@example.com'], $open['Empty Assigned To']['options'], 'empty cells are already unassigned');
        $this->assertSame(['date', 2], [$open['Empty Due Date']['kind'], $open['Empty Due Date']['rows']]);
        // Filling empty cells is optional (Customize offers it), and has nothing to skip.
        $this->assertTrue($open['Empty Due Date']['optional']);
        $this->assertTrue($open['Empty Assigned To']['optional']);
        $this->assertNull($open['Empty Assigned To']['skip']);

        // A choice already made is listed with what it changed to, and not offered again.
        $applied = ['k' => ['column' => 'Due', 'from' => '', 'to' => '12/24/2026']];
        $choices = $this->fixes()->choices('tickets', $fields, $raw, [], [ReviewFixes::fixKey('Due', '') => $applied['k']], $names);
        $this->assertSame(['Empty Assigned To'], array_column($choices['open'], 'label'));
        $this->assertSame(['Empty Due Date', '12/24/2026'], [$choices['applied'][0]['label'], $choices['applied'][0]['toLabel']]);
    }

    public function test_a_person_question_offers_the_team_and_adds_others_only_for_people_who_may(): void
    {
        $fixes = fn (bool $mayEditProjects): ReviewFixes => new ReviewFixes(
            $this->make(Users::class, ['getAll' => fn (): array => [
                ['id' => 2, 'firstname' => 'Ben', 'lastname' => 'Ortiz', 'username' => 'ben@example.com', 'role' => 20],
                ['id' => 4, 'firstname' => 'Zed', 'lastname' => 'Nobody', 'username' => 'zed@example.com', 'role' => 20],
                ['id' => 5, 'firstname' => 'Amy', 'lastname' => 'Lin', 'username' => 'amy@example.com', 'role' => 20],
            ]]),
            // Only Ben is on the Website team (project 9).
            $this->make(Projects::class, ['getUsersWithAccessToProject' => fn (int $projectId): array => $projectId === 9 ? [['username' => 'ben@example.com']] : []]),
            $this->make(Tickets::class),
            $this->make(Language::class, ['__' => fn (string $key): string => match ($key) {
                'label.import_fix_value' => '"%1$s" in %2$s',
                'label.import_person_add_to_team' => '%s (joins the team)',
                default => $key,
            }]),
            $this->make(PermissionService::class, ['currentUserCan' => fn (): bool => $mayEditProjects]),
        );
        $fields = [['sourceField' => 'Owner', 'leantimeField' => 'editorId']];
        $raw = [['Owner' => 'Zed Nobody'], ['Owner' => 'Zed Nobody']];
        $fixable = ['Owner' => ['notification.import_row_assignee_not_on_team' => ['Zed Nobody' => [2, 3]]]];
        $names = ['editorId' => ['name' => 'Assigned To']];
        $inWebsite = [['projectId' => 9], ['projectId' => 9]];

        $open = $fixes(true)->choices('tickets', $fields, $raw, $fixable, [], $names, $inWebsite)['open'][0];
        $this->assertSame([
            'ben@example.com' => 'Ben Ortiz',
            Connector::ADD_TO_TEAM.'zed@example.com' => 'Zed Nobody (joins the team)',
            Connector::ADD_TO_TEAM.'amy@example.com' => 'Amy Lin (joins the team)',
        ], $open['options'], 'the team first; then the person the file names, whom the import adds to the team; then the others');
        $this->assertFalse($open['teamOnly']);

        $open = $fixes(false)->choices('tickets', $fields, $raw, $fixable, [], $names, $inWebsite)['open'][0];
        $this->assertSame(['ben@example.com' => 'Ben Ortiz'], $open['options'], 'someone who may not edit projects is offered the team only');
        $this->assertTrue($open['teamOnly'], 'and the question says so');

        // Rows going into a project the import creates (below 0): everyone, as before.
        $open = $fixes(false)->choices('tickets', $fields, $raw, $fixable, [], $names, [['projectId' => -1], ['projectId' => -1]])['open'][0];
        $this->assertCount(3, $open['options']);
        $this->assertFalse($open['teamOnly']);

        // A choice made: Ready and Customize name who joins the team.
        $chosen = ['column' => 'Owner', 'from' => 'Zed Nobody', 'to' => Connector::ADD_TO_TEAM.'zed@example.com'];
        $applied = $fixes(true)->choices('tickets', $fields, $raw, [], [ReviewFixes::fixKey('Owner', 'Zed Nobody') => $chosen], $names, $inWebsite)['applied'][0];
        $this->assertSame('Zed Nobody (joins the team)', $applied['toLabel']);
    }

    public function test_a_person_question_offers_who_fits_every_row_the_answer_changes(): void
    {
        $userCalls = 0;
        $fixes = new ReviewFixes(
            $this->make(Users::class, ['getAll' => function () use (&$userCalls): array {
                $userCalls++;

                return [
                    ['id' => 2, 'firstname' => 'Ben', 'lastname' => 'Ortiz', 'username' => 'ben@example.com', 'role' => 20],
                    ['id' => 5, 'firstname' => 'Amy', 'lastname' => 'Lin', 'username' => 'amy@example.com', 'role' => 20],
                    ['id' => 7, 'firstname' => 'Ada', 'lastname' => 'Park', 'username' => 'ada@example.com', 'role' => 50],
                ];
            }]),
            // Ben is on project A (9) only, Amy on project B (11) only; Ada is an admin.
            $this->make(Projects::class, ['getUsersWithAccessToProject' => fn (int $projectId): array => match ($projectId) {
                9 => [['username' => 'ben@example.com']],
                11 => [['username' => 'amy@example.com']],
                default => [],
            }]),
            $this->make(Tickets::class),
            $this->make(Language::class, ['__' => fn (string $key): string => match ($key) {
                'label.import_fix_value' => '"%1$s" in %2$s',
                'label.import_person_add_to_team' => '%s (joins the team)',
                default => $key,
            }]),
            $this->make(PermissionService::class, ['currentUserCan' => fn (): true => true]),
        );
        $fields = [['sourceField' => 'Owner', 'leantimeField' => 'editorId']];
        // Ben's row in A is fine; only his row in B is flagged, but the answer changes both.
        $raw = [['Owner' => 'Ben Ortiz'], ['Owner' => 'Ben Ortiz']];
        $fixable = ['Owner' => ['notification.import_row_assignee_not_on_team' => ['Ben Ortiz' => [3]]]];

        $open = $fixes->choices('tickets', $fields, $raw, $fixable, [], ['editorId' => ['name' => 'Assigned To']], [['projectId' => 9], ['projectId' => 11]])['open'][0];

        $this->assertSame([
            'ada@example.com' => 'Ada Park',
            Connector::ADD_TO_TEAM.'ben@example.com' => 'Ben Ortiz (joins the team)',
            Connector::ADD_TO_TEAM.'amy@example.com' => 'Amy Lin (joins the team)',
        ], $open['options'], 'only the admin fits both rows as they are; Amy joins the team like Ben');
        $this->assertSame(1, $userCalls, 'the people are loaded once, not again for each project');
    }

    public function test_rows_that_become_milestones_are_counted_as_milestones(): void
    {
        $fields = [['sourceField' => 'Board', 'leantimeField' => 'projectName']];
        // A board's list that becomes a milestone, and two cards.
        $raw = [
            ['Board' => 'Herb garden', Connector::ROW_KIND => 'milestone'],
            ['Board' => 'Herb garden', Connector::ROW_KIND => 'todo'],
            ['Board' => 'Herb garden'],
        ];
        $fixable = ['Board' => ['notification.import_row_unknown_project' => ['Herb garden' => [2, 3, 4]]]];

        $open = $this->fixes()->choices('tickets', $fields, $raw, $fixable, [], ['projectName' => ['name' => 'Project']])['open'];

        $this->assertSame([3, 1], [$open[0]['rows'], $open[0]['milestones']], '2 to-dos and 1 milestone, not 3 to-dos');
    }

    public function test_an_effort_leantime_has_no_size_for_is_a_choice_of_sizes(): void
    {
        $fields = [['sourceField' => 'Story Points', 'leantimeField' => 'storypoints']];
        $fixable = ['Story Points' => ['notification.import_row_invalid_effort' => ['4' => [2, 3]]]];

        $choices = $this->fixes()->choices('tickets', $fields, [['Story Points' => '4'], ['Story Points' => '4']], $fixable, [], ['storypoints' => ['name' => 'Effort']]);

        $this->assertSame('"4" in Effort', $choices['open'][0]['label']);
        $this->assertSame(['1' => 'XS', '2' => 'S', '3' => 'M', '5' => 'L'], $choices['open'][0]['options']);
    }

    public function test_skip_for_now_saves_the_skip_value_and_marks_the_rows(): void
    {
        $fixes = $this->fixes();
        $chosen = $fixes->fromRequest(['choose' => [
            'a' => ['column' => 'Owner', 'from' => 'Zed Nobody', 'to' => ReviewFixes::EMPTY, 'skipped' => '1'],
            'b' => ['column' => 'Status', 'from' => 'Waiting', 'to' => 'kind:new', 'skipped' => '1'],
            'c' => ['column' => 'Priority', 'from' => 'Urgent', 'to' => '2'],
        ]]);

        $this->assertTrue($chosen[ReviewFixes::fixKey('Owner', 'Zed Nobody')]['skipped']);
        $this->assertArrayNotHasKey('skipped', $chosen[ReviewFixes::fixKey('Priority', 'Urgent')]);

        $rows = $fixes->apply([
            ['Owner' => 'Zed Nobody', 'Status' => 'Waiting', 'Priority' => 'Urgent'],
            ['Owner' => 'Ada', 'Status' => 'Waiting', 'Priority' => 'Low'],
            ['Owner' => 'Ada', 'Status' => 'Done', 'Priority' => 'Urgent'],
        ], $chosen);

        $this->assertSame(['Owner', 'Status'], explode(Connector::SKIPPED_SEPARATOR, $rows[0][Connector::SKIPPED]));
        $this->assertSame('Status', $rows[1][Connector::SKIPPED]);
        $this->assertArrayNotHasKey(Connector::SKIPPED, $rows[2], 'a chosen value is no skip');
        $this->assertSame([ReviewFixes::EMPTY, 'kind:new', '2'], [$rows[0]['Owner'], $rows[0]['Status'], $rows[0]['Priority']]);
        $this->assertSame(['Owner' => 'Zed Nobody', 'Status' => 'Waiting'], $rows[0][Connector::SKIPPED_FROM], 'what the file said, for the to-do\'s description');
    }

    public function test_a_column_called_0_can_be_skipped_too(): void
    {
        $fixes = $this->fixes();
        $rows = $fixes->apply([['0' => 'Zed Nobody']], $fixes->fromRequest(['choose' => [
            'a' => ['column' => '0', 'from' => 'Zed Nobody', 'to' => ReviewFixes::EMPTY, 'skipped' => '1'],
        ]]));

        $this->assertSame(['0'], Connector::skippedColumns($rows[0]), 'not dropped as an empty value');
    }

    public function test_each_kind_skips_to_its_own_value_and_a_project_cannot_be_skipped(): void
    {
        $fields = [
            ['sourceField' => 'Status', 'leantimeField' => 'status'],
            ['sourceField' => 'Type', 'leantimeField' => 'type'],
            ['sourceField' => 'Project', 'leantimeField' => 'projectName'],
            ['sourceField' => 'Points', 'leantimeField' => 'storypoints'],
        ];
        $fixable = [
            'Status' => [Connector::UNKNOWN_STATUS => ['Waiting' => [2]]],
            'Type' => ['notification.import_row_invalid_type' => ['Epic' => [2]]],
            'Project' => ['notification.import_row_unknown_project' => ['Website v2' => [2]]],
            'Points' => ['notification.import_row_invalid_effort' => ['4' => [2]]],
        ];
        $choices = $this->fixes()->choices('tickets', $fields, [['Status' => 'Waiting', 'Type' => 'Epic', 'Project' => 'Website v2', 'Points' => '4']], $fixable, [], []);
        $skip = array_column($choices['open'], 'skip', 'kind');

        $this->assertSame(['status' => 'kind:new', 'type' => 'task', 'project' => null, 'effort' => ReviewFixes::EMPTY], $skip);
    }

    public function test_a_project_leantime_does_not_have_can_be_created_by_people_who_may_create_projects(): void
    {
        $fields = [['sourceField' => 'Project', 'leantimeField' => 'projectName']];
        $fixable = ['Project' => ['notification.import_row_unknown_project' => ['Website v2' => [2, 3]]]];
        $rows = [['Project' => 'Website v2'], ['Project' => 'Website v2']];

        $allowed = $this->fixes(true)->choices('tickets', $fields, $rows, $fixable, [], []);
        $this->assertSame(
            [Connector::NEW_PROJECT.'Website v2' => 'Create "Website v2"', 'Website' => 'Website'],
            $allowed['open'][0]['options'],
            'Create comes first, before the projects Leantime has'
        );

        $notAllowed = $this->fixes(false)->choices('tickets', $fields, $rows, $fixable, [], []);
        $this->assertSame(['Website' => 'Website'], $notAllowed['open'][0]['options'], 'only people who may create projects are offered it');

        // Chosen: it reads as the creation, and Customize can switch between Create and a project.
        $key = ReviewFixes::fixKey('Project', 'Website v2');
        $applied = [$key => ['column' => 'Project', 'from' => 'Website v2', 'to' => Connector::NEW_PROJECT.'Website v2']];
        $chosen = $this->fixes(true)->choices('tickets', $fields, $rows, [], $applied, ['projectName' => ['name' => 'Project']]);
        $this->assertSame('Create "Website v2"', $chosen['applied'][0]['toLabel']);
        $this->assertSame([Connector::NEW_PROJECT.'Website v2', 'Website'], array_keys($chosen['applied'][0]['options']));

        // The rows get the marker, and the review creates the project from it.
        $this->assertSame([Connector::NEW_PROJECT.'Website v2', Connector::NEW_PROJECT.'Website v2'], array_column($this->fixes(true)->apply($rows, $applied), 'Project'));
    }

    public function test_a_status_leantime_does_not_have_can_be_added_by_people_who_may_edit_projects(): void
    {
        $fields = [['sourceField' => 'List', 'leantimeField' => 'status']];
        $fixable = ['List' => [Connector::UNKNOWN_STATUS => ['Waiting on council' => [2, 3]]]];
        $rows = [['List' => 'Waiting on council'], ['List' => 'Waiting on council']];

        $allowed = $this->fixes(true)->choices('tickets', $fields, $rows, $fixable, [], []);
        $this->assertSame([
            'kind:new', 'kind:inprogress', 'kind:done',
            Connector::NEW_STATUS.'new:Waiting on council', Connector::NEW_STATUS.'inprogress:Waiting on council', Connector::NEW_STATUS.'done:Waiting on council',
        ], array_keys($allowed['open'][0]['options']), 'the usual kinds first, then adding it as each kind');

        $notAllowed = $this->fixes(false)->choices('tickets', $fields, $rows, $fixable, [], []);
        $this->assertSame(['kind:new', 'kind:inprogress', 'kind:done'], array_keys($notAllowed['open'][0]['options']), 'only people who may edit projects are offered it');
        $this->assertSame(['status.new', 'status.in_progress', 'status.done'], array_values($notAllowed['open'][0]['options']), 'named as Leantime names the usual statuses, as the to-dos show them');

        // Chosen: it reads as the new status, and Customize can switch it.
        $key = ReviewFixes::fixKey('List', 'Waiting on council');
        $applied = [$key => ['column' => 'List', 'from' => 'Waiting on council', 'to' => Connector::NEW_STATUS.'inprogress:Waiting on council']];
        $chosen = $this->fixes(true)->choices('tickets', $fields, $rows, [], $applied, ['status' => ['name' => 'Status']]);
        $this->assertSame('label.import_status_add_inprogress', $chosen['applied'][0]['toLabel']);
        $this->assertCount(6, $chosen['applied'][0]['options']);
    }

    public function test_one_status_for_all_answers_the_values_left_open_and_each_new_status_takes_its_own_name(): void
    {
        $choose = [
            'a' => ['column' => 'List', 'from' => 'Q1 2026', 'to' => ''],
            'b' => ['column' => 'List', 'from' => 'Q2 2026', 'to' => 'kind:done'],
        ];

        $kind = $this->fixes()->fromRequest(['choose' => $choose, 'chooseAll' => 'kind:inprogress']);
        $this->assertSame(['kind:inprogress', 'kind:done'], array_column($kind, 'to'), 'a value chosen below keeps its choice');

        $each = $this->fixes()->fromRequest(['choose' => $choose, 'chooseAll' => ReviewFixes::EACH_NEW_STATUS.'new']);
        $this->assertSame([Connector::NEW_STATUS.'new:Q1 2026', 'kind:done'], array_column($each, 'to'));

        // The request turns an empty answer into null (ConvertEmptyStringsToNull).
        $choose['a']['to'] = null;
        $this->assertSame(['kind:inprogress', 'kind:done'], array_column($this->fixes()->fromRequest(['choose' => $choose, 'chooseAll' => 'kind:inprogress']), 'to'));

        $none = $this->fixes()->fromRequest(['choose' => $choose]);
        $this->assertSame(['kind:done'], array_column($none, 'to'), 'without it, a value left at Choose… stays open');
    }

    public function test_a_new_status_is_named_after_the_file_value_only(): void
    {
        $chosen = $this->fixes()->fromRequest(['choose' => [
            'a' => ['column' => 'List', 'from' => 'Waiting', 'to' => Connector::NEW_STATUS.'done:Something else'],
            'b' => ['column' => 'List', 'from' => 'Ready', 'to' => Connector::NEW_STATUS.'soon:Ready'],
            'c' => ['column' => 'List', 'from' => 'Doing', 'to' => Connector::NEW_STATUS.'inprogress:Doing'],
        ]]);

        $this->assertSame([Connector::NEW_STATUS.'inprogress:Doing'], array_column($chosen, 'to'), 'another name or an unknown kind is dropped');
    }

    public function test_every_caller_checks_a_new_status_the_same_way(): void
    {
        $this->assertTrue(ReviewFixes::isAllowed('Doing', Connector::NEW_STATUS.'inprogress:Doing'));
        $this->assertTrue(ReviewFixes::isAllowed('Doing', 'kind:done'), 'other choices are not this check\'s business');
        $this->assertFalse(ReviewFixes::isAllowed('Waiting', Connector::NEW_STATUS.'done:Anything'));
        $this->assertFalse(ReviewFixes::isAllowed('Ready', Connector::NEW_STATUS.'soon:Ready'));
    }

    public function test_a_skipped_choice_reads_skipped_for_now(): void
    {
        $fields = [['sourceField' => 'Owner', 'leantimeField' => 'editorId']];
        $key = ReviewFixes::fixKey('Owner', 'Zed Nobody');
        $applied = [$key => ['column' => 'Owner', 'from' => 'Zed Nobody', 'to' => ReviewFixes::EMPTY, 'skipped' => true]];

        $choices = $this->fixes()->choices('tickets', $fields, [['Owner' => 'Zed Nobody']], [], $applied, ['editorId' => ['name' => 'Assigned To']]);

        $this->assertSame(['label.import_fix_skipped', true, 'person', 'Assigned To'], [
            $choices['applied'][0]['toLabel'], $choices['applied'][0]['skipped'], $choices['applied'][0]['kind'], $choices['applied'][0]['fieldName'],
        ]);
    }

    public function test_a_cell_no_question_answers_means_the_file_is_fixed_first(): void
    {
        $fields = [
            ['sourceField' => 'Assignee', 'leantimeField' => 'editorId'],
            ['sourceField' => 'Due', 'leantimeField' => 'dateToFinish'],
        ];
        // "Zed Nobody" in row 2 gets a question.
        $fixable = ['Assignee' => ['notification.import_row_unknown_person' => ['Zed Nobody' => [2]]]];
        $cells = [2 => ['Assignee' => ['No one is called Zed Nobody']]];
        $this->assertFalse($this->fixes()->hasUnanswerableCells($fields, $cells, $fixable));

        // Row 3's due date isn't a date: no question fixes that.
        $cells[3] = ['Due' => ['Not a date']];
        $this->assertTrue($this->fixes()->hasUnanswerableCells($fields, $cells, $fixable));

        // An idea's author isn't asked about (only the assignee is).
        $this->assertTrue($this->fixes()->hasUnanswerableCells(
            [['sourceField' => 'Assignee', 'leantimeField' => 'author']],
            [2 => ['Assignee' => ['No one is called Zed Nobody']]],
            $fixable,
        ));
    }

    public function test_a_cell_naming_several_people_goes_to_the_first_one_leantime_knows(): void
    {
        $fields = [['sourceField' => 'Owner', 'leantimeField' => 'editorId'], ['sourceField' => 'Title', 'leantimeField' => 'headline']];
        $rows = [
            ['Owner' => 'Zed Nobody, ben ORTIZ', 'Title' => 'By name, after someone unknown'],
            ['Owner' => 'ops@example.com; Ben Ortiz', 'Title' => 'By email address'],
            ['Owner' => 'zednobody, samr', 'Title' => 'Trello usernames: no one known'],
            ['Owner' => 'Ben Ortiz', 'Title' => 'One person: found by the review'],
            ['Owner' => 'Zed Nobody, ben ORTIZ', 'Title' => 'The same cell again'],
        ];

        $choices = $this->fixes()->firstKnownPeople('tickets', $fields, $rows);

        $this->assertSame([
            ReviewFixes::fixKey('Owner', 'Zed Nobody, ben ORTIZ') => ['column' => 'Owner', 'from' => 'Zed Nobody, ben ORTIZ', 'to' => 'ben@example.com'],
            ReviewFixes::fixKey('Owner', 'ops@example.com; Ben Ortiz') => ['column' => 'Owner', 'from' => 'ops@example.com; Ben Ortiz', 'to' => 'ops@example.com'],
        ], $choices, 'a cell with no one known stays a question');
        $this->assertSame([], $this->fixes()->firstKnownPeople('ideas', $fields, $rows), 'only to-dos and milestones have a person to assign');
        $this->assertSame([], $this->fixes()->firstKnownPeople('tickets', [['sourceField' => 'Owner', 'leantimeField' => 'description']], $rows));
    }

    public function test_of_two_people_with_the_same_name_neither_is_picked(): void
    {
        $fixes = new ReviewFixes(
            $this->make(Users::class, ['getAll' => fn (): array => [
                ['id' => 2, 'firstname' => 'Sam', 'lastname' => 'Lee', 'username' => 'sam@example.com'],
                ['id' => 3, 'firstname' => 'Sam', 'lastname' => 'Lee', 'username' => 'sam.lee@example.com'],
                ['id' => 4, 'firstname' => 'Ada', 'lastname' => 'Park', 'username' => 'ada@example.com'],
            ]]),
            $this->make(Projects::class),
            $this->make(Tickets::class),
            $this->make(Language::class),
        );

        $choices = $fixes->firstKnownPeople('tickets', [['sourceField' => 'Owner', 'leantimeField' => 'editorId']], [['Owner' => 'Sam Lee, Ada Park']]);

        $this->assertSame(['ada@example.com'], array_column($choices, 'to'), 'the next person who can be told apart');
    }
}
