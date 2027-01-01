<?php

namespace Leantime\Domain\Notifications\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Language as LanguageCore;

/**
 * The "Coming up" panel's content, from the same summary the morning email is built from (with
 * every item, not the top 5): sections Today / Tomorrow / Later this week / Later (the email's
 * grouping), the routine line under Today, and the quiet "still open from earlier" line.
 *
 * Each row gets a plain "why" line: when it's due or ends ("today", "tomorrow", the weekday
 * within a week, else "in N days", in the person's timezone), then its project, or "You asked
 * to be reminded" for someone else's to-do the person opted in to.
 *
 * {@see presentWeek()} does the same for the "Your week" panel, from the weekly summary.
 */
class ComingUpList
{
    public function __construct(private LanguageCore $language) {}

    /**
     * @param  array<string, mixed>  $summary  From {@see SummaryBuilder::build()} with limit 0.
     * @return array{
     *     sections: array<int, array{key: string, label: string, items: array<int, array<string, mixed>>, note: string|null}>,
     *     stillOpen: string|null,
     *     isEmpty: bool
     * }
     */
    public function present(array $summary, string $timezone): array
    {
        $sections = [
            'today' => ['key' => 'today', 'label' => $this->language->__('reminders.panel_today'), 'items' => [], 'note' => null],
            'tomorrow' => ['key' => 'tomorrow', 'label' => $this->language->__('reminders.panel_tomorrow'), 'items' => [], 'note' => null],
            'week' => ['key' => 'week', 'label' => $this->language->__('reminders.panel_this_week'), 'items' => [], 'note' => null],
            'later' => ['key' => 'later', 'label' => $this->language->__('reminders.panel_later'), 'items' => [], 'note' => null],
        ];

        foreach ($summary['items'] as $item) {
            $section = match (true) {
                $item['daysUntil'] <= 0 => 'today',
                $item['daysUntil'] === 1 => 'tomorrow',
                $item['daysUntil'] <= 7 => 'week',
                default => 'later',
            };
            $sections[$section]['items'][] = $this->row($item, $timezone);
        }

        if (($summary['routine']['count'] ?? 0) > 0) {
            $sections['today']['note'] = sprintf($this->language->__('reminders.routine'), $summary['routine']['count']);
        }

        $sections = array_values(array_filter($sections, fn (array $section): bool => $section['items'] !== [] || $section['note'] !== null));

        return [
            'sections' => $sections,
            'stillOpen' => ($summary['overdueCount'] ?? 0) > 0 ? sprintf($this->language->__('reminders.still_open'), $summary['overdueCount']) : null,
            'isEmpty' => $sections === [],
        ];
    }

    /**
     * The "Your week" panel's content, from {@see WeeklySummaryBuilder::buildWeek()} with limit 0:
     * This week grouped by day (each day's rows and its planned count; then the routine and
     * "still open" lines), Last week (the count and the named to-dos), then plugin sections
     * (their lines and link).
     *
     * @param  array<string, mixed>  $week
     * @return array{
     *     sections: array<int, array{key: string, label: string, items: array<int, array<string, mixed>>, days: array<int, array{key: string, label: string, items: array<int, array<string, mixed>>, planned: string|null}>, notes: array<int, string>, link: array{url: string, label: string}|null}>,
     *     isEmpty: bool
     * }
     */
    public function presentWeek(array $week, string $timezone): array
    {
        $sections = [];
        $ahead = $week['ahead'];

        // Grouped by day (Today, Tomorrow, the weekday, then Later), with each day's planned
        // count under it, so nothing repeats "Due Wednesday" row after row.
        $days = $this->weekDays($ahead, $timezone);
        $notes = [];
        if ($ahead['routine']['count'] > 0) {
            $notes[] = sprintf($this->language->__('reminders.weekly_routine'), $ahead['routine']['count']);
        }
        if ($ahead['overdueCount'] > 0) {
            $notes[] = sprintf($this->language->__('reminders.still_open'), $ahead['overdueCount']);
        }
        if ($days !== [] || $notes !== []) {
            $sections[] = ['key' => 'ahead', 'label' => $this->language->__('reminders.weekly_email_this_week'), 'items' => [], 'days' => $days, 'notes' => $notes, 'link' => null];
        }

        if (($week['lookBack'] ?? null) !== null) {
            $rows = [];
            foreach ($week['lookBack']['items'] as $item) {
                $closedBy = $item['closedBy'] !== null && $item['closedBy']['name'] !== ''
                    ? sprintf($this->language->__('reminders.weekly_closed_by'), $item['closedBy']['name'])
                    : '';
                $rows[] = [
                    'kind' => 'done',
                    'id' => $item['id'],
                    'title' => $item['title'],
                    'href' => self::inPageLink((string) $item['url']),
                    'why' => trim($item['projectName'].($closedBy !== '' ? ' · '.$closedBy : ''), ' ·'),
                    'isYours' => true,
                ];
            }
            $sections[] = [
                'key' => 'lookBack',
                'label' => $this->language->__('reminders.weekly_email_last_week'),
                'items' => $rows,
                'days' => [],
                'notes' => [WeeklyLines::finished($this->language, $week['lookBack']['count'])],
                'link' => null,
            ];
        }

        foreach ($week['sections'] as $section) {
            if (! str_starts_with((string) $section['kind'], 'plugin:')) {
                continue;
            }
            $sections[] = [
                'key' => str_replace(['plugin:', '.'], ['plugin-', '-'], (string) $section['kind']),
                'label' => $section['title'],
                'items' => [],
                'days' => [],
                'notes' => $section['lines'],
                'link' => $section['url'] !== null ? ['url' => $section['url'], 'label' => $section['title']] : null,
            ];
        }

        return ['sections' => $sections, 'isEmpty' => $sections === []];
    }

