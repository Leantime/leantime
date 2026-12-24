<?php

namespace Leantime\Domain\CsvImport\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Leantime\Core\Events\DispatchesEvents;
use Leantime\Core\Language;
use Leantime\Domain\Connector\Services\Connector;
use Leantime\Domain\Connector\Services\ImportDates;
use Symfony\Component\Yaml\Yaml;

/**
 * Presets for exports of other tools (CsvImport/Presets/{tool}.yaml): how to recognise a file,
 * which of its columns go to which Leantime field, and what its values mean in Leantime.
 *
 * Nothing is applied on its own. The matching step says when it recognises a file, and the
 * person opts in with "Match the columns for me"; the value translations then show on the check
 * step as choices they can undo.
 */
class Presets
{
    use DispatchesEvents;

    /** Fields never suggested: a matched Id updates existing items, so that is always a choice. */
    private const NEVER_SUGGESTED = ['id', 'itemId'];

    /** Fields that take several columns: Tags combines their values, Sprint takes the last one with a value. */
    private const MULTI_COLUMN_FIELDS = ['tags', 'sprint'];

    /** @var array<string, array<string, mixed>>|null Presets by id, common.yaml excluded. */
    private ?array $presets = null;

    /** @var array<string, array<int, string>>|null Field => headings that usually mean it. */
    private ?array $common = null;

    /** @var array<int, string>|null The entities whose field keys common.yaml uses. */
    private ?array $commonEntities = null;

