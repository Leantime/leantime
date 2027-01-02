<?php

namespace Unit\app\Domain\CsvImport\Services;

use Leantime\Core\Language;
use Leantime\Domain\CsvImport\Services\Presets;
use Unit\TestCase;

/**
 * Presets for other tools' exports: recognising a file, suggesting column matches, value choices.
 */
final class PresetsTest extends TestCase
{
    /** Headings of a raw Jira export after the reader numbered the repeats. */
    private const JIRA = ['Summary', 'Issue key', 'Issue id', 'Issue Type', 'Status', 'Priority', 'Assignee', 'Reporter', 'Created', 'Due date', 'Labels', 'Labels (2)', 'Sprint', 'Description'];

    /** Headings of Trello's CSV export. */
    private const TRELLO_CSV = ['Card ID', 'Card Name', 'Card URL', 'Card Description', 'Labels', 'Members', 'Due Date', 'Attachment Count', 'Attachment Links', 'Checklist Item Total Count', 'Checklist Item Completed Count', 'Vote Count', 'Comment Count', 'Last Activity Date', 'List ID', 'List Name', 'Board ID', 'Board Name', 'Archived', 'Start Date', 'Due Complete'];

    /** Headings of ClickUp's CSV export (2021 and later; older ones say Project Name for Folder Name). */
    private const CLICKUP = ['Task ID', 'Task Name', 'Task Content', 'Status', 'Date Created', 'Date Created Text', 'Due Date', 'Due Date Text', 'Start Date', 'Start Date Text', 'Parent ID', 'Attachments', 'Assignees', 'Tags', 'Priority', 'List Name', 'Folder Name', 'Space Name', 'Time Estimated', 'Time Estimated Text', 'Checklists', 'Comments', 'Assigned Comments', 'Time Spent', 'Time Spent Text', 'Rolled Up Time', 'Rolled Up Time Text'];

    /** The to-do fields, as LeantimeEntities names them. */
    private const FIELDS = [
        'sprint' => ['name' => 'Sprint'],
        'id' => ['name' => 'Id'], 'headline' => ['name' => 'Title'], 'description' => ['name' => 'Description'],
        'type' => ['name' => 'Type'], 'editorId' => ['name' => 'Assigned To'], 'priority' => ['name' => 'Priority'],
        'date' => ['name' => 'Created On'], 'dateToFinish' => ['name' => 'Due Date'], 'status' => ['name' => 'Status'],
        'tags' => ['name' => 'Tags'], 'projectName' => ['name' => 'Project'], 'planHours' => ['name' => 'Planned Hours'],
        'storypoints' => ['name' => 'Effort'], 'hourRemaining' => ['name' => 'Hours Left'], 'editFrom' => ['name' => 'Work Start'],
    ];

    public function test_a_jira_export_is_recognised_and_a_plain_sheet_is_not(): void
    {
        $presets = new Presets;

        $this->assertSame('jira', $presets->recognise(self::JIRA)['id'] ?? null);
        $this->assertSame('jira', $presets->recognise(self::JIRA, 'tickets')['id'] ?? null);
        $this->assertNull($presets->recognise(self::JIRA, 'users'), 'a Jira preset only imports to-dos');
        $this->assertNull($presets->recognise(['Title', 'Status', 'Assigned To']));
    }

    public function test_a_tools_export_starts_on_to_dos_and_nothing_else_does(): void
    {
        $presets = new Presets;

        foreach ([self::JIRA, self::TRELLO_CSV, self::CLICKUP] as $headings) {
            $this->assertSame('tickets', $presets->defaultEntity($presets->recognise($headings)), 'every tool\'s export is to-dos');
        }
        $this->assertNull($presets->defaultEntity($presets->recognise(['Title', 'Status', 'Assigned To'])), 'a file from no known tool: the person picks');
        $this->assertNull($presets->defaultEntity(['id' => 'mixed', 'entities' => ['tickets', 'milestones']]), 'rows that can be more than one thing');
        $this->assertNull($presets->defaultEntity(['id' => 'none']));
    }

    public function test_jira_columns_are_suggested_each_field_once_never_the_id_nor_a_leftover(): void
    {
        $presets = new Presets;
        $suggested = $presets->suggest(self::JIRA, self::FIELDS, $presets->recognise(self::JIRA), 'tickets');

        $this->assertSame([
            'Summary' => 'headline',
            'Issue Type' => 'type',
            'Status' => 'status',
            'Priority' => 'priority',
            'Assignee' => 'editorId',
            'Created' => 'date',
            'Due date' => 'dateToFinish',
            'Labels' => 'tags',
            'Labels (2)' => 'tags',
            // Sprint names go to Leantime's sprints of the row's project (created when the person chooses).
            'Sprint' => 'sprint',
            'Description' => 'description',
        ], $suggested);

        // Without a preset, usual headings and field names still match.
        $this->assertSame(['Task name' => 'headline', 'Owner' => 'editorId', 'Deadline' => 'dateToFinish'],
            $presets->suggest(['Task name', 'Owner', 'Deadline', 'Id', 'Colour'], self::FIELDS, null, 'tickets'));
    }