    /**
     * This week's rows and planned days, one group per day in date order: "Today" (and anything
     * already due), "Tomorrow", the weekday, then "Later" for anything a week or more away.
     *
     * @param  array<string, mixed>  $ahead
     * @return array<int, array{key: string, label: string, items: array<int, array<string, mixed>>, planned: string|null}>
     */
    private function weekDays(array $ahead, string $timezone): array
    {
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $groups = [];
        $group = function (int $offset) use (&$groups, $today): string {
            $offset = max(0, $offset);
            $key = $offset >= 7 ? 'later' : $today->addDays($offset)->toDateString();
            $groups[$key] ??= ['key' => $key, 'offset' => min($offset, 7), 'items' => [], 'planned' => null];

            return $key;
        };

        foreach ($ahead['items'] as $item) {
            $groups[$group((int) $item['daysUntil'])]['items'][] = $this->dayRow($item);
        }
        foreach ($ahead['planned'] as $day) {
            // Whole calendar days, never elapsed hours: where daylight saving skips midnight,
            // today starts at 01:00 and an hour count would put tomorrow under Today.
            $offset = SummaryBuilder::dayIndex($day['date']) - SummaryBuilder::dayIndex($today->toDateString());
            $line = sprintf($this->language->__('reminders.weekly_panel_planned_count'), $day['count']);
            $groups[$group($offset)]['planned'] = $day['timeBoxed'] > 0
                ? $line.' ('.sprintf($this->language->__('reminders.weekly_planned_time'), $day['timeBoxed']).')'
                : $line;
        }

        uasort($groups, fn (array $a, array $b): int => [$a['offset'], $a['key']] <=> [$b['offset'], $b['key']]);

        return array_values(array_map(fn (array $g): array => [
            'key' => $g['key'],
            'label' => match (true) {
                $g['key'] === 'later' => $this->language->__('reminders.panel_later'),
                $g['offset'] === 0 => $this->language->__('reminders.panel_today'),
                $g['offset'] === 1 => $this->language->__('reminders.panel_tomorrow'),
                default => WeeklyLines::dayName($this->language, CarbonImmutable::parse($g['key'], $timezone)->dayOfWeekIso, false),
            },
            'items' => $g['items'],
            'planned' => $g['planned'],
        ], $groups));
    }

    /**
     * A row under its day: the day is the group's heading, so the line under the title is only
     * what it is (a milestone or project ending) and its project, or "You asked to be reminded".
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function dayRow(array $item): array
    {
        $parts = [];
        if ($item['kind'] !== 'task') {
            $parts[] = $this->language->__('reminders.weekly_panel_ends_'.$item['kind']);
        }
        if (($item['isYours'] ?? true) === false) {
            $parts[] = $this->language->__('reminders.panel_asked');
        } elseif ($item['kind'] !== 'project' && $item['projectName'] !== '') {
            $parts[] = $item['projectName'];
        }

        return [
            'kind' => $item['kind'],
            'id' => $item['id'],
            'title' => $item['title'],
            'href' => self::inPageLink((string) $item['url']),
            'why' => implode(' · ', $parts),
            'isYours' => $item['isYours'] ?? true,
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function row(array $item, string $timezone): array
    {
        $when = $this->when((int) $item['daysUntil'], (string) $item['due'], $timezone);
        $what = sprintf($this->language->__('reminders.why_'.$item['kind']), $when);

        $context = match (true) {
            ($item['isYours'] ?? true) === false => $this->language->__('reminders.panel_asked'),
            $item['kind'] !== 'project' && $item['projectName'] !== '' => $item['projectName'],
            default => null,
        };

        return [
            'kind' => $item['kind'],
            'id' => $item['id'],
            'title' => $item['title'],
            'href' => self::inPageLink((string) $item['url']),
            'why' => $context === null ? $what : $what.' · '.$context,
            'isYours' => $item['isYours'] ?? true,
        ];
    }

    /** "today", "tomorrow", "Friday" within the week, otherwise "in 12 days". */
    private function when(int $daysUntil, string $dueUtc, string $timezone): string
    {
        return match (true) {
            $daysUntil <= 0 => $this->language->__('reminders.when_today'),
            $daysUntil === 1 => $this->language->__('reminders.when_tomorrow'),
            $daysUntil < 7 && $dueUtc !== '' => CarbonImmutable::parse($dueUtc)->setTimezone($timezone)->format('l'),
            default => sprintf($this->language->__('reminders.when_in_days'), $daysUntil),
        };
    }

    /**
     * Task and milestone links open their dialog on the page the panel is on (just the "#/…"
     * part); a project link leaves the page.
     */
    public static function inPageLink(string $url): string
    {
        $hash = strpos($url, '#/');

        return $hash === false ? $url : substr($url, $hash);
    }
}
