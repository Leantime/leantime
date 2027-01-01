<?php

namespace Leantime\Domain\CsvImport\Services;

use Carbon\CarbonImmutable;

/**
 * Turns a Trello board export (Board menu → Print, export and share → Export as JSON) into
 * rows, so the import's Match and Check steps read it like a spreadsheet.
 *
 * Each open list is a row (Type List), followed by its open cards, each followed by a row per item
 * of its checklists:
 * - Name, Description, Due date, Start date and the card's custom fields come from the card;
 * - Status is the card's list, or Complete / Incomplete for a checklist item;
 * - Board is the board's name on every row, so the board can become a project;
 * - Due complete is Yes when the card's due date is marked complete;
 * - Assigned to is the card's first member (Other members holds the rest);
 * - Labels repeat once per label, so every one of them can become a tag;
 * - Created is when Trello made the card (it is in the card's id);
 * - Type (List, Card or Checklist item) and Parent (a card's list, a checklist item's card) let
 *   the trello preset make lists statuses or milestones, as the person chooses, and checklist
 *   items subtasks of their card.
 *
 * A link card (a card whose name is only a link, without a description) keeps the link as its
 * name and gets it as its description too; linkCards() says how many.
 *
 * A list row has no Created date: a list is made when the board is set up, so a list that
 * becomes a milestone takes its dates from its cards.
 *
 * A custom field named like one of these columns (any case) gets "(custom field)" after its name,
 * so it never takes the place of the board's own column.
 *
 * Archived cards and the cards of archived lists come in too, with Yes in the Archived column, so
 * the import gives them the project's Archived status; so do their checklist items. A card of an archived list has no Parent:
 * an archived list isn't a row. archived() says how many cards are archived.
 */
class TrelloBoard
{
    public const TYPE_LIST = 'List';

    public const TYPE_CARD = 'Card';

    public const TYPE_CHECKLIST_ITEM = 'Checklist item';

    /**
     * Headings every board gets, in this order: what people read first, then the card's custom
     * fields and one Labels column per label, then the ids that link rows (LAST_HEADINGS).
     */
    private const HEADINGS = ['Name', 'Status', 'Assigned to', 'Due date', 'Start date', 'Description', 'Type', 'Board', 'Created'];

    /** Headings after the custom fields and labels. */
    private const LAST_HEADINGS = ['Due complete', 'Archived', 'Checklist', 'Other members', 'Comments', 'Link', 'Parent', 'Card ID'];

    private int $archived = 0;

    private int $linkCards = 0;

    /**
     * Whether decoded JSON is a Trello board export: a board with its lists and cards.
     *
     * @param  mixed  $data  The decoded JSON.
     */
    public static function isBoard(mixed $data): bool
    {
        return is_array($data)
            && is_array($data['lists'] ?? null)
            && is_array($data['cards'] ?? null)
            && isset($data['name']);
    }