    public function test_a_custom_field_named_like_the_column_wins_over_a_usual_heading(): void
    {
        $presets = new Presets;
        // "Stage" is one of the usual headings for Status; a custom field called Stage gives its name as an alias.
        $fields = self::FIELDS + ['plugin:CustomFields:5' => ['name' => 'Stage (custom field)', 'aliases' => ['Stage']]];

        $this->assertSame(['Stage' => 'plugin:CustomFields:5', 'State' => 'status'],
            $presets->suggest(['Stage', 'State'], $fields, null, 'tickets'));
        $this->assertSame(['Stage' => 'status'], $presets->suggest(['Stage'], self::FIELDS, null, 'tickets'), 'without the field, Stage is still a status');
    }

    public function test_other_entities_get_their_own_field_names_not_the_to_do_headings(): void
    {
        $presets = new Presets;

        // An idea's "description" field is its Title, and its "data" field is its Description.
        $ideas = ['itemId' => ['name' => 'Id'], 'description' => ['name' => 'Title'], 'data' => ['name' => 'Description'], 'author' => ['name' => 'Author']];
        $this->assertSame(['Title' => 'description', 'Description' => 'data', 'Author' => 'author'],
            $presets->suggest(['Title', 'Description', 'Author', 'Notes'], $ideas, null, 'ideas'));

        $projects = ['id' => ['name' => 'Id'], 'name' => ['name' => 'Project Name'], 'start' => ['name' => 'Start Date'], 'end' => ['name' => 'End Date']];
        $this->assertSame(['Project Name' => 'name', 'Start Date' => 'start', 'End Date' => 'end'],
            $presets->suggest(['Project Name', 'Start Date', 'End Date', 'Owner'], $projects, null, 'projects'));
    }

    public function test_jira_values_become_choices_for_the_values_the_file_has(): void
    {
        $presets = new Presets;
        $fields = [
            ['sourceField' => 'Status', 'leantimeField' => 'status'],
            ['sourceField' => 'Priority', 'leantimeField' => 'priority'],
            ['sourceField' => 'Issue Type', 'leantimeField' => 'type'],
        ];
        $rows = [
            ['Status' => 'To Do', 'Priority' => 'Highest', 'Issue Type' => 'Epic'],
            ['Status' => 'to do', 'Priority' => 'Medium', 'Issue Type' => 'Story'],
            ['Status' => 'Waiting for customer', 'Priority' => '', 'Issue Type' => 'Story'],
        ];

        $choices = $presets->valueChoices($presets->all()['jira'], $fields, $rows);

        $this->assertContains(['column' => 'Status', 'from' => 'To Do', 'to' => 'kind:new'], $choices);
        $this->assertContains(['column' => 'Status', 'from' => 'to do', 'to' => 'kind:new'], $choices);
        $this->assertContains(['column' => 'Priority', 'from' => 'Highest', 'to' => '1'], $choices);
        $this->assertContains(['column' => 'Issue Type', 'from' => 'Epic', 'to' => 'task'], $choices);
        $this->assertNotContains('Waiting for customer', array_column($choices, 'from'), 'a value the preset doesn\'t know is left for the check step');
        $this->assertNotContains('Medium', array_column($choices, 'from'), 'a value Leantime reads already needs no translation');
        $this->assertNotContains('Story', array_column($choices, 'from'));
    }

    public function test_jira_data_center_priorities_and_types_are_translated_too(): void
    {
        $presets = new Presets;
        $fields = [
            ['sourceField' => 'Priority', 'leantimeField' => 'priority'],
            ['sourceField' => 'Issue Type', 'leantimeField' => 'type'],
        ];
        // A Data Center export (Apache's public Jira): its own priority and type names.
        $rows = [
            ['Priority' => 'Blocker', 'Issue Type' => 'Improvement'],
            ['Priority' => 'Major', 'Issue Type' => 'New Feature'],
            ['Priority' => 'Minor', 'Issue Type' => 'Test'],
            ['Priority' => 'Trivial', 'Issue Type' => 'Bug'],
            ['Priority' => 'Critical', 'Issue Type' => 'Task'],
        ];

        $choices = $presets->valueChoices($presets->all()['jira'], $fields, $rows);
        $to = fn (string $column, string $from) => array_values(array_filter($choices, fn (array $c): bool => $c['column'] === $column && $c['from'] === $from))[0]['to'] ?? null;

        $this->assertSame(['1', '3', '4', '5'], [$to('Priority', 'Blocker'), $to('Priority', 'Major'), $to('Priority', 'Minor'), $to('Priority', 'Trivial')], 'Critical, Medium, Low, Lowest');
        $this->assertSame(['story', 'story', 'task'], [$to('Issue Type', 'Improvement'), $to('Issue Type', 'New Feature'), $to('Issue Type', 'Test')]);
        $this->assertNull($to('Priority', 'Critical'), 'Leantime reads Critical already');
    }

    public function test_a_sub_task_in_any_language_becomes_a_to_do_when_its_parent_is_missing(): void
    {
        $presets = new Presets;
        $jira = $presets->all()['jira'];
        $translated = array_map(mb_strtolower(...), array_keys((array) $jira['values']['type']));
        foreach ((array) $jira['structure']['subtasks'] as $name) {
            $this->assertContains(mb_strtolower((string) $name), $translated, '"'.$name.'" has a type, so the check step doesn\'t stop on it');
        }

        $choices = $presets->valueChoices($jira, [['sourceField' => 'Issue Type', 'leantimeField' => 'type']], [['Issue Type' => 'Sous-tâche']]);
        $this->assertSame([['column' => 'Issue Type', 'from' => 'Sous-tâche', 'to' => 'task']], $choices);
    }

