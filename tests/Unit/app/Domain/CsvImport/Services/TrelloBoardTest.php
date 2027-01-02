<?php

namespace Unit\app\Domain\CsvImport\Services;

use Leantime\Core\Language;
use Leantime\Domain\CsvImport\Exceptions\ImportFileException;
use Leantime\Domain\CsvImport\Services\FileReader;
use Leantime\Domain\CsvImport\Services\TableBuilder;
use Leantime\Domain\CsvImport\Services\TrelloBoard;
use Unit\TestCase;

/**
 * A Trello board export (JSON) read as rows: lists, cards, their checklist items, and what is left out.
 */
final class TrelloBoardTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<int, string> Files written by the test. */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    /**
     * A Trello id made at a given time: the first 8 hex digits are the Unix time.
     */
    private static function id(string $time, int $n): string
    {
        return sprintf('%08x%016x', strtotime($time), $n);
    }

    /**
     * A small board as Trello exports it, with made-up people and cards.
     *
     * @return array<string, mixed>
     */
    private function board(): array
    {
        return [
            'id' => self::id('2026-01-05 09:00:00 UTC', 1),
            'name' => 'Garden club',
            'lists' => [
                ['id' => 'l-done', 'name' => 'Done', 'pos' => 3000, 'closed' => false],
                ['id' => 'l-todo', 'name' => 'To Do', 'pos' => 1000, 'closed' => false],
                ['id' => 'l-old', 'name' => 'Old ideas', 'pos' => 4000, 'closed' => true],
            ],
            'labels' => [
                ['id' => 'lb-1', 'name' => 'Volunteers', 'color' => 'green'],
                ['id' => 'lb-2', 'name' => '', 'color' => 'red'],
            ],
            'members' => [
                ['id' => 'm-1', 'fullName' => 'Sam Rivera', 'username' => 'samrivera'],
                ['id' => 'm-2', 'fullName' => 'Priya Nair', 'username' => 'priyanair'],
            ],
            'customFields' => [
                ['id' => 'cf-1', 'name' => 'Budget', 'type' => 'number'],
                ['id' => 'cf-2', 'name' => 'Size', 'type' => 'list', 'options' => [['id' => 'o-1', 'value' => ['text' => 'Large']]]],
                ['id' => 'cf-3', 'name' => 'Approved', 'type' => 'checkbox'],
            ],
            'cards' => [
                [
                    'id' => self::id('2026-01-12 10:30:00 UTC', 2), 'idList' => 'l-done', 'pos' => 1, 'closed' => false,
                    'name' => 'Book the hall', 'desc' => 'Saturday morning', 'due' => '2026-02-01T17:00:00.000Z', 'start' => null,
                    'idMembers' => ['m-2'], 'idLabels' => [], 'shortUrl' => 'https://trello.com/c/hall',
                ],
                [
                    'id' => self::id('2026-01-10 08:00:00 UTC', 3), 'idList' => 'l-todo', 'pos' => 2, 'closed' => false,
                    'name' => 'Order seeds', 'desc' => '', 'due' => null, 'start' => '2026-01-20T00:00:00.000Z',
                    'idMembers' => ['m-1', 'm-2'], 'idLabels' => ['lb-1', 'lb-2'], 'shortUrl' => 'https://trello.com/c/seeds',
                    'customFieldItems' => [
                        ['idCustomField' => 'cf-1', 'value' => ['number' => '250']],
                        ['idCustomField' => 'cf-2', 'idValue' => 'o-1'],
                        ['idCustomField' => 'cf-3', 'value' => ['checked' => 'true']],
                    ],
                ],
                ['id' => self::id('2026-01-11 08:00:00 UTC', 4), 'idList' => 'l-todo', 'pos' => 3, 'closed' => true, 'name' => 'Archived card', 'idMembers' => [], 'idLabels' => []],
                ['id' => self::id('2026-01-11 09:00:00 UTC', 5), 'idList' => 'l-old', 'pos' => 1, 'closed' => false, 'name' => 'On an archived list', 'idMembers' => [], 'idLabels' => []],
            ],
            'checklists' => [
                [
                    'id' => 'ch-1', 'idCard' => self::id('2026-01-10 08:00:00 UTC', 3), 'name' => 'Shopping', 'pos' => 1,
                    'checkItems' => [
                        ['id' => self::id('2026-01-10 08:05:00 UTC', 7), 'name' => 'Tomatoes', 'state' => 'incomplete', 'pos' => 2, 'idMember' => 'm-1', 'due' => null],
                        ['id' => self::id('2026-01-10 08:04:00 UTC', 6), 'name' => 'Beans', 'state' => 'complete', 'pos' => 1],
                    ],
                ],
            ],
            'actions' => [
                ['type' => 'commentCard', 'data' => ['text' => 'Second comment', 'card' => ['id' => self::id('2026-01-10 08:00:00 UTC', 3)]]],
                ['type' => 'commentCard', 'data' => ['text' => 'First comment', 'card' => ['id' => self::id('2026-01-10 08:00:00 UTC', 3)]]],
                ['type' => 'updateCard', 'data' => ['card' => ['id' => self::id('2026-01-10 08:00:00 UTC', 3)]]],
            ],
        ];
    }

    private function reader(): FileReader
    {
        $language = $this->make(Language::class, [
            '__' => fn (string $index, string $default = ''): string => $index.'|%s',
        ]);

        return new FileReader(new TableBuilder($language), $language);
    }

    private function file(string $bytes): string
    {
        $path = sys_get_temp_dir().'/lt-import-'.uniqid().'.json';
        file_put_contents($path, $bytes);
        $this->files[] = $path;

        return $path;
    }

    public function test_lists_and_cards_come_in_board_order_each_card_followed_by_its_checklist_items(): void
    {
        $table = $this->reader()->read($this->file("\xEF\xBB\xBF".json_encode($this->board())));

        $this->assertSame('trello', $table->format);
        $this->assertSame(1, $table->headerRow);
        $this->assertSame(
            ['Name', 'Status', 'Assigned to', 'Due date', 'Start date', 'Description', 'Type', 'Board', 'Created',
                'Budget', 'Size', 'Approved', 'Labels', 'Labels (2)', 'Due complete', 'Archived', 'Checklist', 'Other members', 'Comments', 'Link', 'Parent', 'Card ID'],
            $table->headers,
            'what people read first; custom fields by name; one Labels column per label of the card with the most; the ids last'
        );

        $this->assertSame(['To Do', 'Order seeds', 'Beans', 'Tomatoes', 'Archived card', 'Done', 'Book the hall', 'On an archived list'], array_column($table->rows, 'Name'), 'each list before its cards; the To Do list is left of Done; checklist items in their order; archived cards too, an archived list without a row');
        $this->assertSame([TrelloBoard::TYPE_LIST, 'l-todo', 'Garden club', ''], [$table->rows[0]['Type'], $table->rows[0]['Card ID'], $table->rows[0]['Board'], $table->rows[0]['Created']], 'a list has no Created date: a milestone made of it takes its dates from its cards');
        $this->assertSame(['Garden club'], array_values(array_unique(array_column($table->rows, 'Board'))), 'every row names the board');
        $this->assertSame(2, $table->archived, 'an archived card and the card of an archived list are counted');
    }

    public function test_a_card_row_holds_its_list_members_labels_dates_and_custom_fields(): void
    {
        $seeds = $this->reader()->read($this->file(json_encode($this->board())))->rows[1];

        $this->assertSame(self::id('2026-01-10 08:00:00 UTC', 3), $seeds['Card ID']);
        $this->assertSame(TrelloBoard::TYPE_CARD, $seeds['Type']);
        $this->assertSame('To Do', $seeds['Status'], 'the card\'s list');
        $this->assertSame('Sam Rivera', $seeds['Assigned to'], 'the first member');
        $this->assertSame('Priya Nair', $seeds['Other members']);
        $this->assertSame(['Volunteers', 'red'], [$seeds['Labels'], $seeds['Labels (2)']], 'a label without a name is its colour');
        $this->assertSame('2026-01-20T00:00:00.000Z', $seeds['Start date']);
        $this->assertSame('2026-01-10T08:00:00Z', $seeds['Created'], 'from the card\'s id');
        $this->assertSame(['250', 'Large', 'Yes'], [$seeds['Budget'], $seeds['Size'], $seeds['Approved']]);
        $this->assertSame("First comment\n\nSecond comment", $seeds['Comments'], 'oldest first; Trello exports newest first');
        $this->assertSame('l-todo', $seeds['Parent'], 'the card\'s list');
        $this->assertSame('', $seeds['Due complete']);
    }

    public function test_a_checklist_item_row_points_at_its_card(): void
    {
        $rows = $this->reader()->read($this->file(json_encode($this->board())))->rows;

        $this->assertSame(TrelloBoard::TYPE_CHECKLIST_ITEM, $rows[2]['Type']);
        $this->assertSame(['Beans', 'Complete', ''], [$rows[2]['Name'], $rows[2]['Status'], $rows[2]['Assigned to']]);
        $this->assertSame(['Tomatoes', 'Incomplete', 'Sam Rivera'], [$rows[3]['Name'], $rows[3]['Status'], $rows[3]['Assigned to']]);
        $this->assertSame($rows[1]['Card ID'], $rows[3]['Parent']);
        $this->assertSame('Shopping', $rows[3]['Checklist']);
    }

    public function test_json_that_isnt_a_trello_board_is_refused_with_how_to_export_one(): void
    {
        $json = ['{"tasks": [{"name": "A"}]}', '{"name": "Board", "lists": [], "cards": ', '{}', '[{"name": "A"}]', str_repeat(" \n", 20).'{"name": "A"}'];
        foreach ($json as $json) {
            try {
                $this->reader()->read($this->file($json));
                $this->fail('read: '.$json);
            } catch (ImportFileException $e) {
                $this->assertSame('notification.import_file_json|%s', $e->getMessage());
            }
        }
    }

    public function test_a_board_too_large_to_import_is_refused_before_it_is_decoded(): void
    {
        $language = $this->make(Language::class, ['__' => fn (string $index, string $default = ''): string => $index.'|%s']);
        $reader = new FileReader(new TableBuilder($language), $language, FileReader::MAX_CELLS, 100);

        $this->expectException(ImportFileException::class);
        $reader->read($this->file(json_encode($this->board())));
    }

    public function test_a_stored_trello_table_keeps_its_archived_count(): void
    {
        $table = $this->reader()->read($this->file(json_encode($this->board())));

        $this->assertSame(2, \Leantime\Domain\CsvImport\Models\ImportTable::fromArray($table->toArray())->archived);
    }

    public function test_a_custom_field_named_like_a_board_column_gets_its_own_column(): void
    {
        $board = $this->board();
        $board['customFields'][] = ['id' => 'cf-4', 'name' => 'parent', 'type' => 'text'];
        $board['customFields'][] = ['id' => 'cf-5', 'name' => 'Description', 'type' => 'text'];
        $board['cards'][1]['customFieldItems'][] = ['idCustomField' => 'cf-4', 'value' => ['text' => 'Spring plan']];
        $board['cards'][1]['customFieldItems'][] = ['idCustomField' => 'cf-5', 'value' => ['text' => 'Short note']];

        $table = $this->reader()->read($this->file(json_encode($board)));

        $this->assertContains('parent (custom field)', $table->headers);
        $this->assertContains('Description (custom field)', $table->headers);
        $this->assertSame(['Spring plan', 'Short note'], [$table->rows[1]['parent (custom field)'], $table->rows[1]['Description (custom field)']], 'its values are kept');
        $this->assertSame('l-todo', $table->rows[1]['Parent'], 'the board\'s own Parent column keeps the card links');
        $this->assertSame($table->rows[1]['Card ID'], $table->rows[2]['Parent']);
        $this->assertSame('', $table->rows[1]['Description']);
    }

    public function test_a_board_without_cards_says_so(): void
    {
        $board = $this->board();
        $board['cards'] = [];

        $this->expectExceptionMessage('notification.import_trello_no_cards|%s');
        $this->reader()->read($this->file(json_encode($board)));
    }

    public function test_archived_cards_come_in_marked_archived(): void
    {
        $rows = array_column($this->reader()->read($this->file(json_encode($this->board())))->rows, null, 'Name');

        $this->assertSame(['Yes', 'l-todo', 'To Do'], [$rows['Archived card']['Archived'], $rows['Archived card']['Parent'], $rows['Archived card']['Status']], 'an archived card stays in its list');
        $this->assertSame(['Yes', ''], [$rows['On an archived list']['Archived'], $rows['On an archived list']['Parent']], 'an archived list is no row, so its card has no list to go into');
        $this->assertSame(['', ''], [$rows['Order seeds']['Archived'], $rows['Beans']['Archived']], 'open cards and checklist items');
        $this->assertNotContains('Old ideas', array_column($this->reader()->read($this->file(json_encode($this->board())))->rows, 'Name'), 'an archived list is no row');
    }

    public function test_the_checklist_items_of_an_archived_card_are_archived_too(): void
    {
        $board = $this->board();
        foreach ($board['cards'] as &$card) {
            $card['closed'] = true;
        }
        unset($card);
        $rows = array_column($this->reader()->read($this->file(json_encode($board)))->rows, 'Archived', 'Name');

        $this->assertSame(['Yes', 'Yes'], [$rows['Beans'], $rows['Tomatoes']], 'an unticked item of an archived card is not open work');
    }

    public function test_a_board_with_only_archived_cards_is_read(): void
    {
        $board = $this->board();
        foreach ($board['cards'] as &$card) {
            $card['closed'] = true;
        }
        unset($card);

        $table = $this->reader()->read($this->file(json_encode($board)));

        $this->assertSame(4, $table->archived);
        $this->assertSame(['Yes'], array_values(array_unique(array_column(array_filter($table->rows, fn (array $row): bool => $row['Type'] === TrelloBoard::TYPE_CARD), 'Archived'))));
    }

    public function test_text_is_read_as_csv_even_when_it_is_a_board(): void
    {
        // The MCP import tools pass CSV text; a board's File step notes wouldn't reach them.
        $this->assertSame('csv', $this->reader()->readText(json_encode(['name' => 'B', 'lists' => [], 'cards' => []], JSON_PRETTY_PRINT))->format);
    }

    public function test_a_csv_whose_first_heading_starts_with_a_bracket_is_still_read_as_csv(): void
    {
        $table = $this->reader()->read($this->file("[Title],Status\nTask,Done\n"));

        $this->assertSame('csv', $table->format);
        $this->assertSame(['[Title]', 'Status'], $table->headers);
    }

    public function test_a_label_member_or_comment_named_0_is_kept(): void
    {
        $board = $this->board();
        $board['labels'][] = ['id' => 'lb-0', 'name' => '0', 'color' => 'blue'];
        $board['members'][] = ['id' => 'm-0', 'fullName' => '0'];
        $board['cards'][1]['idLabels'] = ['lb-0'];
        $board['cards'][1]['idMembers'] = ['m-1', 'm-0'];
        $board['actions'] = [['type' => 'commentCard', 'data' => ['text' => '0', 'card' => ['id' => $board['cards'][1]['id']]]]];

        $seeds = $this->reader()->read($this->file(json_encode($board)))->rows[1];

        $this->assertSame(['0', '0', '0'], [$seeds['Labels'], $seeds['Other members'], $seeds['Comments']]);
    }

    public function test_a_custom_field_numbered_like_a_board_column_can_t_take_its_place(): void
    {
        $board = $this->board();
        $board['customFields'][] = ['id' => 'cf-6', 'name' => 'Card ID (2)', 'type' => 'text'];
        $board['customFields'][] = ['id' => 'cf-7', 'name' => 'Parent (2)', 'type' => 'text'];
        $board['cards'][1]['customFieldItems'][] = ['idCustomField' => 'cf-6', 'value' => ['text' => 'X-1']];
        $board['cards'][1]['customFieldItems'][] = ['idCustomField' => 'cf-7', 'value' => ['text' => 'Y-1']];

        $table = $this->reader()->read($this->file(json_encode($board)));

        $this->assertContains('Card ID (2) (custom field)', $table->headers);
        $this->assertContains('Parent (2) (custom field)', $table->headers);
        $this->assertSame('Card ID', (new \Leantime\Domain\CsvImport\Services\Presets)->keyColumn(['id' => 'trello', 'key' => 'Card ID'], $table->headers));
    }

    public function test_a_board_with_more_cells_than_an_import_may_hold_is_refused_before_the_table_is_built(): void
    {
        $language = $this->make(Language::class, ['__' => fn (string $index, string $default = ''): string => $index.'|%s']);
        $reader = new FileReader(new TableBuilder($language), $language, 20);

        $this->expectExceptionMessage('notification.import_file_too_large|20');
        $reader->read($this->file(json_encode($this->board())));
    }

    public function test_custom_fields_sharing_a_name_keep_their_own_columns(): void
    {
        $board = $this->board();
        $board['customFields'][] = ['id' => 'cf-8', 'name' => 'Budget', 'type' => 'text'];
        $board['cards'][1]['customFieldItems'][] = ['idCustomField' => 'cf-8', 'value' => ['text' => 'from grant']];

        $seeds = $this->reader()->read($this->file(json_encode($board)))->rows[1];

        $this->assertSame(['250', 'from grant'], [$seeds['Budget'], $seeds['Budget (2)']]);
    }

    public function test_a_custom_field_named_like_a_board_column_with_invisible_characters_can_t_take_its_place(): void
    {
        $board = $this->board();
        $board['customFields'][] = ['id' => 'cf-9', 'name' => "Card\u{00A0}ID", 'type' => 'text'];
        $board['customFields'][] = ['id' => 'cf-10', 'name' => "\u{200B}Parent", 'type' => 'text'];
        $board['cards'][1]['customFieldItems'][] = ['idCustomField' => 'cf-9', 'value' => ['text' => 'X-1']];
        $board['cards'][1]['customFieldItems'][] = ['idCustomField' => 'cf-10', 'value' => ['text' => 'Y-1']];

        $table = $this->reader()->read($this->file(json_encode($board)));

        $this->assertSame(['X-1', 'Y-1'], [$table->rows[1]['Card ID (custom field)'], $table->rows[1]['Parent (custom field)']]);
        $this->assertSame(self::id('2026-01-10 08:00:00 UTC', 3), $table->rows[1]['Card ID'], 'the key column keeps the card\'s id');
        $this->assertSame($table->rows[1]['Card ID'], $table->rows[2]['Parent']);
    }

    public function test_a_card_whose_due_date_is_marked_complete_says_so(): void
    {
        $board = $this->board();
        $board['cards'][0]['dueComplete'] = true;

        $hall = $this->reader()->read($this->file(json_encode($board)))->rows[6];

        $this->assertSame(['Book the hall', 'Yes'], [$hall['Name'], $hall['Due complete']]);
    }

    public function test_a_link_card_keeps_its_link_as_name_and_gets_it_as_description(): void
    {
        $board = $this->board();
        $board['cards'][] = ['id' => self::id('2026-01-13 08:00:00 UTC', 8), 'idList' => 'l-todo', 'pos' => 4, 'closed' => false, 'name' => 'https://example.test/seed-catalogue', 'desc' => '', 'idMembers' => [], 'idLabels' => []];
        $board['cards'][] = ['id' => self::id('2026-01-13 09:00:00 UTC', 9), 'idList' => 'l-done', 'pos' => 2, 'closed' => false, 'name' => 'Hall booking form', 'cardRole' => 'link', 'desc' => 'Signed copy', 'idMembers' => [], 'idLabels' => []];

        $table = $this->reader()->read($this->file(json_encode($board)));
        $byName = array_column($table->rows, null, 'Name');

        $this->assertSame('https://example.test/seed-catalogue', $byName['https://example.test/seed-catalogue']['Description'], 'a card that is only a link');
        $this->assertSame('Signed copy', $byName['Hall booking form']['Description'], 'a description of its own stays, and the card isn\'t counted');
        $this->assertSame(1, $table->linkCards);
        $this->assertSame(1, \Leantime\Domain\CsvImport\Models\ImportTable::fromArray($table->toArray())->linkCards, 'kept with the stored table');
        $this->assertSame('', $table->rows[1]['Description'], 'an ordinary card without a description stays without one');
    }
}
