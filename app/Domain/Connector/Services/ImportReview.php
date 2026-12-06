<?php

namespace Leantime\Domain\Connector\Services;

use Leantime\Core\Language;
use Leantime\Domain\Connector\Models\ImportResult;
use Leantime\Domain\CsvImport\Services\Presets;

/**
 * The check step of an import, for the import pages and for the MCP import tools alike: reads
 * the rows with the person's matching and choices, says what needs a fix, and imports the rows
 * once nothing does.
 *
 * What it adds to Connector::parseValues():
 * - the person's choices ("Change several rows at once") applied to the rows;
 * - a recognised tool's time columns read as hours (Jira's estimates are in seconds);
 * - rows a former import of the same tool's file made to-dos from: they update those to-dos or
 *   come in as new ones, as the person chooses; until they choose, nothing can be imported;
 * - the tool's key column (Jira's Issue key) passed along, so the import remembers it;
 * - the tool's structure (see structure()): Jira's epics as milestones, as the person chooses,
 *   with the work that belongs to them inside; sub-tasks as subtasks of their to-do; and sprints
 *   by name, new ones created as the person chooses.
 */
class ImportReview
{
    public function __construct(
        private Connector $connector,
        private Presets $presets,
        private ReviewFixes $reviewFixes,
        private ReviewTable $reviewTable,
        private Integrations $integrations,
        private Language $language,
    ) {}

    /**
     * The value translations of the tool a file comes from, as choices the person can undo:
     * Jira's "To Do" becomes a new status, "Highest" Critical.
     *
     * @param  array<string, mixed>|null  $preset  The recognised preset.
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column matches.
     * @param  array<int|string, array<string, mixed>>  $values  The rows as in the file.
     * @return array<string, array{column: string, from: string, to: string}> Keyed by ReviewFixes::fixKey().
     */
    public function presetChoices(?array $preset, array $fields, array $values): array
    {
        $choices = [];
        foreach ($preset !== null ? $this->presets->valueChoices($preset, $fields, $values) : [] as $choice) {
            $choices[ReviewFixes::fixKey($choice['column'], $choice['from'])] = $choice;
        }

        return $choices;
    }

    /**
     * The tool a file comes from, recognised by its headings, or null.
     *
     * @param  array<int|string, array<string, mixed>>  $values  The rows as in the file.
     * @return array<string, mixed>|null
     */
    public function recognise(array $values, string $entity): ?array
    {
        return $this->presets->recognise($this->headings($values), $entity);
    }