    /**
     * The board as rows under one heading row, as TableBuilder::build() takes them.
     *
     * @param  array<string, mixed>  $board  A decoded board export (see isBoard()).
     * @param  int  $maxCells  Most cells the rows may hold (rows times columns).
     * @return array<int, array<int, string>> Row number (1 = headings) => cells.
     *
     * @throws \OverflowException When the rows would hold more than $maxCells cells; checked
     *                            before the table is built.
     */
    public function grid(array $board, int $maxCells = PHP_INT_MAX): array
    {
        $this->archived = 0;
        $this->linkCards = 0;
        $boardName = trim((string) ($board['name'] ?? ''));

        $lists = [];
        foreach ($this->records($board, 'lists') as $list) {
            $lists[(string) ($list['id'] ?? '')] = $list;
        }
        $labels = [];
        foreach ($this->records($board, 'labels') as $label) {
            $name = trim((string) ($label['name'] ?? ''));
            // A label without a name is only a colour on the card; the colour is what people see.
            $labels[(string) ($label['id'] ?? '')] = $name !== '' ? $name : trim((string) ($label['color'] ?? ''));
        }
        $members = [];
        foreach ($this->records($board, 'members') as $member) {
            $members[(string) ($member['id'] ?? '')] = trim((string) ($member['fullName'] ?? $member['username'] ?? ''));
        }
        $checklists = [];
        foreach ($this->records($board, 'checklists') as $checklist) {
            $checklists[(string) ($checklist['idCard'] ?? '')][] = $checklist;
        }
        $comments = [];
        foreach ($this->records($board, 'actions') as $action) {
            if (($action['type'] ?? '') === 'commentCard' && isset($action['data']['card']['id'])) {
                $comments[(string) $action['data']['card']['id']][] = trim((string) ($action['data']['text'] ?? ''));
            }
        }
        $customFields = [];
        foreach ($this->records($board, 'customFields') as $field) {
            $options = [];
            foreach ((array) ($field['options'] ?? []) as $option) {
                $options[(string) ($option['id'] ?? '')] = (string) ($option['value']['text'] ?? '');
            }
            $customFields[(string) ($field['id'] ?? '')] = ['name' => trim((string) ($field['name'] ?? '')), 'options' => $options];
        }

        $cards = [];
        foreach ($this->records($board, 'cards') as $card) {
            $list = $lists[(string) ($card['idList'] ?? '')] ?? null;
            $archived = ! empty($card['closed']) || ! empty($list['closed']);
            if ($archived) {
                $this->archived++;
            }
            $cards[] = $card + ['__list' => $list, '__archived' => $archived, '__listArchived' => ! empty($list['closed'])];
        }
        // Left to right, top to bottom, as the board shows them. Each open list comes before its
        // cards (only when the board has cards: a board without any has nothing to import).
        $openLists = $cards === [] ? [] : array_filter($lists, fn (array $list): bool => empty($list['closed']));
        foreach ($openLists as $list) {
            $cards[] = ['__list' => $list, '__isList' => true];
        }
        usort($cards, fn (array $a, array $b): int => [(float) ($a['__list']['pos'] ?? 0), empty($a['__isList']), (float) ($a['pos'] ?? 0)]
            <=> [(float) ($b['__list']['pos'] ?? 0), empty($b['__isList']), (float) ($b['pos'] ?? 0)]);

        $rows = [];
        $mostLabels = 0;
        $fieldHeadings = [];
        foreach ($cards as $card) {
            if (! empty($card['__isList'])) {
                $listId = (string) ($card['__list']['id'] ?? '');
                $rows[] = [
                    'Card ID' => $listId,
                    'Type' => self::TYPE_LIST,
                    'Name' => trim((string) ($card['__list']['name'] ?? '')),
                    'Board' => $boardName,
                ];

                continue;
            }
            $cardId = (string) ($card['id'] ?? '');
            $name = (string) ($card['name'] ?? '');
            $description = (string) ($card['desc'] ?? '');
            // A link card: Trello shows the page it links to; the link is all the export has.
            if (trim($description) === '' && preg_match('#^https?://\S+$#i', trim($name)) === 1) {
                $this->linkCards++;
                $description = trim($name);
            }
            $cardMembers = array_values(array_filter(array_map(fn ($id): string => $members[(string) $id] ?? '', (array) ($card['idMembers'] ?? [])), self::filled(...)));
            $cardLabels = array_values(array_filter(array_map(fn ($id): string => $labels[(string) $id] ?? '', (array) ($card['idLabels'] ?? [])), self::filled(...)));
            $mostLabels = max($mostLabels, count($cardLabels));

            $fields = [];
            foreach ((array) ($card['customFieldItems'] ?? []) as $item) {
                $field = $customFields[(string) ($item['idCustomField'] ?? '')] ?? null;
                if ($field === null || $field['name'] === '') {
                    continue;
                }
                // By the field's id: two fields can share a name, and each keeps its own column.
                $fieldId = (string) $item['idCustomField'];
                $fields[$fieldId] = $this->customFieldValue($item, $field['options']);
                $fieldHeadings[$fieldId] = $field['name'];
            }

            $rows[] = [
                'Card ID' => $cardId,
                'Type' => self::TYPE_CARD,
                'Name' => $name,
                'Description' => $description,
                'Status' => trim((string) ($card['__list']['name'] ?? '')),
                'Board' => $boardName,
                'Assigned to' => $cardMembers[0] ?? '',
                'Due date' => (string) ($card['due'] ?? ''),
                'Start date' => (string) ($card['start'] ?? ''),
                'Created' => $this->createdAt($cardId),
                // An archived list isn't a row, so its cards have no list to go into.
                'Parent' => empty($card['__listArchived']) ? (string) ($card['__list']['id'] ?? '') : '',
                'Due complete' => ! empty($card['dueComplete']) ? 'Yes' : '',
                'Archived' => ! empty($card['__archived']) ? 'Yes' : '',
                'Checklist' => '',
                'Other members' => implode(', ', array_slice($cardMembers, 1)),
                'Comments' => implode("\n\n", array_reverse(array_filter($comments[$cardId] ?? [], self::filled(...)))),
                'Link' => (string) ($card['shortUrl'] ?? $card['url'] ?? ''),
                '__labels' => $cardLabels,
                '__fields' => $fields,
            ];

            $cardChecklists = $checklists[$cardId] ?? [];
            usort($cardChecklists, fn (array $a, array $b): int => (float) ($a['pos'] ?? 0) <=> (float) ($b['pos'] ?? 0));
            foreach ($cardChecklists as $checklist) {
                $items = array_filter((array) ($checklist['checkItems'] ?? []), is_array(...));
                usort($items, fn (array $a, array $b): int => (float) ($a['pos'] ?? 0) <=> (float) ($b['pos'] ?? 0));
                foreach ($items as $item) {
                    $rows[] = [
                        'Card ID' => (string) ($item['id'] ?? ''),
                        'Type' => self::TYPE_CHECKLIST_ITEM,
                        'Name' => (string) ($item['name'] ?? ''),
                        'Status' => ($item['state'] ?? '') === 'complete' ? 'Complete' : 'Incomplete',
                        'Assigned to' => $members[(string) ($item['idMember'] ?? '')] ?? '',
                        'Due date' => (string) ($item['due'] ?? ''),
                        'Created' => $this->createdAt((string) ($item['id'] ?? '')),
                        'Board' => $boardName,
                        'Parent' => $cardId,
                        // An archived card's open items must not come in as open work.
                        'Archived' => ! empty($card['__archived']) ? 'Yes' : '',
                        'Checklist' => trim((string) ($checklist['name'] ?? '')),
                    ];
                }
            }
        }

        // Each column: a heading and where its cells come from (the row, a custom field or a label).
        $reserved = array_map(mb_strtolower(...), array_merge(self::HEADINGS, self::LAST_HEADINGS, ['Labels']));
        $columns = array_map(fn (string $heading): array => [$heading, 'row', $heading], self::HEADINGS);
        foreach ($fieldHeadings as $fieldId => $name) {
            // Compared the way the import reads and finds columns (invisible characters cleaned,
            // any case, without a "(2)" numbering), so "card id", "Card\u{00A0}ID" or "Parent (2)"
            // can't be taken for the board's own column. Fields sharing a name are numbered by
            // TableBuilder like any repeated heading.
            $name = TableBuilder::cleanHeading($name);
            $heading = in_array(mb_strtolower(Presets::baseHeading($name)), $reserved, true) ? $name.' (custom field)' : $name;
            $columns[] = [$heading, 'field', (string) $fieldId];
        }
        for ($i = 0; $i < $mostLabels; $i++) {
            $columns[] = ['Labels', 'label', $i];
        }
        foreach (self::LAST_HEADINGS as $heading) {
            $columns[] = [$heading, 'row', $heading];
        }

        if (count($rows) * count($columns) > $maxCells) {
            throw new \OverflowException('The board has more cells than an import may hold.');
        }

        $grid = [1 => array_column($columns, 0)];
        foreach ($rows as $index => $row) {
            $grid[$index + 2] = array_map(fn (array $column): string => (string) match ($column[1]) {
                'field' => $row['__fields'][$column[2]] ?? '',
                'label' => $row['__labels'][$column[2]] ?? '',
                default => $row[$column[2]] ?? '',
            }, $columns);
        }

        return $grid;
    }

