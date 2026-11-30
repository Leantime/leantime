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
 * - the tool's key column (Jira's Issue key) passed along, so the import remembers it.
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
     *     beforeChoice: string,
     *     undecided: bool,
     *     reviewedValues: array<int|string, array<string, mixed>>
     * }
     */
    public function review(array $values, array $fields, string $entity, ?int $projectId, array $fixes, string $beforeChoice): array
    {
        $headings = $this->headings($values);
        $recognised = $this->presets->recognise($headings, $entity);
        $beforeChoice = in_array($beforeChoice, ['update', 'new'], true) ? $beforeChoice : '';

        // Only the step below says which to-do a row updates: a column of that name from a file
        // or from rows an assistant passed is dropped.
        foreach ($values as &$row) {
            unset($row[Connector::IMPORTED_ID]);
        }
        unset($row);

        // Rows a former import of this tool's file made to-dos from. Not when the file's own Id
        // column is matched: that already says which to-dos to update.
        $keyColumn = $entity === 'tickets' ? $this->presets->keyColumn($recognised, $headings) : null;
        $refColumn = $keyColumn !== null ? $this->presets->refColumn($recognised, $headings) : null;
        $idMatched = in_array('id', array_column($fields, 'leantimeField'), true);
        $importedBefore = [];
        if ($keyColumn !== null && ! $idMatched) {
            $refsByKey = [];
            foreach ($values as $row) {
                $refsByKey[trim((string) ($row[$keyColumn] ?? ''))] = $refColumn !== null ? trim((string) ($row[$refColumn] ?? '')) : null;
            }
            $importedBefore = $this->connector->importedBefore((string) $recognised['id'], $refsByKey);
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
        // The key goes along as a field of its own, so the import remembers it with each to-do.
        $parseFields = $fields;
        if ($keyColumn !== null && ! $idMatched) {
            $parseFields[] = ['sourceField' => $keyColumn, 'leantimeField' => Connector::SOURCE_KEY.':'.$recognised['id']];
            if ($refColumn !== null) {
                $parseFields[] = ['sourceField' => $refColumn, 'leantimeField' => Connector::SOURCE_REF.':'.$recognised['id']];
            }
        }

        // Time columns of a known export (Jira's estimates, in seconds) are read as hours. The
        // check table still shows the file's value under each one.
        $inHours = $this->presets->inHours($recognised, $this->reviewFixes->apply($values, $fixes));
        $flags = $this->connector->parseValues($parseFields, $inHours, $entity, $projectId);
        $flags = is_array($flags) ? $flags : [];
        $problems = $this->connector->reviewProblems($flags);

        $undecided = $importedBefore !== [] && $beforeChoice === '';
        if ($undecided) {
            $ask = sprintf($this->language->__(count($importedBefore) === 1 ? 'text.import_before_choose_one' : 'text.import_before_choose'), count($importedBefore));
            $flags[] = $ask;
            $problems['general'][] = $ask;
        }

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
            'beforeChoice' => $beforeChoice,
            'undecided' => $undecided,
            'reviewedValues' => $reviewedValues,
        ];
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
        return array_values(array_diff(array_map('strval', array_keys((array) (reset($values) ?: []))), [Connector::ROW_KEY]));
    }
}