    /**
     * Reviews the rows.
     *
     * @param  array<int|string, array<string, mixed>>  $values  The rows as in the file.
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column matches.
     * @param  string  $entity  What the rows are (tickets, milestones, …).
     * @param  int|null  $projectId  The project for rows that name none.
     * @param  array<string, array{column: string, from: string, to: string}>  $fixes  The person's choices.
     * @param  string  $beforeChoice  For rows imported before: "update", "new", or "" (not chosen yet).
     * @param  array<string, string>  $choices  The file's structure: "epics" => "milestones" or "todos", "newSprints" => "create" or "leave" ("" or missing: not chosen yet).
     * @param  bool  $keepForImport  Store rows that pass for the import page's import step. An assistant's tool imports from "reviewedValues" in the same request instead, so it keeps nothing.
     * @return array{
     *     entity: string,
     *     values: array<int|string, array<string, mixed>>,
     *     fields: array<int, array{sourceField: string, leantimeField: string}>,
     *     parseFields: array<int, array{sourceField: string, leantimeField: string}>,
     *     flags: array<int, string>,
     *     problems: array{cells: array<int, array<string, array<int, string>>>, general: array<int, string>, fixable: array<string, mixed>},
     *     fixes: array<string, array{column: string, from: string, to: string}>,
     *     fixChoices: array{open: array<int, array<string, mixed>>, applied: array<int, array<string, mixed>>},
     *     table: array<string, mixed>,
     *     preset: array<string, mixed>|null,
     *     importedBefore: array<string, int>,
     *     importedBeforeMilestones: int,
     *     beforeChoice: string,
     *     undecided: bool,
     *     reviewedValues: array<int|string, array<string, mixed>>,
     *     structure: array{epics: int, epicChoice: string, inMilestones: int, subtasks: int, withoutParent: int, newSprints: array<int, array<string, mixed>>, sprintChoice: string}
     * }
     */
    public function review(array $values, array $fields, string $entity, ?int $projectId, array $fixes, string $beforeChoice, array $choices = [], bool $keepForImport = false): array
    {
        $epicChoice = in_array($choices['epics'] ?? '', ['milestones', 'todos'], true) ? (string) $choices['epics'] : '';
        $sprintChoice = in_array($choices['newSprints'] ?? '', ['create', 'leave'], true) ? (string) $choices['newSprints'] : '';
        $headings = $this->headings($values);
        $recognised = $this->presets->recognise($headings, $entity);
        $beforeChoice = in_array($beforeChoice, ['update', 'new'], true) ? $beforeChoice : '';

        // Only the step below says which to-do a row updates: a column of that name from a file
        // or from rows an assistant passed is dropped.
        foreach ($values as &$row) {
            foreach (Connector::REVIEW_KEYS as $reviewKey) {
                unset($row[$reviewKey]);
            }
        }
        unset($row);

        // Rows a former import of this tool's file made to-dos from. Not when the file's own Id
        // column is matched: that already says which to-dos to update.
        $keyColumn = $entity === 'tickets' ? $this->presets->keyColumn($recognised, $headings) : null;
        $refColumn = $keyColumn !== null ? $this->presets->refColumn($recognised, $headings) : null;
        $idMatched = in_array('id', array_column($fields, 'leantimeField'), true);
        // Epics, sub-tasks and what they belong to (the person chooses what epics become). First:
        // an epic updates the milestone an earlier import made of it, not a to-do.
        $structure = $this->structure($recognised, $fields, $values, $keyColumn, $refColumn, $entity, $epicChoice);
        $importedBefore = [];
        $milestoneKeys = [];
        if ($keyColumn !== null && ! $idMatched) {
            $refsByKey = [];
            foreach ($values as $row) {
                $key = trim((string) ($row[$keyColumn] ?? ''));
                $refsByKey[$key] = $refColumn !== null ? trim((string) ($row[$refColumn] ?? '')) : null;
                if (($row[Connector::ROW_KIND] ?? '') === 'milestone') {
                    $milestoneKeys[] = $key;
                }
            }
            $importedBefore = $this->connector->importedBefore((string) $recognised['id'], $refsByKey, $milestoneKeys);
        }
        if ($importedBefore !== [] && $beforeChoice === 'update') {
            foreach ($values as &$row) {
                $id = $importedBefore[trim((string) ($row[$keyColumn] ?? ''))] ?? null;
                if ($id !== null) {
                    $row[Connector::IMPORTED_ID] = (string) $id;
                }
            }
            unset($row);
            // First, where the check table shows a file's own Id column: "Updates #2146".
            array_unshift($fields, ['sourceField' => Connector::IMPORTED_ID, 'leantimeField' => 'id']);
        }
        $this->connector->withChoices(['newSprints' => $sprintChoice]);

        // The key goes along as a field of its own, so the import remembers it with each to-do.
        $parseFields = $fields;
        if ($keyColumn !== null && ! $idMatched) {
            $parseFields[] = ['sourceField' => $keyColumn, 'leantimeField' => Connector::SOURCE_KEY.':'.$recognised['id']];
            if ($refColumn !== null) {
                $parseFields[] = ['sourceField' => $refColumn, 'leantimeField' => Connector::SOURCE_REF.':'.$recognised['id']];
            }
        }

        // Time columns of a known export (Jira's estimates, in seconds) matched to an hours field
        // are read as hours. The check table still shows the file's value under each one.
        $inHours = $this->presets->inHours($recognised, $this->reviewFixes->apply($values, $fixes), $fields);
        $flags = $this->connector->parseValues($parseFields, $inHours, $entity, $projectId, $keepForImport);
        $flags = is_array($flags) ? $flags : [];
        $problems = $this->connector->reviewProblems($flags);

        $undecided = $importedBefore !== [] && $beforeChoice === '';
        if ($undecided) {
            $ask = sprintf($this->language->__(count($importedBefore) === 1 ? 'text.import_before_choose_one' : 'text.import_before_choose'), count($importedBefore));
            $flags[] = $ask;
            $problems['general'][] = $ask;
        }
        if ($structure['epics'] > 0 && $epicChoice === '') {
            $undecided = true;
            $ask = sprintf($this->language->__($structure['epics'] === 1 ? 'text.import_epics_choose_one' : 'text.import_epics_choose'), $structure['epics']);
            $flags[] = $ask;
            $problems['general'][] = $ask;
        }
        $structure['newSprints'] = $this->connector->newSprints();
        $structure['sprintChoice'] = $sprintChoice;

        $leantimeFields = $this->integrations->getEntityFields($entity);
        $reviewedValues = $this->connector->reviewedValues();

        return [
            'entity' => $entity,
            'values' => $values,
            'fields' => $fields,
            'parseFields' => $parseFields,
            'flags' => $flags,
            'problems' => $problems,
            'fixes' => $fixes,
            'fixChoices' => $this->reviewFixes->choices($entity, $fields, $values, $problems['fixable'], $fixes, $leantimeFields),
            'table' => $this->reviewTable->build($entity, $fields, $values, $reviewedValues, $problems, $leantimeFields),
            'preset' => $recognised,
            'importedBefore' => $importedBefore,
            // Of those, the epics that update a milestone (the others update to-dos).
            'importedBeforeMilestones' => count(array_intersect_key($importedBefore, array_flip($milestoneKeys))),
            'beforeChoice' => $beforeChoice,
            'undecided' => $undecided,
            'reviewedValues' => $reviewedValues,
            'structure' => $structure,
        ];
    }