    /**
     * All presets, by id. Plugins add theirs through the "presets" filter.
     *
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        if ($this->presets !== null) {
            return $this->presets;
        }

        $presets = [];
        foreach (glob(__DIR__.'/../Presets/*.yaml') ?: [] as $path) {
            if (basename($path) === 'common.yaml') {
                continue;
            }
            $preset = $this->load($path);
            if ($preset !== null) {
                $presets[(string) $preset['id']] = $preset;
            }
        }

        $presets = self::dispatch_filter('presets', $presets);

        return $this->presets = is_array($presets) ? $presets : [];
    }

    /**
     * The tools Leantime recognises exports of, for the upload page's "Moving from another tool?"
     * help: one per tool name, with how to export there (the language key
     * text.import_from_{preset id}). When a tool has several presets, the one whose id is the
     * tool's wins (Trello's board export before its CSV). A tool without steps is left out, so a
     * plugin's preset shows once it adds its own. Sorted by name.
     *
     * @param  Language  $language  To read each tool's steps.
     * @return array<string, array{name: string, steps: string}> Keyed by the tool's slug ("mondaycom"),
     *                                                           which ?from= and the docs' anchors use.
     */
    public function tools(Language $language): array
    {
        $tools = [];
        foreach ($this->all() as $id => $preset) {
            $name = trim((string) ($preset['name'] ?? ''));
            $slug = Str::slug($name);
            // Only presets with steps take part, so a tool's preset without steps doesn't hide one with.
            $steps = $language->__('text.import_from_'.$id, self::NO_STEPS);
            if ($slug === '' || $steps === self::NO_STEPS) {
                continue;
            }
            if (! isset($tools[$slug]) || (string) $id === $slug) {
                $tools[$slug] = ['name' => $name, 'steps' => $steps];
            }
        }
        uasort($tools, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return $tools;
    }

    /** What Language::__() returns for a tool without export steps. */
    private const NO_STEPS = "\0no-steps";

    /**
     * The preset a file's headings belong to, or null. The best match wins when several qualify.
     *
     * @param  array<int, string>  $headings  The file's column headings.
     * @param  string|null  $entity  Only presets that can import this entity, when given.
     * @return array<string, mixed>|null
     */
    public function recognise(array $headings, ?string $entity = null): ?array
    {
        $have = array_map(fn (string $heading) => mb_strtolower(self::baseHeading($heading)), $headings);
        $best = null;
        $bestShare = 0.0;

        foreach ($this->all() as $preset) {
            if ($entity !== null && ! in_array($entity, (array) ($preset['entities'] ?? []), true)) {
                continue;
            }
            $expected = array_map(fn ($heading) => mb_strtolower((string) $heading), (array) ($preset['recognise']['headings'] ?? []));
            if ($expected === []) {
                continue;
            }
            $share = count(array_intersect($expected, $have)) / count($expected);
            if ($share >= (float) ($preset['recognise']['minimum'] ?? 1.0) && $share > $bestShare) {
                $best = $preset;
                $bestShare = $share;
            }
        }

        return $best;
    }

    /**
     * What a recognised tool's rows are when its preset can import only one thing (every tool's
     * export is to-dos), so the File step can start on it, saying so; null for no preset, or one
     * that imports more than one kind of row.
     *
     * @param  array<string, mixed>|null  $preset  The recognised preset, if any.
     * @return string|null An entity key (tickets).
     */
    public function defaultEntity(?array $preset): ?string
    {
        $entities = array_values(array_filter(array_map(strval(...), (array) ($preset['entities'] ?? [])), fn (string $entity) => $entity !== ''));

        return count($entities) === 1 ? $entities[0] : null;
    }

    /**
     * Suggested column matches: the preset's columns first, then the entity's own field names,
     * then headings that usually mean a field (common.yaml, only for the entities its field keys
     * belong to). Only the entity's fields are suggested. Each field gets one column, except
     * fields that combine.
     *
     * @param  array<int, string>  $headings  The file's column headings.
     * @param  array<string, array<string, mixed>>  $leantimeFields  The entity's fields.
     * @param  array<string, mixed>|null  $preset  The recognised preset, if any.
     * @param  string  $entity  The entity being imported (tickets, milestones, ideas, …).
     * @return array<string, string> Heading => Leantime field key.
     */
    public function suggest(array $headings, array $leantimeFields, ?array $preset, string $entity): array
    {
        $byName = [];
        $add = function (string $name, string $field) use (&$byName, $leantimeFields): void {
            if ($name !== '' && isset($leantimeFields[$field])) {
                $byName[mb_strtolower($name)] ??= $field;
            }
        };

        foreach ((array) ($preset['columns'] ?? []) as $heading => $field) {
            $add((string) $heading, (string) $field);
        }
        foreach ($leantimeFields as $key => $field) {
            foreach (array_merge([(string) ($field['name'] ?? '')], (array) ($field['aliases'] ?? [])) as $name) {
                $add((string) $name, (string) $key);
            }
        }
        // The same field key means different things per entity (an idea's "description" is its
        // title), so the usual headings only apply to the entities they were written for.
        if (in_array($entity, $this->commonEntities(), true)) {
            foreach ($this->common() as $field => $names) {
                foreach ($names as $name) {
                    $add($name, $field);
                }
            }
        }

        // Columns the preset knows Leantime can't import yet (Jira's Sprint holds Jira sprint names)
        // are never suggested, even when a Leantime field has the same name.
        $leftovers = array_map(fn ($heading) => mb_strtolower((string) $heading), (array) ($preset['leftovers'] ?? []));

        // The preset's own columns take their field first, wherever they are in the file: Asana's
        // Assignee Email wins Assigned To over its Assignee, which only shows a name.
        $presetHeadings = array_map(fn ($heading) => mb_strtolower((string) $heading), array_keys((array) ($preset['columns'] ?? [])));
        $isPresets = fn ($heading) => in_array(mb_strtolower(self::baseHeading((string) $heading)), $presetHeadings, true);
        $ordered = array_merge(array_filter($headings, $isPresets), array_filter($headings, fn ($heading) => ! $isPresets($heading)));

        // A tool whose title column is named by its owner (Notion's first column): that column is
        // the title when no other column is, even when its name ("Summary", "Notes") suggests
        // another field. Decided first, so that other field can still go to a column of its own.
        $first = (string) ($headings[array_key_first($headings)] ?? '');
        $firstIsTitle = ! empty($preset['titleFirstColumn']) && $first !== '' && isset($leantimeFields['headline']);
        foreach ($firstIsTitle ? $headings : [] as $heading) {
            $base = mb_strtolower(self::baseHeading((string) $heading));
            if ((string) $heading !== $first && ! in_array($base, $leftovers, true) && ($byName[$base] ?? null) === 'headline') {
                $firstIsTitle = false;
                break;
            }
        }

        $suggested = [];
        $taken = [];
        if ($firstIsTitle) {
            $suggested[$first] = 'headline';
            $taken['headline'] = true;
        }
        foreach ($ordered as $heading) {
            if ($firstIsTitle && (string) $heading === $first) {
                continue;
            }
            $base = mb_strtolower(self::baseHeading((string) $heading));
            if (in_array($base, $leftovers, true)) {
                continue;
            }
            $field = $byName[$base] ?? null;
            if ($field === null || in_array($field, self::NEVER_SUGGESTED, true)) {
                continue;
            }
            if (isset($taken[$field]) && ! in_array($field, self::MULTI_COLUMN_FIELDS, true)) {
                continue;
            }
            $suggested[(string) $heading] = $field;
            $taken[$field] = true;
        }

        // In the file's column order, as the matching page lists them.
        $inFileOrder = [];
        foreach ($headings as $heading) {
            if (isset($suggested[(string) $heading])) {
                $inFileOrder[(string) $heading] = $suggested[(string) $heading];
            }
        }

        return $inFileOrder;
    }

    /**
     * The preset's value translations for the values a file has, as check-step choices:
     * one per distinct value of a matched status, priority or type column that the preset knows.
     *
     * @param  array<string, mixed>  $preset  The recognised preset.
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column matches.
     * @param  array<int|string, array<string, mixed>>  $rows  The rows as in the file.
     * @return array<int, array{column: string, from: string, to: string}>
     */
    public function valueChoices(array $preset, array $fields, array $rows): array
    {
        $choices = [];
        foreach ($fields as $match) {
            $map = [];
            foreach ((array) ($preset['values'][$match['leantimeField']] ?? []) as $from => $to) {
                $map[mb_strtolower((string) $from)] = (string) $to;
            }
            if ($map === []) {
                continue;
            }

            $seen = [];
            foreach ($rows as $row) {
                $value = trim((string) ($row[$match['sourceField']] ?? ''));
                $to = $map[mb_strtolower($value)] ?? null;
                if ($value === '' || $to === null || isset($seen[$value])) {
                    continue;
                }
                $seen[$value] = true;
                $choices[] = [
                    'column' => (string) $match['sourceField'],
                    'from' => $value,
                    'to' => $match['leantimeField'] === 'status' ? 'kind:'.$to : $to,
                ];
            }
        }

        return $choices;
    }

    /** Leantime fields that hold hours, so the only ones a time column in seconds or milliseconds is converted for. */
    private const HOUR_FIELDS = ['planHours', 'hourRemaining'];

    /**
     * The rows with the preset's time columns read as hours: Jira exports estimates in seconds,
     * ClickUp in milliseconds
     * (8 hours = 28800). Only a column matched to an hours field is converted; matched to
     * anything else (kept in the description, a plugin field, or nothing) it keeps the file's
     * value. Cells that aren't a number are left for the review to flag.
     *
     * @param  array<string, mixed>|null  $preset  The recognised preset, if any.
     * @param  array<int|string, array<string, mixed>>  $rows  The rows.
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @return array<int|string, array<string, mixed>>
     */
    public function inHours(?array $preset, array $rows, array $fields): array
    {
        // How many of the column's unit make an hour: Jira's seconds, ClickUp's milliseconds.
        $units = ['seconds' => 3600, 'milliseconds' => 3600000];
        $toHours = [];
        foreach ($units as $unit => $perHour) {
            $named = array_map(fn ($heading) => mb_strtolower((string) $heading), (array) ($preset[$unit] ?? []));
            foreach ($fields as $field) {
                $heading = $field['sourceField'];
                if (in_array($field['leantimeField'], self::HOUR_FIELDS, true) && in_array(mb_strtolower(self::baseHeading($heading)), $named, true)) {
                    $toHours[$heading] = $perHour;
                }
            }
        }
        if ($toHours === []) {
            return $rows;
        }

        foreach ($rows as &$row) {
            // Only the estimate columns: a row also carries values the check step sets, such as the
            // list of values skipped for now, which aren't text.
            foreach ($toHours as $heading => $perHour) {
                $value = $row[$heading] ?? null;
                $cell = is_scalar($value) ? trim((string) $value) : '';
                if ($cell === '' || ! is_numeric($cell)) {
                    continue;
                }
                $row[$heading] = rtrim(rtrim(number_format((float) $cell / $perHour, 2, '.', ''), '0'), '.');
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * A link Notion writes after a linked page's title: a Notion address (notion.so, a workspace's
     * notion.site, notion.com) or an exported page (.html, or .md in older exports). An exported
     * page's file name ends in an encoded space and the page's id ("Garden%20a1b2c3.md"), so a title
     * with a file name in brackets ("Update install docs (README.md)") stays as written.
     */
    private const PAGE_LINK = '/(?<!\s)\s*+\((?:https?:\/\/(?:[\w-]+\.)*notion\.(?:so|site|com)\/[^)\s]*|[^()\s]*%20[0-9a-f]{6,}\.(?:html|md))\)/u';

    /**
     * A date as Notion writes it ("July 30, 2024", "Jul 30, 2024", "July 30, 2024 1:30 PM
     * (GMT+5:30)", "July 30, 2024 13:30 (EST)", a range "August 12, 2024 10:30 AM → 10:45 AM" or
     * "August 12, 2024 → August 14, 2024"), as a date Leantime reads: a day "2024-07-30"; a time
     * with its zone "2024-07-30T13:30:00+05:30"; a time without a zone "2024-07-30 13:30", which is
     * read in the importing person's time zone like any file's. Null when it isn't one.
     *
     * @param  string  $text  The cell.
     * @param  bool  $end  Whether the range's end is wanted (a due or end date), else its start.
     */
    public static function writtenDate(string $text, bool $end): ?string
    {
        $zone = null;
        if (preg_match('/\(((?:GMT|UTC)(?:[+-]\d{1,2}(?::\d{2})?)?|[A-Z]{2,5})\)/', $text, $match)) {
            $zone = self::zone($match[1]);
            if ($zone === null) {
                return null;
            }
            $text = trim(str_replace($match[0], '', $text));
        }
        $parts = array_map('trim', explode('→', $text, 2));
        $start = $parts[0];
        $hasEnd = $end && isset($parts[1]) && $parts[1] !== '';
        $part = $hasEnd ? $parts[1] : $start;
        // "→ 10:45 AM" or "→ 14:45": the end is a time on the start's day.
        $timeOnly = (bool) preg_match('/^\d{1,2}:\d{2}(?:\s*[AP]M)?$/i', $part);
        if ($timeOnly && preg_match('/^([A-Za-z]+ \d{1,2}, \d{4})/', $start, $day)) {
            $part = $day[1].' '.$part;
        }

        $date = self::writtenMoment($part, $zone);
        if ($date === null) {
            return null;
        }
        [$moment, $hasTime] = $date;
        // "11:30 PM → 12:15 AM" ends the next day.
        if ($hasEnd && $timeOnly && $hasTime && ($from = self::writtenMoment($start, $zone)) !== null && $moment < $from[0]) {
            $moment = $moment->addDay();
        }

        return ! $hasTime ? $moment->format('Y-m-d') : ($zone !== null ? $moment->format('Y-m-d\TH:i:sP') : $moment->format('Y-m-d H:i'));
    }

    /**
     * A day or a moment in Notion's written form, and whether it has a time.
     *
     * @return array{0: CarbonImmutable, 1: bool}|null
     */
    private static function writtenMoment(string $part, ?string $zone): ?array
    {
        $formats = ['F j, Y g:i A' => true, 'F j, Y G:i' => true, 'F j, Y H:i' => true, 'F j, Y' => false,
            'M j, Y g:i A' => true, 'M j, Y G:i' => true, 'M j, Y H:i' => true, 'M j, Y' => false];
        foreach ($formats as $format => $hasTime) {
            try {
                $date = CarbonImmutable::createFromFormat('!'.$format, $part, $zone ?? 'UTC');
            } catch (\Exception) {
                continue;
            }
            if ($date !== null && strcasecmp($date->format($format), $part) === 0) {
                return [$date, $hasTime];
            }
        }

        return null;
    }

    /**
     * A Notion date in a numeric format (Month/Day/Year and the like), which writtenDate() doesn't
     * read, made ready for the import's own date reading. Null when there's nothing to change.
     *
     * - A day ("08/12/2024", "2024/08/12") becomes "2024-08-12". Month/Day/Year and Day/Month/Year
     *   are read in the person's date format, as the import reads a day alone.
     * - A day with a time, in 12 or 24 hours ("08/12/2024 10:30 AM", "2024-08-12 22:30"), becomes
     *   "2024-08-12 10:30", read in the importing person's time zone. A time zone after the time
     *   ("(GMT+2)") is used instead: "2024-08-12T10:30:00+02:00".
     * - A range ("08/12/2024 → 08/14/2024") gives its end or its start. An end that's only a time
     *   ("08/12/2024 10:30 AM → 11:15 AM") is that time on the start's day, or on the next day when
     *   the range runs past midnight ("2024-08-12 11:15"), as writtenDate() reads a range. It keeps
     *   its time, so a range in another time zone ends on the right day for the person importing.
     * - A day or time that isn't real ("2024-02-30", "25:00") is kept as written, without its
     *   zone, for the check step to flag.
     *
     * @param  string  $text  The cell.
     * @param  bool  $end  Whether the column is a due or end date (a range gives its end).
     */
    private static function numericDate(string $text, bool $end): ?string
    {
        $zone = null;
        $parts = array_map(function (string $part) use (&$zone): string {
            $part = trim($part);
            if (preg_match('/^(.*\S)\s*\(([^()]+)\)$/', $part, $match) && ($found = self::zone(trim($match[2]))) !== null) {
                $zone ??= $found;

                return $match[1];
            }

            return $part;
        }, explode('→', $text, 2));

        $read = $parts[0];
        if (count($parts) === 2) {
            $read = $end && $parts[1] !== '' ? $parts[1] : $parts[0];
            if ($read === $parts[1] && ($day = self::rangeEndDay($parts[0], $parts[1])) !== null) {
                $read = $day.' '.self::clock($parts[1]);
            }
        }
        $read = self::dayAndTime($read, $zone) ?? self::day($read) ?? $read;

        return $read === trim($text) ? null : $read;
    }

    /**
     * A day with a time ("08/12/2024 10:30 AM", "2024-08-12 22:30") as "2024-08-12 10:30", or in
     * the given zone as "2024-08-12T10:30:00+02:00". Null when it isn't a real day with a real time.
     */
    private static function dayAndTime(string $text, ?string $zone): ?string
    {
        if (! preg_match('/^(\S+)\s+(\d{1,2}:\d{2}(?:\s*[AP]M)?)$/i', $text, $match)) {
            return null;
        }
        $day = self::day($match[1]);
        $time = self::clock($match[2]);
        if ($day === null || $time === null) {
            return null;
        }

        return $zone === null
            ? $day.' '.$time
            : CarbonImmutable::createFromFormat('!Y-m-d H:i', $day.' '.$time, $zone)->format('Y-m-d\TH:i:sP');
    }

    /**
     * A day in a numeric format as "2024-08-12": Year-Month-Day and Year/Month/Day as written,
     * Month/Day/Year and Day/Month/Year in the importing person's date format, as the import reads
     * a day alone. Null when it isn't a real day ("2024-02-30") or can't be read.
     */
    private static function day(string $text): ?string
    {
        if (preg_match('/^(\d{4})[\/-](\d{1,2})[\/-](\d{1,2})$/', $text, $match)) {
            [, $year, $month, $day] = array_map('intval', $match);

            return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
        }
        if (! preg_match('/^\d{1,2}[\/.-]\d{1,2}[\/.-]\d{4}$/', $text)) {
            return null;
        }
        try {
            return (new ImportDates)->parse($text)->format('Y-m-d');
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * A clock time as "HH:MM" ("9:05" → "09:05", "11:15 PM" → "23:15"), or null when it isn't a
     * real one ("24:00", "10:75", "13:00 PM"), which PHP's own parsing would roll over.
     */
    private static function clock(string $time): ?string
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})(?:\s*([AP]M))?$/i', trim($time), $match)) {
            return null;
        }
        $hour = (int) $match[1];
        $minute = (int) $match[2];
        $half = strtoupper($match[3] ?? '');
        if ($minute > 59 || ($half === '' ? $hour > 23 : $hour < 1 || $hour > 12)) {
            return null;
        }
        if ($half !== '') {
            $hour = $hour % 12 + ($half === 'PM' ? 12 : 0);
        }

        return sprintf('%02d:%02d', $hour, $minute);
    }

    /**
     * The day a range's time-only end falls on, as "2024-08-12" ("08/12/2024 10:30 AM", "11:15 AM"
     * → "2024-08-12"; "2024-08-12 23:30", "00:15" → "2024-08-13"). A day that can't be read
     * ("2024-02-30") is kept as written, for the check step to flag. Null when the end isn't only
     * a time or the start has no time after its day, or either time isn't a real one ("25:00").
     */
    private static function rangeEndDay(string $start, string $end): ?string
    {
        $time = '\d{1,2}:\d{2}(?:\s*[AP]M)?';
        if (! preg_match('/^'.$time.'$/i', $end) || ! preg_match('/^(\S+)\s+('.$time.')$/i', $start, $match)) {
            return null;
        }
        [, $day, $from] = $match;
        $endsAt = self::clock($end);
        $startsAt = self::clock($from);
        if ($endsAt === null || $startsAt === null) {
            return null;
        }
        $read = self::day($day);
        if ($read === null) {
            return $day;
        }

        return $endsAt < $startsAt ? CarbonImmutable::createFromFormat('!Y-m-d', $read)->addDay()->format('Y-m-d') : $read;
    }

    /**
     * A time zone Notion writes after a time ("GMT+5:30", "UTC", "EST") as an offset ("+05:30"),
     * or a zone name PHP knows. Null when it isn't one.
     */
    private static function zone(string $name): ?string
    {
        if (preg_match('/^(?:GMT|UTC)(?:([+-])(\d{1,2})(?::(\d{2}))?)?$/', $name, $match)) {
            return isset($match[1]) ? sprintf('%s%02d:%02d', $match[1], (int) $match[2], (int) ($match[3] ?? 0)) : '+00:00';
        }
        try {
            new \DateTimeZone($name);

            return $name;
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * The rows with a tool's own way of writing values read as plain ones (ClickUp's export):
     * - "empty": cells that say nothing ("null", "NaN") are empty;
     * - "lists": a list in brackets ("[Ada Park, Sam Rivera]", "[]") loses its brackets;
     * - "milliseconds": a time in milliseconds since 1970 in a column matched to a date field
     *   becomes a date. Created On keeps the moment ("2024-12-02T12:40:52Z"); a due, start or end
     *   date is the day it falls on for the person importing ("2024-12-02"), so it stays a whole
     *   day, not a time box. Matched to anything else, it stays (see inHours() for estimates).
     * - "pageLinks": the links Notion adds after a linked page's title ("Garden (https://www.
     *   notion.so/…)", "Garden (Garden%20a1b2….html)") are left out of every cell but those of a
     *   column matched to the description, where a link is part of the text;
     * - "writtenDates": dates written out with a time zone and as ranges, as Notion writes them
     *   ("July 30, 2024 1:30 PM (GMT+5:30) → 3:00 PM"), in a column matched to a date field,
     *   become a date: a due or end date takes the range's end, other dates its start;
     * - "sharedProject": see withSharedProject().
     * Other cells, and rows of files no preset recognises, stay as they are.
     *
     * @param  array<string, mixed>|null  $preset  The recognised preset, if any.
     * @param  array<int|string, array<string, mixed>>  $rows  The rows.
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @return array<int|string, array<string, mixed>>
     */
    public function cleaned(?array $preset, array $rows, array $fields): array
    {
        $empty = array_map(fn ($value) => mb_strtolower((string) $value), (array) ($preset['empty'] ?? []));
        $named = fn (string $key) => array_map(fn ($heading) => mb_strtolower((string) $heading), (array) ($preset[$key] ?? []));
        $lists = $named('lists');
        $milliseconds = [];
        foreach ($fields as $field) {
            if (in_array($field['leantimeField'], Connector::DATE_FIELDS, true) && in_array(mb_strtolower(self::baseHeading($field['sourceField'])), $named('milliseconds'), true)) {
                $milliseconds[$field['sourceField']] = $field['leantimeField'];
            }
        }
        $pageLinks = ! empty($preset['pageLinks']);
        // A link in a column matched to the description is part of its text. A column that names
        // a row's parent page loses it anyway, so the parent is still found by its title.
        $parentNames = array_map(fn ($heading) => mb_strtolower((string) $heading), (array) ($preset['structure']['parentName'] ?? []));
        $description = [];
        foreach ($pageLinks ? $fields : [] as $field) {
            if ($field['leantimeField'] === 'description' && ! in_array(mb_strtolower(self::baseHeading($field['sourceField'])), $parentNames, true)) {
                $description[$field['sourceField']] = true;
            }
        }
        $writtenDates = [];
        foreach (! empty($preset['writtenDates']) ? $fields : [] as $field) {
            if (in_array($field['leantimeField'], Connector::DATE_FIELDS, true)) {
                $writtenDates[$field['sourceField']] = $field['leantimeField'];
            }
        }
        if ($empty === [] && $lists === [] && $milliseconds === [] && ! $pageLinks && $writtenDates === []) {
            return $this->withSharedProject($preset, $rows, $fields);
        }

        foreach ($rows as &$row) {
            foreach ($row as $heading => $value) {
                if (! is_string($value)) {
                    continue;
                }
                $cell = trim($value);
                if (in_array(mb_strtolower($cell), $empty, true)) {
                    $cell = '';
                }
                if (in_array(mb_strtolower(self::baseHeading((string) $heading)), $lists, true) && preg_match('/^\[(.*)\]$/s', $cell, $match)) {
                    $cell = trim($match[1]);
                }
                if (isset($milliseconds[$heading]) && preg_match('/^\d{10,14}$/', $cell)) {
                    $moment = CarbonImmutable::createFromTimestampMsUTC((int) $cell);
                    $cell = $milliseconds[$heading] === 'date'
                        ? $moment->format('Y-m-d\TH:i:s\Z')
                        : $moment->setTimezone(dtHelper()->userNow()->getTimezone())->format('Y-m-d');
                }
                if ($pageLinks && ! isset($description[$heading])) {
                    $cell = trim((string) preg_replace(self::PAGE_LINK, '', $cell));
                }
                if (isset($writtenDates[$heading]) && $cell !== '') {
                    $end = in_array($writtenDates[$heading], ['dateToFinish', 'editTo'], true);
                    $read = self::writtenDate($cell, $end) ?? self::numericDate($cell, $end);
                    $cell = $read ?? $cell;
                }
                $row[$heading] = $cell === trim($value) ? $value : $cell;
            }
        }
        unset($row);

        return $this->withSharedProject($preset, $rows, $fields);
    }

    /**
     * The rows with the project the file was exported from, in the preset's sharedProject column
     * when it is matched to Project (Asana's "Projects"). A task in several projects names them
     * all, separated by commas ("Garden, Events"), and a subtask often names none.
     *
     * A project name may hold a comma ("Seeds, Bulbs and Tools"), so a cell is read as every run
     * of its comma-separated parts: "Events, Seeds, Bulbs and Tools" may be the project "Seeds,
     * Bulbs and Tools". The runs in every row that names a project are the shared ones; a run
     * inside a longer shared run ("Seeds" in "Seeds, Bulbs and Tools") is part of that name.
     * When exactly one shared name is left, each row that names a project and each empty one
     * gets it; the check table shows it. When none or several are left (tasks from many
     * projects, or every task in the same two), the cells stay as they are, and the check step
     * asks which project each one is. They also stay when a cell has more than MAX_PROJECT_PARTS
     * parts, since the runs grow with the square of the parts.
     *
     * @param  array<string, mixed>|null  $preset  The recognised preset, if any.
     * @param  array<int|string, array<string, mixed>>  $rows  The rows.
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @return array<int|string, array<string, mixed>>
     */
    private function withSharedProject(?array $preset, array $rows, array $fields): array
    {
        $named = array_map(fn ($heading) => mb_strtolower((string) $heading), (array) ($preset['sharedProject'] ?? []));
        $column = null;
        foreach ($fields as $field) {
            if ($field['leantimeField'] === 'projectName' && in_array(mb_strtolower(self::baseHeading($field['sourceField'])), $named, true)) {
                $column = $field['sourceField'];
                break;
            }
        }
        if ($column === null) {
            return $rows;
        }

        $shared = null;
        foreach ($rows as $row) {
            $cell = trim((string) ($row[$column] ?? ''));
            if ($cell === '') {
                continue;
            }
            $runs = self::commaRuns($cell);
            if ($runs === null) {
                return $rows;
            }
            $shared = $shared === null ? $runs : array_values(array_intersect($shared, $runs));
        }
        if ($shared === null) {
            return $rows;
        }
        // A shared run inside a longer shared run is a piece of that name.
        $inside = [];
        foreach ($shared as $other) {
            foreach (self::commaRuns($other) ?? [] as $run) {
                if ($run !== $other) {
                    $inside[$run] = true;
                }
            }
        }
        $names = array_values(array_filter($shared, fn (string $name): bool => ! isset($inside[$name])));
        if (count($names) !== 1) {
            return $rows;
        }

        foreach ($rows as &$row) {
            $row[$column] = $names[0];
        }
        unset($row);

        return $rows;
    }

    /** The most comma-separated parts a Projects cell may have for the shared project to be looked for. */
    private const MAX_PROJECT_PARTS = 20;

    /**
     * Every run of a cell's comma-separated parts, as written between its commas with only the
     * ends trimmed: "A, B,C" gives A, B, C, "A, B", "B,C" and "A, B,C". Null when the cell has
     * more than MAX_PROJECT_PARTS parts.
     *
     * @return array<int, string>|null
     */
    private static function commaRuns(string $cell): ?array
    {
        // Counted first, so a cell of millions of commas isn't taken apart.
        if (substr_count($cell, ',') >= self::MAX_PROJECT_PARTS) {
            return null;
        }

        $commas = [-1];
        for ($at = strpos($cell, ','); $at !== false; $at = strpos($cell, ',', $at + 1)) {
            $commas[] = $at;
        }
        $commas[] = strlen($cell);

        $between = fn (int $from, int $to): string => trim(substr($cell, $commas[$from] + 1, $commas[$to] - $commas[$from] - 1));
        $runs = [];
        for ($start = 0; $start < count($commas) - 1; $start++) {
            for ($end = $start + 1; $end < count($commas); $end++) {
                // A run starts and ends with a part that isn't empty.
                if ($between($start, $start + 1) !== '' && $between($end - 1, $end) !== '') {
                    $runs[] = $between($start, $end);
                }
            }
        }

        return array_values(array_unique($runs));
    }

    /** A Trello label colour at the end of a label: " (green)", " (yellow_dark)". */
    private const LABEL_COLOUR = '/\s*\((?:green|yellow|orange|red|purple|blue|sky|lime|pink|black)(?:_(?:dark|light))?\)$/i';

    /**
     * The rows with the label colours of the preset's labelColours columns left out: Trello's
     * CSV export writes "CICD (purple), Urgent (red)", which become the tags "CICD" and "Urgent".
     * Only a column matched to Tags is changed, and only the colour at the end of each label; a
     * label that is only a colour is left out.
     *
     * @param  array<string, mixed>|null  $preset  The recognised preset, if any.
     * @param  array<int|string, array<string, mixed>>  $rows  The rows.
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @return array<int|string, array<string, mixed>>
     */
    public function withoutLabelColours(?array $preset, array $rows, array $fields): array
    {
        $named = array_map(fn ($heading) => mb_strtolower((string) $heading), (array) ($preset['labelColours'] ?? []));
        $columns = [];
        foreach ($fields as $field) {
            if ($field['leantimeField'] === 'tags' && in_array(mb_strtolower(self::baseHeading($field['sourceField'])), $named, true)) {
                $columns[] = $field['sourceField'];
            }
        }
        if ($columns === []) {
            return $rows;
        }

        foreach ($rows as &$row) {
            foreach ($columns as $heading) {
                $value = $row[$heading] ?? null;
                if (! is_string($value) || $value === '') {
                    continue;
                }
                $labels = array_map(fn (string $label) => trim((string) preg_replace(self::LABEL_COLOUR, '', trim($label))), explode(',', $value));
                $row[$heading] = implode(', ', array_filter($labels, fn (string $label) => $label !== ''));
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * The tool a preset's rows come from, as the import remembers it with each to-do: its
     * "source", or else its id. Two presets for exports of the same tool (Trello's CSV and its
     * board JSON) share one, so a board imported once from each finds the same to-dos.
     *
     * @param  array<string, mixed>  $preset  A preset.
     */
    public static function source(array $preset): string
    {
        return (string) ($preset['source'] ?? $preset['id']);
    }

    /**
     * The file's column that names each row in the tool it came from (Jira's "Issue key"), or
     * null when the preset has none or the file lacks it.
     *
     * @param  array<string, mixed>|null  $preset  The recognised preset, if any.
     * @param  array<int, string>  $headings  The file's column headings.
     */
    public function keyColumn(?array $preset, array $headings): ?string
    {
        return $this->presetColumn($preset, 'key', $headings);
    }

    /**
     * What to tell the person when the file comes from a tool whose export can name each row but
     * this one doesn't, or not for every row (a monday.com board without its Item ID column, or with
     * it on the items but not on the subitems): a re-import would add those rows again. The preset's
     * "noKeyHint" language key, or null.
     *
     * @param  array<string, mixed>|null  $preset  The recognised preset, if any.
     * @param  array<int, string>  $headings  The file's column headings.
     * @param  array<int, array<string, string>>  $rows  The file's rows, heading => cell.
     */
    public function missingKeyHint(?array $preset, array $headings, array $rows = []): ?string
    {
        $hint = (string) ($preset['noKeyHint'] ?? '');
        if ($hint === '') {
            return null;
        }

        $keyColumn = $this->keyColumn($preset, $headings);
        if ($keyColumn === null) {
            return $hint;
        }

        foreach ($rows as $row) {
            if (trim((string) ($row[$keyColumn] ?? '')) === '') {
                return $hint;
            }
        }

        return null;
    }

    /**
     * The file's column that says a row was completed in the tool it came from (Asana's
     * "Completed At"), or null when the preset has none or the file lacks it.
     *
     * @param  array<string, mixed>|null  $preset  The recognised preset, if any.
     * @param  array<int, string>  $headings  The file's column headings.
     */
    public function doneColumn(?array $preset, array $headings): ?string
    {
        return $this->presetColumn($preset, 'done', $headings);
    }

    /**
     * The file's column that says a row was archived in the tool it came from (Trello's
     * "Archived"), or null when the preset has none or the file lacks it.
     *
     * @param  array<string, mixed>|null  $preset  The recognised preset, if any.
     * @param  array<int, string>  $headings  The file's column headings.
     */
    public function archivedColumn(?array $preset, array $headings): ?string
    {
        return $this->presetColumn($preset, 'archived', $headings);
    }

    /**
     * The file's column with each row's id in the tool it came from (Jira's "Issue id"), or null.
     *
     * @param  array<string, mixed>|null  $preset  The recognised preset, if any.
     * @param  array<int, string>  $headings  The file's column headings.
     */
    public function refColumn(?array $preset, array $headings): ?string
    {
        return $this->presetColumn($preset, 'ref', $headings);
    }

    /**
     * The file's column a preset names under $name, or null. The preset may name one heading or
     * a list of the headings the tool uses for it, the first one the file has wins.
     *
     * @param  array<string, mixed>|null  $preset
     * @param  array<int, string>  $headings
     */
    private function presetColumn(?array $preset, string $name, array $headings): ?string
    {
        foreach ((array) ($preset[$name] ?? []) as $wanted) {
            $wanted = mb_strtolower(trim((string) $wanted));
            if ($wanted === '') {
                continue;
            }
            foreach ($headings as $heading) {
                if (mb_strtolower(self::baseHeading((string) $heading)) === $wanted) {
                    return (string) $heading;
                }
            }
        }

        return null;
    }

    /**
     * A heading without the reader's numbering of repeated headings: "Labels (2)" → "Labels".
     */
    public static function baseHeading(string $heading): string
    {
        return trim((string) preg_replace('/\s\(\d+\)$/', '', trim($heading)));
    }

    /**
     * Headings that usually mean a field (common.yaml).
     *
     * @return array<string, array<int, string>>
     */
    private function common(): array
    {
        $this->loadCommon();

        return $this->common ?? [];
    }

    /**
     * The entities whose field keys common.yaml uses.
     *
     * @return array<int, string>
     */
    private function commonEntities(): array
    {
        $this->loadCommon();

        return $this->commonEntities ?? [];
    }

    /**
     * Reads common.yaml once.
     */
    private function loadCommon(): void
    {
        if ($this->common !== null) {
            return;
        }

        $common = $this->load(__DIR__.'/../Presets/common.yaml');
        $this->common = array_map(fn ($names) => array_map(strval(...), (array) $names), (array) ($common['columns'] ?? []));
        $this->commonEntities = array_map(strval(...), (array) ($common['entities'] ?? []));
    }

    /**
     * Reads one preset file; a broken file is logged and left out.
     *
     * @return array<string, mixed>|null
     */
    private function load(string $path): ?array
    {
        try {
            $data = Yaml::parseFile($path);
        } catch (\Throwable $e) {
            Log::error($e);

            return null;
        }

        return is_array($data) && isset($data['id']) ? $data : null;
    }
}