    public function test_jira_custom_fields_with_a_leantime_field_are_matched_and_estimates_read_as_hours(): void
    {
        $presets = new Presets;
        $headings = array_merge(self::JIRA, ['Custom field (Story Points)', 'Original Estimate', 'Remaining Estimate', 'Custom field (Start date)', 'Components', 'Components (2)', 'Custom field (Team)']);
        $jira = $presets->recognise($headings);

        $suggested = $presets->suggest($headings, self::FIELDS, $jira, 'tickets');
        $this->assertSame('storypoints', $suggested['Custom field (Story Points)']);
        $this->assertSame('planHours', $suggested['Original Estimate']);
        $this->assertSame('hourRemaining', $suggested['Remaining Estimate']);
        $this->assertSame('editFrom', $suggested['Custom field (Start date)']);
        $this->assertSame(['tags', 'tags'], [$suggested['Components'], $suggested['Components (2)']]);
        $this->assertArrayNotHasKey('Custom field (Team)', $suggested, 'a custom field Leantime has no field for is left to the person');

        $hours = [['sourceField' => 'Original Estimate', 'leantimeField' => 'planHours'], ['sourceField' => 'Remaining Estimate', 'leantimeField' => 'hourRemaining'], ['sourceField' => 'Summary', 'leantimeField' => 'headline']];
        $rows = $presets->inHours($jira, [['Original Estimate' => '28800', 'Remaining Estimate' => '5400', 'Summary' => '3600'], ['Original Estimate' => '', 'Remaining Estimate' => 'soon']], $hours);
        $this->assertSame(['8', '1.5', '3600'], [$rows[0]['Original Estimate'], $rows[0]['Remaining Estimate'], $rows[0]['Summary']]);
        $this->assertSame(['', 'soon'], [$rows[1]['Original Estimate'], $rows[1]['Remaining Estimate']], 'an empty or wrong cell is left for the review');
        $this->assertSame([['Original Estimate' => '28800']], $presets->inHours(null, [['Original Estimate' => '28800']], $hours), 'only a recognised export is converted');

        // Kept in the description, or matched to nothing, an estimate keeps the file's value.
        $elsewhere = [['sourceField' => 'Original Estimate', 'leantimeField' => 'description'], ['sourceField' => 'Remaining Estimate (2)', 'leantimeField' => 'hourRemaining']];
        $rows = $presets->inHours($jira, [['Original Estimate' => '28800', 'Remaining Estimate' => '5400', 'Remaining Estimate (2)' => '7200']], $elsewhere);
        $this->assertSame(['28800', '5400', '2'], [$rows[0]['Original Estimate'], $rows[0]['Remaining Estimate'], $rows[0]['Remaining Estimate (2)']], 'only the columns matched to an hours field are converted');
    }

    public function test_estimates_are_read_as_hours_in_rows_that_carry_skipped_values(): void
    {
        $presets = new Presets;
        $jira = $presets->recognise(array_merge(self::JIRA, ['Original Estimate']));
        $hours = [['sourceField' => 'Original Estimate', 'leantimeField' => 'planHours']];
        // After "Skip for now", a row carries the skipped values as a list (Connector::SKIPPED_FROM).
        $row = ['Original Estimate' => '7200', 'Assignee' => '', \Leantime\Domain\Connector\Services\Connector::SKIPPED_FROM => ['Assignee' => 'Sam Rivera']];

        $rows = $presets->inHours($jira, [$row], $hours);

        $this->assertSame('2', $rows[0]['Original Estimate']);
        $this->assertSame(['Assignee' => 'Sam Rivera'], $rows[0][\Leantime\Domain\Connector\Services\Connector::SKIPPED_FROM], 'left as it is');
    }

    public function test_the_key_column_is_found_in_a_jira_file(): void
    {
        $presets = new Presets;
        $jira = $presets->recognise(self::JIRA);

        $this->assertSame('Issue key', $presets->keyColumn($jira, self::JIRA));
        $this->assertSame('Issue id', $presets->refColumn($jira, self::JIRA), 'Jira\'s Issue id tells two Jira sites apart');
        $this->assertNull($presets->keyColumn($jira, ['Summary', 'Status']));
        $this->assertNull($presets->keyColumn(null, self::JIRA));
    }

    public function test_a_planner_export_is_recognised_and_matched(): void
    {
        $presets = new Presets;
        $classic = ['Task ID', 'Task Name', 'Bucket Name', 'Progress', 'Priority', 'Assigned To', 'Created By', 'Created Date', 'Start Date', 'Due Date', 'Late', 'Completed Date', 'Completed By', 'Description', 'Completed Checklist Items', 'Checklist Items', 'Labels'];
        $planner = $presets->recognise($classic, 'tickets');
        $this->assertSame(['planner', 'Microsoft Planner'], [$planner['id'] ?? null, $planner['name'] ?? null]);
        $newer = ['Task ID', 'Task Name', 'Bucket Name', 'Progress', 'Priority', 'Assigned To', 'Created By', 'Created Date', 'Start date', 'Due date', 'Is Recurring', 'Late', 'Completed Date', 'Completed By', 'Completed Checklist Items', 'Checklist Items', 'Labels', 'Description'];
        $this->assertSame('planner', $presets->recognise($newer)['id'] ?? null, 'with Is Recurring and lower-case dates');

        $this->assertSame([
            'Task Name' => 'headline', 'Progress' => 'status', 'Priority' => 'priority', 'Assigned To' => 'editorId', 'Created Date' => 'date',
            'Start Date' => 'editFrom', 'Due Date' => 'dateToFinish', 'Description' => 'description', 'Labels' => 'tags',
        ], $presets->suggest($classic, self::FIELDS, $planner, 'tickets'), 'the bucket isn\'t a status');
        $this->assertSame('Task ID', $presets->keyColumn($planner, $classic));

        $choices = $presets->valueChoices($planner, [['sourceField' => 'Progress', 'leantimeField' => 'status'], ['sourceField' => 'Priority', 'leantimeField' => 'priority']],
            [['Progress' => 'Not started', 'Priority' => 'Urgent'], ['Progress' => 'Completed', 'Priority' => 'Important'], ['Progress' => 'In progress', 'Priority' => 'Medium']]);
        $this->assertSame(['kind:new', 'kind:done', 'kind:inprogress', '1', '2'], array_column($choices, 'to'), 'Medium is Leantime\'s own');

    }