    /**
     * How a recognised tool's rows hang together (the preset's "structure"), marked on the rows
     * for the import (see Connector's ROW_KIND and the keys after it):
     * - epics (by the Type column) become milestones when the person chose so; the rows whose
     *   parent is an epic go into its milestone;
     * - sub-tasks whose parent is a to-do become its subtasks; a sub-task without one comes in
     *   as a to-do;
     * - a parent that isn't in the file counts when an earlier import of the tool made it.
     *
     * @param  array<string, mixed>|null  $preset  The recognised preset.
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column matches.
     * @param  array<int|string, array<string, mixed>>  $values  Rows; epics and sub-tasks get their kind and links.
     * @return array{epics: int, epicChoice: string, inMilestones: int, subtasks: int, withoutParent: int}
     */
    private function structure(?array $preset, array $fields, array &$values, ?string $keyColumn, ?string $refColumn, string $entity, string $epicChoice): array
    {
        $info = ['epics' => 0, 'epicChoice' => $epicChoice, 'inMilestones' => 0, 'subtasks' => 0, 'withoutParent' => 0];
        $config = (array) ($preset['structure'] ?? []);
        $typeColumn = null;
        foreach ($fields as $item) {
            if ($item['leantimeField'] === 'type') {
                $typeColumn = $item['sourceField'];
            }
        }
        if ($entity !== 'tickets' || $config === [] || $keyColumn === null || $typeColumn === null) {
            return $info;
        }

        $headings = $this->headings($values);
        $find = function (array $names) use ($headings): ?string {
            foreach ($names as $name) {
                foreach ($headings as $heading) {
                    if (mb_strtolower(Presets::baseHeading($heading)) === mb_strtolower((string) $name)) {
                        return $heading;
                    }
                }
            }

            return null;
        };
        $parentColumn = $find((array) ($config['parent'] ?? []));
        $parentIdColumn = $find((array) ($config['parentId'] ?? []));
        $lower = fn (array $list) => array_map(fn ($value) => mb_strtolower(trim((string) $value)), $list);
        $epicTypes = $lower((array) ($config['epics'] ?? []));
        $subtaskTypes = $lower((array) ($config['subtasks'] ?? []));
        $typeOf = fn (array $row) => mb_strtolower(trim((string) ($row[$typeColumn] ?? '')));

        $inFile = [];
        $keyOfRef = [];
        foreach ($values as $row) {
            $key = trim((string) ($row[$keyColumn] ?? ''));
            if ($key === '') {
                continue;
            }
            $inFile[$key] = in_array($typeOf($row), $epicTypes, true);
            if ($refColumn !== null && trim((string) ($row[$refColumn] ?? '')) !== '') {
                $keyOfRef[trim((string) $row[$refColumn])] = $key;
            }
        }
        // The parent's key, or (Jira Cloud's Parent column holds its Issue id) the key of that id.
        $parentOf = function (array $row) use ($parentColumn, $parentIdColumn, $keyOfRef): string {
            $key = $parentColumn !== null ? trim((string) ($row[$parentColumn] ?? '')) : '';
            if ($key === '' && $parentIdColumn !== null) {
                $key = $keyOfRef[trim((string) ($row[$parentIdColumn] ?? ''))] ?? '';
            }

            return $key;
        };

        $outside = [];
        foreach ($values as $row) {
            $parentKey = $parentOf($row);
            if ($parentKey !== '' && ! isset($inFile[$parentKey])) {
                $outside[] = $parentKey;
            }
        }
        $imported = $outside !== [] ? $this->connector->importedParents((string) $preset['id'], $outside) : [];

        $asMilestones = $epicChoice === 'milestones';
        foreach ($values as &$row) {
            $type = $typeOf($row);
            if (in_array($type, $epicTypes, true)) {
                $info['epics']++;
                if ($asMilestones) {
                    $row[Connector::ROW_KIND] = 'milestone';
                    $row[$typeColumn] = 'milestone';
                }

                continue;
            }

            $isSubtask = in_array($type, $subtaskTypes, true);
            $parentKey = $parentOf($row);
            $parentIsEpic = $parentKey !== '' && (isset($inFile[$parentKey]) ? $inFile[$parentKey] : ($imported[$parentKey]['milestone'] ?? false));
            if ($parentIsEpic && $asMilestones && isset($inFile[$parentKey])) {
                $row[Connector::MILESTONE_KEY] = $parentKey;
                $info['inMilestones']++;
            } elseif ($parentIsEpic && ! isset($inFile[$parentKey])) {
                // A milestone an earlier import made from the epic.
                $row[Connector::MILESTONE_ID] = (string) $imported[$parentKey]['id'];
                $info['inMilestones']++;
            } elseif ($isSubtask && $parentKey !== '' && ! $parentIsEpic && (isset($inFile[$parentKey]) || isset($imported[$parentKey]))) {
                $row[Connector::ROW_KIND] = 'subtask';
                $row[$typeColumn] = 'subtask';
                if (isset($inFile[$parentKey])) {
                    $row[Connector::PARENT_KEY] = $parentKey;
                } else {
                    $row[Connector::PARENT_ID] = (string) $imported[$parentKey]['id'];
                }
                $info['subtasks']++;

                continue;
            }

            if ($isSubtask) {
                $info['withoutParent']++;
            }
        }
        unset($row);

        return $info;
    }

    /**
     * Imports the rows of a review that found nothing to fix.
     *
     * @param  array<string, mixed>  $review  What review() returned.
     * @return ImportResult|false False when the review still needs a fix.
     */
    public function import(array $review): ImportResult|false
    {
        if ($review['flags'] !== []) {
            return false;
        }

        return $this->connector->importValues($review['parseFields'], $review['reviewedValues'], $review['entity']);
    }

    /**
     * The file's column headings, from its rows.
     *
     * @param  array<int|string, array<string, mixed>>  $values
     * @return array<int, string>
     */
    private function headings(array $values): array
    {
        return array_values(array_diff(array_map('strval', array_keys((array) (reset($values) ?: []))), [Connector::ROW_KEY, ...Connector::REVIEW_KEYS]));
    }
}