    /**
     * How many archived cards the last grid() holds (archived lists' cards included).
     */
    public function archived(): int
    {
        return $this->archived;
    }

    /**
     * How many link cards the last grid() read (see the class description).
     */
    public function linkCards(): int
    {
        return $this->linkCards;
    }

    /**
     * Whether a name or text has something in it ("0" does; array_filter's default drops it).
     */
    private static function filled(string $value): bool
    {
        return $value !== '';
    }

    /**
     * The records of one part of the board, skipping anything that isn't a record.
     *
     * @param  array<string, mixed>  $board
     * @return array<int, array<string, mixed>>
     */
    private function records(array $board, string $part): array
    {
        return array_values(array_filter((array) ($board[$part] ?? []), is_array(...)));
    }

    /**
     * A custom field's value on a card as text: a dropdown's chosen option, a checkbox as Yes
     * or No, a date as Trello wrote it.
     *
     * @param  array<string, mixed>  $item  The card's customFieldItems entry.
     * @param  array<string, string>  $options  The field's dropdown options by id.
     */
    private function customFieldValue(array $item, array $options): string
    {
        if (isset($item['idValue'])) {
            return $options[(string) $item['idValue']] ?? '';
        }
        $value = (array) ($item['value'] ?? []);
        if (array_key_exists('checked', $value)) {
            return $value['checked'] === 'true' || $value['checked'] === true ? 'Yes' : 'No';
        }

        return (string) ($value['text'] ?? $value['number'] ?? $value['date'] ?? '');
    }

    /**
     * When Trello made a card or checklist item: the first 8 hex digits of its id are the
     * Unix time it was made.
     */
    private function createdAt(string $id): string
    {
        if (! preg_match('/^[0-9a-f]{24}$/i', $id)) {
            return '';
        }

        return CarbonImmutable::createFromTimestampUTC((int) hexdec(substr($id, 0, 8)))->format('Y-m-d\TH:i:s\Z');
    }
}