    public function test_an_outlook_task_export_is_recognised_as_microsoft_to_do(): void
    {
        $presets = new Presets;
        $headings = ['Subject', 'Start Date', 'Due Date', 'Reminder On/Off', 'Reminder Date', 'Reminder Time', 'Date Completed', '% Complete', 'Total Work', 'Actual Work', 'Billing Information', 'Categories', 'Companies', 'Contacts', 'Mileage', 'Notes', 'Priority', 'Private', 'Role', 'Schedule+ Priority', 'Sensitivity', 'Status'];
        $outlook = $presets->recognise($headings, 'tickets');
        $this->assertSame(['outlook-tasks', 'Microsoft To Do'], [$outlook['id'] ?? null, $outlook['name'] ?? null]);

        $this->assertSame([
            'Subject' => 'headline', 'Start Date' => 'editFrom', 'Due Date' => 'dateToFinish', 'Categories' => 'tags', 'Notes' => 'description', 'Priority' => 'priority', 'Status' => 'status',
        ], $presets->suggest($headings, self::FIELDS, $outlook, 'tickets'));

        $choices = $presets->valueChoices($outlook, [['sourceField' => 'Status', 'leantimeField' => 'status']], [['Status' => 'Waiting on someone else'], ['Status' => 'Completed'], ['Status' => 'Deferred']]);
        $this->assertSame(['kind:inprogress', 'kind:done', 'kind:new'], array_column($choices, 'to'));
    }

    public function test_a_trello_csv_export_is_recognised_matched_and_its_list_names_translated(): void
    {
        $presets = new Presets;
        $trello = $presets->recognise(self::TRELLO_CSV, 'tickets');
        $this->assertSame(['trello-csv', 'Trello'], [$trello['id'] ?? null, $trello['name'] ?? null]);
        $this->assertNull($presets->recognise(['Card Name', 'Labels', 'Members']), 'a few of its headings aren\'t enough');

        $suggested = $presets->suggest(self::TRELLO_CSV, self::FIELDS, $trello, 'tickets');
        $this->assertSame([
            'Card Name' => 'headline', 'Card Description' => 'description', 'Labels' => 'tags', 'Members' => 'editorId',
            'Due Date' => 'dateToFinish', 'List Name' => 'status', 'Board Name' => 'projectName', 'Start Date' => 'editFrom',
        ], $suggested, 'never the Card ID, nor a count or an id Leantime has no field for');
        $this->assertSame('Card ID', $presets->keyColumn($trello, self::TRELLO_CSV));
        $this->assertSame('trello', Presets::source($trello), 'remembered as Trello\'s, like the board JSON import');
        $this->assertSame('jira', Presets::source($presets->all()['jira']), 'a preset without a source is its own');

        $fields = [['sourceField' => 'List Name', 'leantimeField' => 'status']];
        $choices = $presets->valueChoices($trello, $fields, [['List Name' => 'To Do'], ['List Name' => 'Doing'], ['List Name' => 'done'], ['List Name' => 'Waiting on legal']]);
        $this->assertSame([
            ['column' => 'List Name', 'from' => 'To Do', 'to' => 'kind:new'],
            ['column' => 'List Name', 'from' => 'Doing', 'to' => 'kind:inprogress'],
            ['column' => 'List Name', 'from' => 'done', 'to' => 'kind:done'],
        ], $choices, 'a list name it doesn\'t know stays a question');
    }

    public function test_trello_label_colours_are_left_out_of_the_tags(): void
    {
        $presets = new Presets;
        $trello = $presets->recognise(self::TRELLO_CSV);
        $tags = [['sourceField' => 'Labels', 'leantimeField' => 'tags']];
        $rows = [
            ['Labels' => 'CICD (purple), Urgent (red), In Progress (yellow_dark)'],
            ['Labels' => 'Ideas (green_light), (sky), Q3 (Plan)'],
            ['Labels' => ''],
        ];

        $read = $presets->withoutLabelColours($trello, $rows, $tags);

        $this->assertSame('CICD, Urgent, In Progress', $read[0]['Labels']);
        $this->assertSame('Ideas, Q3 (Plan)', $read[1]['Labels'], 'a label that is only a colour is left out, other brackets stay');
        $this->assertSame('', $read[2]['Labels']);
        $this->assertSame($rows, $presets->withoutLabelColours($trello, $rows, [['sourceField' => 'Labels', 'leantimeField' => 'description']]), 'only when matched to Tags');
        $this->assertSame($rows, $presets->withoutLabelColours($presets->recognise(self::JIRA), $rows, $tags), 'only for a tool that writes colours');
    }

