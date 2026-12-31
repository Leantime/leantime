<?php

namespace Unit\app\Domain\CsvImport\Services;

use Leantime\Domain\CsvImport\Services\Presets;
use Unit\TestCase;

/**
 * The monday.com preset: recognising a board export, its column matches and its Item ID column.
 */
final class MondayPresetTest extends TestCase
{
    /** Leantime's to-do fields the tests match against, as Presets::suggest() gets them. */
    private const FIELDS = [
        'sprint' => ['name' => 'Sprint'],
        'id' => ['name' => 'Id'], 'headline' => ['name' => 'Title'], 'description' => ['name' => 'Description'],
        'type' => ['name' => 'Type'], 'editorId' => ['name' => 'Assigned To'], 'priority' => ['name' => 'Priority'],
        'date' => ['name' => 'Created On'], 'dateToFinish' => ['name' => 'Due Date'], 'status' => ['name' => 'Status'],
        'tags' => ['name' => 'Tags'], 'projectName' => ['name' => 'Project'], 'planHours' => ['name' => 'Planned Hours'],
        'storypoints' => ['name' => 'Effort'], 'hourRemaining' => ['name' => 'Hours Left'], 'editFrom' => ['name' => 'Work Start'],
    ];

    public function test_a_monday_board_without_item_ids_says_how_to_get_them(): void
    {
        $presets = new Presets;
        $headings = ['Name', 'Subitems', 'Person', 'Status', 'Date', 'Group', 'Board', 'Parent item'];
        $monday = $presets->recognise($headings, 'tickets');

        $this->assertSame('text.import_monday_no_item_id', $presets->missingKeyHint($monday, $headings));
        $this->assertNull($presets->missingKeyHint($monday, [...$headings, 'Item ID']), 'with the column, a re-import updates');
        $this->assertNull($presets->missingKeyHint($monday, [...$headings, 'Item ID'], [['Name' => 'Fix the fence', 'Item ID' => '101']]));
        $this->assertSame('text.import_monday_no_item_id', $presets->missingKeyHint($monday, [...$headings, 'Item ID'], [
            ['Name' => 'Fix the fence', 'Item ID' => '101'],
            ['Name' => 'Buy posts', 'Item ID' => ''],
        ]), 'a subitem without an ID would be added again');
        $this->assertSame('Item ID (auto generated)', $presets->keyColumn($monday, [...$headings, 'Item ID (auto generated)']), 'the column\'s other name');
        $this->assertSame('Issue key', $presets->keyColumn($presets->all()['jira'], ['Summary', 'Issue key']), 'a preset that names one heading');
        $this->assertNull($presets->missingKeyHint($presets->all()['jira'], ['Summary']), 'a tool without the hint');
        $this->assertNull($presets->missingKeyHint(null, $headings));
    }

    public function test_a_monday_board_is_recognised_and_its_usual_columns_matched(): void
    {
        $presets = new Presets;
        $headings = ['Name', 'Subitems', 'Person', 'Status', 'Date', 'Timeline - Start', 'Timeline - End', 'Owner', 'Group', 'Board', 'Parent item'];
        $monday = $presets->recognise($headings, 'tickets');
        $this->assertSame(['monday', 'monday.com'], [$monday['id'] ?? null, $monday['name'] ?? null]);
        $this->assertSame('monday', $presets->recognise(array_diff($headings, ['Subitems']))['id'] ?? null, 'a board without subitems');
        $this->assertNull($presets->recognise(['Name', 'Person', 'Status', 'Date']), 'a plain table with monday-like headings');

        $this->assertSame([
            'Name' => 'headline', 'Person' => 'editorId', 'Status' => 'status', 'Date' => 'dateToFinish',
            'Timeline - Start' => 'editFrom', 'Timeline - End' => 'editTo', 'Board' => 'projectName',
        ], $presets->suggest($headings, self::FIELDS + ['editTo' => ['name' => 'Work End']], $monday, 'tickets'), 'Person first; Owner isn\'t a second assignee');

        $choices = $presets->valueChoices($monday, [['sourceField' => 'Status', 'leantimeField' => 'status']], [['Status' => 'Working on it'], ['Status' => 'Stuck'], ['Status' => 'Done'], ['Status' => 'Executed']]);
        $this->assertSame(['kind:inprogress', 'kind:inprogress', 'kind:done'], array_column($choices, 'to'));
    }
}