    /** Headings the file reader writes for a Trello board export (see TrelloBoard). */
    private const TRELLO = ['Card ID', 'Type', 'Name', 'Description', 'Status', 'Assigned to', 'Due date', 'Start date', 'Board', 'Created', 'Parent', 'Due complete', 'Checklist', 'Budget', 'Labels', 'Labels (2)', 'Other members', 'Comments', 'Link'];

    public function test_a_trello_board_is_recognised_and_its_columns_suggested(): void
    {
        $presets = new Presets;
        $preset = $presets->recognise(self::TRELLO, 'tickets');

        $this->assertSame('trello', $preset['id'] ?? null);
        $this->assertSame([
            'Type' => 'type',
            'Name' => 'headline',
            'Description' => 'description',
            'Status' => 'status',
            'Assigned to' => 'editorId',
            'Due date' => 'dateToFinish',
            'Start date' => 'editFrom',
            'Board' => 'projectName',
            'Created' => 'date',
            'Labels' => 'tags',
            'Labels (2)' => 'tags',
        ], $presets->suggest(self::TRELLO, self::FIELDS, $preset, 'tickets'), 'never the id, the parent, Due complete or a leftover; the board is the project');
        $this->assertSame('Card ID', $presets->keyColumn($preset, self::TRELLO));
    }

    public function test_trello_lists_and_checklist_states_become_status_choices(): void
    {
        $presets = new Presets;
        $preset = $presets->recognise(self::TRELLO, 'tickets');
        $rows = [
            ['Status' => 'To Do', 'Type' => 'Card'],
            ['Status' => 'Complete', 'Type' => 'Checklist item'],
            ['Status' => 'Waiting on council', 'Type' => 'Card'],
        ];

        $this->assertSame([
            ['column' => 'Status', 'from' => 'To Do', 'to' => 'kind:new'],
            ['column' => 'Status', 'from' => 'Complete', 'to' => 'kind:done'],
            ['column' => 'Type', 'from' => 'Card', 'to' => 'task'],
            ['column' => 'Type', 'from' => 'Checklist item', 'to' => 'task'],
        ], $presets->valueChoices($preset, [
            ['sourceField' => 'Status', 'leantimeField' => 'status'],
            ['sourceField' => 'Type', 'leantimeField' => 'type'],
        ], $rows), 'a list Leantime can\'t know (Waiting on council) is left for the check step to ask about');
    }

    /** Headings of Asana's CSV export, with two custom fields. */
    private const ASANA = ['Task ID', 'Created At', 'Completed At', 'Last Modified', 'Name', 'Section/Column', 'Assignee', 'Assignee Email', 'Start Date', 'Due Date', 'Tags', 'Notes', 'Projects', 'Parent task', 'Blocked By (Dependencies)', 'Blocking (Dependencies)', 'Priority', 'Status'];

    public function test_an_asana_export_is_recognised_and_matched_with_the_assignee_by_email(): void
    {
        $presets = new Presets;
        $asana = $presets->recognise(self::ASANA, 'tickets');
        $this->assertSame('asana', $asana['id'] ?? null);
        $this->assertSame('asana', $presets->recognise(['Task ID', 'Created At', 'Completed At', 'Name', 'Notes', 'Section/Column', 'Assignee', 'Assignee Email', 'Due Date', 'Start Date', 'Tags', 'Parent task'])['id'] ?? null, 'an export without Projects and Last Modified');

        $suggested = $presets->suggest(self::ASANA, self::FIELDS, $asana, 'tickets');
        $this->assertSame([
            'Created At' => 'date', 'Name' => 'headline', 'Section/Column' => 'status', 'Assignee Email' => 'editorId',
            'Start Date' => 'editFrom', 'Due Date' => 'dateToFinish', 'Tags' => 'tags', 'Notes' => 'description', 'Projects' => 'projectName', 'Priority' => 'priority',
        ], $suggested, 'the section is the status, not the Status custom field; Assignee only shows a name; Projects names the project');
        $this->assertSame(['Task ID', 'Completed At'], [$presets->keyColumn($asana, self::ASANA), $presets->doneColumn($asana, self::ASANA)]);
        $this->assertNull($presets->doneColumn($presets->recognise(self::JIRA), self::JIRA));

        $choices = $presets->valueChoices($asana, [['sourceField' => 'Section/Column', 'leantimeField' => 'status']], [['Section/Column' => '(no section)'], ['Section/Column' => 'Doing'], ['Section/Column' => 'Design needed']]);
        $this->assertSame(['kind:new', 'kind:inprogress'], array_column($choices, 'to'), 'a section it doesn\'t know stays a question');
    }

    public function test_without_a_preset_the_first_column_with_a_usual_heading_still_wins(): void
    {
        $suggested = (new Presets)->suggest(['Assignee', 'Assignee Email', 'Title'], self::FIELDS, null, 'tickets');

        $this->assertSame(['Assignee' => 'editorId', 'Title' => 'headline'], $suggested);
    }

    use \Codeception\Test\Feature\Stub;

    public function test_tools_with_export_steps_are_listed_once_by_name_for_the_upload_page(): void
    {
        $presets = new class extends Presets
        {
            public function all(): array
            {
                return [
                    'trello-csv' => ['id' => 'trello-csv', 'name' => 'Trello'],
                    'trello' => ['id' => 'trello', 'name' => 'Trello'],
                    'monday' => ['id' => 'monday', 'name' => 'monday.com'],
                    'jira' => ['id' => 'jira', 'name' => 'Jira'],
                    'nameless' => ['id' => 'nameless', 'name' => ''],
                    'plugin' => ['id' => 'plugin', 'name' => 'A plugin\'s tool'],
                    // Two presets of one tool, only the second with steps.
                    'acme-old' => ['id' => 'acme-old', 'name' => 'Acme'],
                    'acme-new' => ['id' => 'acme-new', 'name' => 'Acme'],
                ];
            }
        };
        $steps = ['text.import_from_acme-new' => 'Acme steps', 'text.import_from_trello' => 'Trello JSON steps', 'text.import_from_trello-csv' => 'Trello CSV steps', 'text.import_from_monday' => 'monday steps', 'text.import_from_jira' => 'Search.|Export.', 'text.import_along_jira' => 'Epics come along.'];
        $language = $this->make(Language::class, ['__' => fn (string $key, string $default = '') => $steps[$key] ?? ($default !== '' ? $default : $key)]);

        $this->assertSame([
            'acme' => ['name' => 'Acme', 'steps' => ['Acme steps'], 'along' => ''],
            'jira' => ['name' => 'Jira', 'steps' => ['Search.', 'Export.'], 'along' => 'Epics come along.'],
            'mondaycom' => ['name' => 'monday.com', 'steps' => ['monday steps'], 'along' => ''],
            'trello' => ['name' => 'Trello', 'steps' => ['Trello JSON steps'], 'along' => ''],
        ], $presets->tools($language), 'one per tool, the preset named like it first; a tool without steps is left out; sorted by name');
    }

    public function test_an_asana_file_names_the_project_it_was_exported_from_in_every_row(): void
    {
        $presets = new Presets;
        $asana = $presets->recognise(self::ASANA, 'tickets');
        $fields = [['sourceField' => 'Name', 'leantimeField' => 'headline'], ['sourceField' => 'Projects', 'leantimeField' => 'projectName']];
        $projects = fn (array $cells): array => array_column($presets->cleaned($asana, array_map(fn (string $cell): array => ['Name' => 'Task', 'Projects' => $cell], $cells), $fields), 'Projects');

        $this->assertSame(['Garden', 'Garden', 'Garden'], $projects(['Garden', 'Events, Garden', '']), 'a task in two projects and a subtask in none get the exported one');
        $this->assertSame(['Events, Garden', 'Garden, Events'], $projects(['Events, Garden', 'Garden, Events']), 'every task in the same two: as in the file, for the check step to ask');
        $this->assertSame(['Seeds, Bulbs and Tools', 'Seeds, Bulbs and Tools', 'Seeds, Bulbs and Tools'], $projects(['Seeds, Bulbs and Tools', 'Events, Seeds, Bulbs and Tools', '']), 'a shared name with a comma stays whole, not its first piece');
        $this->assertSame(['Seeds, Bulbs, Garden', 'Garden, Seeds'], $projects(['Seeds, Bulbs, Garden', 'Garden, Seeds']), 'two pieces shared in another order: as in the file');
        $this->assertSame(['Garden, Events', 'Garden, Events'], $projects(['Garden, Events', 'Garden, Events']), 'every row the same: kept whole, as it may be one name; the check step asks about a project Leantime doesn\'t have');
        $this->assertSame(['Seeds, Bulbs and Tools', 'Seeds, Bulbs and Tools'], $projects(['Seeds, Bulbs and Tools', 'Seeds, Bulbs and Tools']), 'a name with a comma stays whole');
        $this->assertSame(['Garden', 'Events', ''], $projects(['Garden', 'Events', '']), 'tasks from many projects: as in the file');
        $this->assertSame(['', ''], $projects(['', '']), 'no project in the file');
        $this->assertSame(['Design,QA', 'Design,QA'], $projects(['Design,QA', 'Events, Design,QA']), 'a shared name keeps its commas and spaces as written');

        $many = implode(', ', array_map(fn (int $i): string => 'p'.str_pad((string) $i, 4, '0', STR_PAD_LEFT), range(1, 1000)));
        $before = memory_get_peak_usage();
        $this->assertSame([$many, $many], $projects([$many, $many]), 'a cell with too many parts stays as it is, for the check step to ask');
        $this->assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $before, 'without building every run of its parts');
        $this->assertSame(['Garden, Events', ''], array_column($presets->cleaned($asana, [['Projects' => 'Garden, Events'], ['Projects' => '']], [['sourceField' => 'Name', 'leantimeField' => 'headline']]), 'Projects'), 'only when Projects is matched to Project');
    }

    public function test_planner_and_clickup_name_the_project(): void
    {
        $presets = new Presets;
        $planner = $presets->recognise(['Task ID', 'Task Name', 'Bucket Name', 'Progress', 'Priority', 'Assigned To', 'Created By', 'Created Date', 'Start Date', 'Due Date', 'Late', 'Completed Date', 'Completed By', 'Checklist Items', 'Labels', 'Plan name'], 'tickets');
        $this->assertSame('planner', $planner['id'] ?? null);
        $this->assertSame('projectName', $presets->suggest(['Task ID', 'Task Name', 'Bucket Name', 'Plan name'], self::FIELDS, $planner, 'tickets')['Plan name'] ?? null, 'the plan from the row above the table');
    }

    public function test_a_clickup_export_is_recognised_and_matched(): void
    {
        $presets = new Presets;
        $clickup = $presets->recognise(self::CLICKUP, 'tickets');
        $this->assertSame('clickup', $clickup['id'] ?? null);
        $older = array_map(fn ($heading) => $heading === 'Folder Name' ? 'Project Name' : $heading, array_diff(self::CLICKUP, ['Assigned Comments']));
        $this->assertSame('clickup', $presets->recognise(array_values($older))['id'] ?? null, 'the 2020 export');
        $this->assertSame(['List Name'], array_keys($presets->suggest(array_values($older), self::FIELDS, $clickup, 'tickets'), 'projectName'), 'the List is the project; the 2020 export\'s Project Name is its Folder');
        $this->assertSame('projectName', $presets->suggest(self::CLICKUP, self::FIELDS, $clickup, 'tickets')['List Name'] ?? null);

        $this->assertSame([
            'Task Name' => 'headline', 'Task Content' => 'description', 'Status' => 'status', 'Date Created' => 'date', 'Due Date' => 'dateToFinish',
            'Start Date' => 'editFrom', 'Assignees' => 'editorId', 'Tags' => 'tags', 'Priority' => 'priority',
        ], array_intersect_key($presets->suggest(self::CLICKUP, self::FIELDS, $clickup, 'tickets'), array_flip(['Task Name', 'Task Content', 'Status', 'Due Date', 'Start Date', 'Assignees', 'Tags', 'Priority', 'Date Created'])));
        $this->assertArrayNotHasKey('Due Date Text', $presets->suggest(self::CLICKUP, self::FIELDS, $clickup, 'tickets'), 'the date in words is the same date');

        $choices = $presets->valueChoices($clickup, [['sourceField' => 'Status', 'leantimeField' => 'status'], ['sourceField' => 'Priority', 'leantimeField' => 'priority']],
            [['Status' => 'to do', 'Priority' => 'urgent'], ['Status' => 'complete', 'Priority' => 'normal'], ['Status' => 'blocked by legal', 'Priority' => 'high']]);
        $this->assertSame(['kind:new', 'kind:done', '1', '3'], array_column($choices, 'to'));
    }

    public function test_clickup_nulls_lists_and_milliseconds_read_as_plain_values(): void
    {
        $presets = new Presets;
        $clickup = $presets->recognise(self::CLICKUP);
        $fields = [['sourceField' => 'Due Date', 'leantimeField' => 'dateToFinish'], ['sourceField' => 'Date Created', 'leantimeField' => 'date'], ['sourceField' => 'Assignees', 'leantimeField' => 'editorId']];
        $rows = [
            ['Task Content' => 'null', 'Parent ID' => 'null', 'Assignees' => '[Ada Park]', 'Tags' => '[]', 'Due Date' => '1733143252375', 'Date Created' => '1733143252375', 'Start Date' => '1733143252375', 'Rolled Up Time' => 'NaN', 'Title' => 'A [draft]'],
            ['Task Content' => 'Steps', 'Parent ID' => '8696xcfnq', 'Assignees' => '[Ada Park, Sam Rivera]', 'Tags' => '[spring, seeds]', 'Due Date' => '', 'Date Created' => 'soon', 'Start Date' => '', 'Rolled Up Time' => '0', 'Title' => 'null pointer'],
        ];

        $read = $presets->cleaned($clickup, $rows, $fields);

        $this->assertSame(['', '', 'Ada Park', '', '1733143252375', ''], [$read[0]['Task Content'], $read[0]['Parent ID'], $read[0]['Assignees'], $read[0]['Tags'], $read[0]['Start Date'], $read[0]['Rolled Up Time']], 'Start Date isn\'t matched to a date field here');
        $this->assertSame('2024-12-02T12:40:52Z', $read[0]['Date Created'], 'Created On keeps the moment');
        $this->assertSame(dtHelper()->userNow()->setTimestamp(1733143252)->format('Y-m-d'), $read[0]['Due Date'], 'a due date is a whole day, for the person importing');
        $this->assertSame('A [draft]', $read[0]['Title'], 'brackets only in list columns');
        $this->assertSame(['Ada Park, Sam Rivera', 'spring, seeds', 'soon', 'null pointer'], [$read[1]['Assignees'], $read[1]['Tags'], $read[1]['Date Created'], $read[1]['Title']]);
        $this->assertSame($rows, $presets->cleaned($presets->recognise(self::JIRA), $rows, $fields), 'other tools\' files stay as they are');

        // The estimate, in milliseconds, matched to Planned Hours.
        $hours = $presets->inHours($clickup, [['Time Estimated' => '5400000'], ['Time Estimated' => '']], [['sourceField' => 'Time Estimated', 'leantimeField' => 'planHours']]);
        $this->assertSame(['1.5', ''], array_column($hours, 'Time Estimated'));
    }

    public function test_a_linear_export_is_recognised_and_its_dates_and_priorities_read(): void
    {
        $presets = new Presets;
        $headings = ['ID', 'Team', 'Title', 'Description', 'Status', 'Estimate', 'Priority', 'Project ID', 'Project', 'Creator', 'Assignee', 'Labels', 'Cycle Number', 'Cycle Name', 'Cycle Start', 'Cycle End', 'Created', 'Updated', 'Started', 'Triaged', 'Completed', 'Canceled', 'Archived', 'Due Date', 'Parent issue', 'Initiatives', 'Project Milestone ID', 'Project Milestone', 'SLA Status', 'Roadmaps'];
        $linear = $presets->recognise($headings, 'tickets');
        $this->assertSame(['linear', 'Linear'], [$linear['id'] ?? null, $linear['name'] ?? null]);
        $this->assertSame('linear', $presets->recognise(['ID', 'Team', 'Title', 'Description', 'Status', 'Estimate', 'Priority', 'Project', 'Creator', 'Assignee', 'Labels', 'Cycle Number', 'Cycle Name', 'Cycle Start', 'Cycle End', 'Created', 'Updated', 'Parent issue'])['id'] ?? null, 'a 2023 export');

        $fields = [['sourceField' => 'Created', 'leantimeField' => 'date'], ['sourceField' => 'Due Date', 'leantimeField' => 'dateToFinish'], ['sourceField' => 'Priority', 'leantimeField' => 'priority']];
        $read = $presets->cleaned($linear, [[
            'Created' => 'Sun May 11 2025 07:39:40 GMT+0000 (GMT)',
            'Due Date' => 'Tue Feb 28 2023 00:00:00 GMT+0000 (Coordinated Universal Time)',
            'Priority' => 'No priority',
        ], [
            'Created' => '2026-10-01T10:00:00.000Z',
            'Due Date' => '2026-11-07',
            'Priority' => 'Urgent',
        ]], $fields);

        $this->assertSame(['2025-05-11T07:39:40+00:00', '2023-02-28', ''], [$read[0]['Created'], $read[0]['Due Date'], $read[0]['Priority']], 'a due date at midnight is the day');
        $this->assertSame(['2026-10-01T10:00:00.000Z', '2026-11-07', 'Urgent'], [$read[1]['Created'], $read[1]['Due Date'], $read[1]['Priority']], 'ISO dates stay as they are');

        $titled = $presets->cleaned($linear, [['Title' => 'No priority', 'Priority' => 'No priority']], [])[0];
        $this->assertSame(['No priority', ''], [$titled['Title'], $titled['Priority']], '"No priority" is empty only in Priority');
        $this->assertContains(['column' => 'Estimate', 'from' => '16', 'to' => '13'], $presets->valueChoices($linear, [['sourceField' => 'Estimate', 'leantimeField' => 'storypoints']], [['Estimate' => '16'], ['Estimate' => '3']]), 'Linear\'s exponential scale');
    }

    public function test_dates_written_by_javascript_are_read_strictly(): void
    {
        $this->assertSame('2023-02-06T05:00:00-05:00', Presets::writtenDate('Mon Feb 06 2023 05:00:00 GMT-0500 (Eastern Standard Time)', false), 'the offset is kept');
        $this->assertSame('2025-05-11T00:00:00+00:00', Presets::writtenDate('Sun May 11 2025 00:00:00 GMT+0000 (GMT)', false), 'a created time at midnight stays a time');
        $this->assertSame('2025-05-11', Presets::writtenDate('Sun May 11 2025 00:00:00 GMT+0000 (GMT)', true), 'a due date at midnight is the day');
        $this->assertSame('2023-02-06', Presets::writtenDate('Sun Feb 05 2023 19:00:00 GMT-0500 (Eastern Standard Time)', true), 'a due date at UTC midnight shown west of UTC');
        $this->assertNull(Presets::writtenDate('Thu Feb 30 2023 10:00:00 GMT+0000 (GMT)', false), 'no rolling over to March');
        $this->assertNull(Presets::writtenDate('Mon May 11 2025 07:39:40 GMT+0000 (GMT)', false), 'a wrong weekday');
        $this->assertNull(Presets::writtenDate('2025-05-11', true), 'other dates are left to the date reading');
        $this->assertNull(Presets::writtenDate('Sun May 11 2025 07:39:40 GMT+00001', false), 'a malformed offset');
        $this->assertNull(Presets::writtenDate('Sun May 11 2025 07:39:40 GMT+0000 (GMT) later', false), 'text after the zone name');
        $this->assertSame('2025-05-11T07:39:40+00:00', Presets::writtenDate('Sun May 11 2025 07:39:40 GMT+0000', false), 'without the zone name');

        // Only in a column matched to a date field, and only for a preset that asks for it.
        $cell = 'Sun May 11 2025 07:39:40 GMT+0000 (GMT)';
        $fields = [['sourceField' => 'When', 'leantimeField' => 'editFrom'], ['sourceField' => 'Note', 'leantimeField' => 'description']];
        $read = (new Presets)->cleaned(['writtenDates' => true], [['When' => $cell, 'Note' => $cell]], $fields)[0];
        $this->assertSame(['2025-05-11T07:39:40+00:00', $cell], [$read['When'], $read['Note']]);
        $this->assertSame($cell, (new Presets)->cleaned(['id' => 'other'], [['When' => $cell]], $fields)[0]['When']);
    }

    public function test_empty_values_apply_to_every_cell_or_to_one_column(): void
    {
        $presets = new Presets;
        $rows = [['Title' => 'None', 'Owner' => 'none', 'Size' => 'NaN']];

        $everywhere = $presets->cleaned(['empty' => ['NaN', 'None']], $rows, [])[0];
        $this->assertSame(['', '', ''], [$everywhere['Title'], $everywhere['Owner'], $everywhere['Size']]);

        $perColumn = $presets->cleaned(['empty' => ['owner' => ['None']]], $rows, [])[0];
        $this->assertSame(['None', '', 'NaN'], [$perColumn['Title'], $perColumn['Owner'], $perColumn['Size']], 'the column name is matched without case, the value too');
    }
}
