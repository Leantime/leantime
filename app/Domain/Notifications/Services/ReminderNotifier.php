<?php

namespace Leantime\Domain\Notifications\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Http\TrustedAppUrl;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Mailer as MailerCore;
use Leantime\Core\Support\LinkEmail;
use Leantime\Domain\Notifications\Repositories\Reminders as ReminderRepository;
use Leantime\Domain\Notifications\Services\Notifications as NotificationService;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;

/**
 * Sends the morning and weekly summaries through the channels that already exist, in this order:
 *
 *   1. inbox (zp_notifications): always, and first. This row is also the record that today's
 *      summary went out (see {@see ReminderDispatcher}), so a failed write throws and nothing
 *      else is sent; the person stays due for the next run.
 *   2. email: sent right away, not through the digest queue, when the person kept email on
 *      ("Receive email notifications"). The scheduler already picked the right time.
 *   3. push: when the person kept push on (usersettings.{id}.pushNotifications)
 *
 * A failing email or push never stops the other, and neither undoes the inbox row.
 */
class ReminderNotifier
{
    public const TYPE_SUMMARY = 'morning_summary';

    /** The weekly summary, alone or with that day's morning summary folded in. */
    public const TYPE_WEEKLY = 'weekly_summary';

    public const MODULE = 'reminders';

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly SettingRepository $settings,
        private LanguageCore $language,
        private readonly Push $push,
        private readonly TrustedAppUrl $trustedAppUrl,
    ) {}

    /**
     * Records the summary, then delivers it: {@see recordSummary()} and {@see deliverSummary()}.
     *
     * @param  array<string, mixed>  $summary  From {@see SummaryBuilder::build()}.
     * @param  array{id: int, notifications: int, username?: string, firstname?: string}  $user
     * @param  string  $summaryTime  The person's summary time ('HH:MM'), named in the email footer.
     */
    public function sendSummary(array $user, array $summary, CarbonImmutable $nowUtc, string $summaryTime = ReminderSettings::DEFAULT_SUMMARY_TIME): void
    {
        $this->recordSummary($user, $summary, $nowUtc);
        $this->deliverSummary($user, $summary, $summaryTime);
    }

    /**
     * Writes the inbox row: the record that today's summary went out. It must be written before
     * anything leaves the server, so a failed write throws; the dispatcher then sends nothing and
     * leaves the person due for the next run.
     *
     * @param  array<string, mixed>  $summary
     * @param  array{id: int, notifications: int, username?: string, firstname?: string}  $user
     */
    public function recordSummary(array $user, array $summary, CarbonImmutable $nowUtc): void
    {
        $userId = (int) $user['id'];

        $written = $this->notifications->addNotifications([[
            'userId' => $userId,
            'read' => '0',
            'type' => self::TYPE_SUMMARY,
            'module' => self::MODULE,
            'moduleId' => 0,
            'message' => sprintf($this->language->__('reminders.summary_inbox'), $this->countsLine($summary)),
            'datetime' => $nowUtc->format('Y-m-d H:i:s'),
            'url' => $this->comingUpUrl(),
            'authorId' => 0,
        ]]);
        if ($written !== true) {
            throw new \RuntimeException('The morning summary inbox row for user '.$userId.' was not written.');
        }
    }

    /**
     * Email and push, after the inbox row is written. Each one's failure is logged and never
     * stops the other.
     *
     * @param  array<string, mixed>  $summary
     * @param  array{id: int, notifications: int, username?: string, firstname?: string}  $user
     */
    public function deliverSummary(array $user, array $summary, string $summaryTime = ReminderSettings::DEFAULT_SUMMARY_TIME): void
    {
        $userId = (int) $user['id'];
        $url = $this->comingUpUrl();
        $counts = $this->countsLine($summary);

        if ($user['notifications'] !== 0 && ($user['username'] ?? '') !== '') {
            try {
                $this->sendMail(
                    (string) $user['username'],
                    $this->withWorkspace(sprintf($this->language->__('reminders.email_subject'), $counts)),
                    $this->summaryEmail($summary, $url, (string) ($user['firstname'] ?? ''), $this->timeForPerson($userId, $summaryTime))
                );
            } catch (\Throwable $e) {
                Log::error('Morning summary email failed for user '.$userId.': '.$e->getMessage(), ['exception' => $e]);
            }
        }

        if ($this->pushEnabled($userId)) {
            try {
                $this->push->send([$userId], $counts, $this->summaryPushBody($summary), [
                    'module' => self::MODULE,
                    'moduleId' => '0',
                    'type' => self::TYPE_SUMMARY,
                    'threadId' => 'morning-summary',
                    'url' => $url,
                    'tier' => Push::TIER_DIRECT,
                    'category' => Push::CATEGORY_NONE,
                ]);
            } catch (\Throwable $e) {
                Log::error('Morning summary push failed for user '.$userId.': '.$e->getMessage(), ['exception' => $e]);
            }
        }
    }

    /**
     * Writes the weekly summary's inbox row: the record that this week's summary (and, when it
     * includes Today, this morning's) went out. A failed write throws, as for the morning summary.
     *
     * @param  array<string, mixed>  $week  From {@see WeeklySummaryBuilder::buildWeek()}.
     * @param  array{id: int, notifications: int, username?: string, firstname?: string}  $user
     */
    public function recordWeekly(array $user, array $week, CarbonImmutable $nowUtc): void
    {
        $userId = (int) $user['id'];

        $written = $this->notifications->addNotifications([[
            'userId' => $userId,
            'read' => '0',
            'type' => self::TYPE_WEEKLY,
            'module' => self::MODULE,
            // Whether this message included the morning summary (Today): the morning kind reads it.
            'moduleId' => ($week['today'] ?? null) !== null ? ReminderRepository::WEEKLY_WITH_TODAY : 0,
            'message' => sprintf($this->language->__('reminders.weekly_inbox'), $this->weeklyCountsLine($week)),
            'datetime' => $nowUtc->format('Y-m-d H:i:s'),
            'url' => $this->thisWeekUrl(),
            'authorId' => 0,
        ]]);
        if ($written !== true) {
            throw new \RuntimeException('The weekly summary inbox row for user '.$userId.' was not written.');
        }
    }

    /**
     * The weekly email and push, after the inbox row is written. Each one's failure is logged and
     * never stops the other. Push data carries module 'reminders' and type 'weekly_summary', and
     * includesToday '1' when the morning summary is folded in.
     *
     * @param  array<string, mixed>  $week
     * @param  array{id: int, notifications: int, username?: string, firstname?: string}  $user
     * @param  int  $weeklyDay  The person's weekly day (ISO), named in the email footer.
     * @param  string  $weeklyTime  The person's weekly time ('HH:MM'), named in the email footer.
     */
    public function deliverWeekly(array $user, array $week, int $weeklyDay = ReminderSettings::DEFAULT_WEEKLY_DAY, string $weeklyTime = ReminderSettings::DEFAULT_WEEKLY_TIME): void
    {
        $userId = (int) $user['id'];
        $url = $this->thisWeekUrl();
        $title = sprintf($this->language->__('reminders.weekly_push_title'), $this->weeklyCountsLine($week));

        if ($user['notifications'] !== 0 && ($user['username'] ?? '') !== '') {
            try {
                $this->sendMail(
                    (string) $user['username'],
                    $this->withWorkspace(sprintf($this->language->__('reminders.weekly_email_subject'), $this->weeklyCountsLine($week))),
                    $this->weeklyEmail($week, $url, (string) ($user['firstname'] ?? ''), $this->dayName($weeklyDay, false), $this->timeForPerson($userId, $weeklyTime))
                );
            } catch (\Throwable $e) {
                Log::error('Weekly summary email failed for user '.$userId.': '.$e->getMessage(), ['exception' => $e]);
            }
        }

        if ($this->pushEnabled($userId)) {
            try {
                $this->push->send([$userId], $title, $this->weeklyPushBody($week), [
                    'module' => self::MODULE,
                    'moduleId' => '0',
                    'type' => self::TYPE_WEEKLY,
                    'threadId' => 'weekly-summary',
                    'url' => $url,
                    'includesToday' => ($week['today'] ?? null) !== null ? '1' : '0',
                    'tier' => Push::TIER_DIRECT,
                    'category' => Push::CATEGORY_NONE,
                ]);
            } catch (\Throwable $e) {
                Log::error('Weekly summary push failed for user '.$userId.': '.$e->getMessage(), ['exception' => $e]);
            }
        }
    }

    /** Where the weekly summary's inbox row, email button and push lead: the "Your week" panel. */
    public function thisWeekUrl(): string
    {
        return rtrim($this->trustedAppUrl->forLinks(), '/').'/dashboard/home#/notifications/thisWeek';
    }

    /**
     * "5 due, 3 planned"; "6 finished last week" when nothing is ahead; the plain title otherwise.
     *
     * @param  array<string, mixed>  $week
     */
    public function weeklyCountsLine(array $week): string
    {
        $ahead = $week['ahead'];
        $due = $ahead['dueCount'] + $ahead['endingCount'];

        $parts = [];
        if ($due > 0) {
            $parts[] = sprintf($this->language->__('reminders.weekly_count_due'), $due);
        }
        if ($ahead['plannedCount'] > 0) {
            $parts[] = sprintf($this->language->__('reminders.weekly_count_planned'), $ahead['plannedCount']);
        }
        if ($parts === [] && ($week['lookBack'] ?? null) !== null) {
            $parts[] = sprintf($this->language->__('reminders.weekly_count_finished'), $week['lookBack']['count']);
        }

        return $parts === [] ? $this->language->__('reminders.weekly_title') : implode(', ', $parts);
    }

    /**
     * The push body: about three short lines. Today first when it's included, then the week's
     * first items, the look-back, and plugin section titles while there's room.
     *
     * @param  array<string, mixed>  $week
     */
    private function weeklyPushBody(array $week): string
    {
        $lines = [];
        if (($week['today'] ?? null) !== null) {
            $lines[] = $this->language->__('reminders.email_today').': '.$this->countsLine($week['today']);
        }
        foreach (array_slice($week['ahead']['items'], 0, 2) as $item) {
            $lines[] = $item['title'].' · '.$this->dayLabel($week, $item['daysUntil']);
        }
        if (($week['lookBack'] ?? null) !== null) {
            $lines[] = $this->finishedLine($week['lookBack']['count']);
        }
        foreach ($week['sections'] as $section) {
            if (str_starts_with((string) $section['kind'], 'plugin:')) {
                $lines[] = $section['title'];
            }
        }
        // A week of only planned days or routines still says something.
        foreach ($week['ahead']['planned'] as $day) {
            $lines[] = $this->plannedLine($day);
        }
        if ($week['ahead']['routine']['count'] > 0) {
            $lines[] = sprintf($this->language->__('reminders.weekly_routine'), $week['ahead']['routine']['count']);
        }

        return implode("\n", array_slice($lines, 0, 3));
    }

    /**
     * The weekly email. With the morning summary folded in: "First up today", the rest of Today,
     * then This week without the to-dos already shown above. Then Last week, plugin sections, a
     * button to the "Your week" panel and a footer naming the day and time. The text part mirrors
     * the HTML.
     *
     * @param  array<string, mixed>  $week
     * @param  string  $dayName  The weekly day as the person reads it ("Monday").
     * @param  string  $displayTime  The weekly time as the person reads times.
     * @return array{html: string, text: string}
     */
    public function weeklyEmail(array $week, string $weekUrl, string $firstname, string $dayName, string $displayTime): array
    {
        $blocks = new SummaryEmailBlocks($this->language);
        $today = $week['today'] ?? null;
        $shown = [];

        if ($today !== null) {
            $blocks->intro($this->language->__('reminders.weekly_email_intro_with_today'), $this->language->__('reminders.weekly_email_with_today_note'));
            $shown = $this->todayBlocks($blocks, $today);
        } else {
            $blocks->intro($this->language->__('reminders.weekly_email_intro'));
        }

        $ahead = $week['ahead'];
        $rows = array_values(array_filter($ahead['items'], fn (array $item): bool => ! isset($shown[$this->itemKey($item)])));
        // The morning summary also warns a week ahead (a milestone or project ending in
        // 7 days), past the week's 7 days: keep what it has that the week doesn't.
        if ($today !== null) {
            $inWeek = [];
            foreach ($ahead['items'] as $item) {
                $inWeek[$this->itemKey($item)] = true;
            }
            foreach ($today['items'] as $item) {
                $key = $this->itemKey($item);
                if ($item['daysUntil'] > 0 && ! isset($inWeek[$key]) && ! isset($shown[$key])) {
                    $rows[] = $item;
                    $inWeek[$key] = true;
                }
            }
            usort($rows, static fn (array $a, array $b): int => $a['daysUntil'] <=> $b['daysUntil']);
        }
        // The limit is applied here, after merging and dropping repeats, so "And N more" counts
        // exactly what isn't listed. (Folding Today in, the dispatcher builds both lists whole.)
        $hidden = max(0, count($rows) - SummaryBuilder::MAX_ITEMS) + $ahead['moreCount'];
        $rows = array_slice($rows, 0, SummaryBuilder::MAX_ITEMS);
        if ($rows !== [] || $hidden > 0 || $ahead['routine']['count'] > 0 || $ahead['planned'] !== []) {
            $blocks->openPanel($this->language->__('reminders.weekly_email_this_week'));
            foreach ($rows as $item) {
                $day = $this->dayLabel($week, $item['daysUntil']);
                $blocks->row($item, $this->rowDetail($item), $this->itemContext($item), $day, $item['daysUntil'] === 1, $this->itemDetail($item, $day));
            }
            if ($hidden > 0) {
                $blocks->note(sprintf($this->language->__('reminders.more'), $hidden));
            }
            if ($ahead['routine']['count'] > 0) {
                $blocks->note(sprintf($this->language->__('reminders.weekly_routine'), $ahead['routine']['count']));
            }
            foreach ($ahead['planned'] as $day) {
                $blocks->note($this->plannedLine($day));
            }
            if ($ahead['overdueCount'] > 0) {
                $blocks->note(sprintf($this->language->__('reminders.still_open'), $ahead['overdueCount']));
            }
            $blocks->closePanel();
        } elseif ($ahead['overdueCount'] > 0) {
            $blocks->note(sprintf($this->language->__('reminders.still_open'), $ahead['overdueCount']));
        }

        if (($week['lookBack'] ?? null) !== null) {
            $lookBack = $week['lookBack'];
            $blocks->openPanel($this->language->__('reminders.weekly_email_last_week'));
            $blocks->done($this->finishedLine($lookBack['count']));
            foreach ($lookBack['items'] as $item) {
                $detail = $item['projectName'];
                if ($item['closedBy'] !== null && $item['closedBy']['name'] !== '') {
                    $detail = trim($detail.' · '.sprintf($this->language->__('reminders.weekly_closed_by'), $item['closedBy']['name']), ' ·');
                }
                $blocks->row($item, $detail, 'tickets');
            }
            $blocks->closePanel();
        }

        foreach ($week['sections'] as $section) {
            if (! str_starts_with((string) $section['kind'], 'plugin:')) {
                continue;
            }
            $blocks->openPanel($section['title']);
            foreach ($section['lines'] as $line) {
                $blocks->note($line);
            }
            if ($section['url'] !== null) {
                $blocks->link($section['title'], $section['url'], 'reminders');
            }
            $blocks->closePanel();
        }

        $blocks->button($this->language->__('reminders.weekly_email_button'), $weekUrl);

        $settingsUrl = MailerCore::notificationEmailUrl(rtrim($this->trustedAppUrl->forLinks(), '/').'/users/editOwn#notifications', 'reminders');
        $footer = sprintf($this->language->__('reminders.weekly_email_footer'), $this->escape($dayName), $this->escape($displayTime), $this->escape($settingsUrl));
        $text = $blocks->text();
        $text[] = '';
        $text[] = sprintf($this->language->__('reminders.weekly_email_footer_text'), $dayName, $displayTime, $settingsUrl);

        return $this->assemble($blocks, $this->language->__('reminders.email_label_weekly'), $firstname, $text, $footer);
    }

    /**
     * The morning part: "First up today" (today's first to-do), then the rest of today and the
     * routine line. Tomorrow and later are left to This week, which follows.
     *
     * @param  array<string, mixed>  $today  A morning summary ({@see SummaryBuilder::build()}).
     * @return array<string, true> The items shown, by {@see itemKey()}, so This week skips them.
     */
    private function todayBlocks(SummaryEmailBlocks $blocks, array $today): array
    {
        $items = array_values(array_filter($today['items'], fn (array $item): bool => $item['daysUntil'] <= 0));
        $shown = [];

        $first = $this->firstUp($items);
        $rest = array_values(array_filter($items, fn (array $item): bool => $first === null || $this->itemKey($item) !== $this->itemKey($first)));
        if ($first !== null || $rest !== [] || $today['routine']['count'] > 0) {
            $blocks->openPanel($this->language->__('reminders.email_today'), SummaryEmailBlocks::BADGE_TODAY, $this->weekdayOf($today['date'], 0));
            if ($first !== null) {
                $blocks->firstUp($first, $this->dayGroupDetail($first), $this->language->__('reminders.email_open_day'), $this->myDayUrl(), $this->itemContext($first));
                $shown[$this->itemKey($first)] = true;
            }
            // At most five in Today, First up included; the rest are counted, not listed
            // again under This week.
            $limit = SummaryBuilder::MAX_ITEMS - ($first !== null ? 1 : 0);
            foreach (array_slice($rest, 0, $limit) as $item) {
                $blocks->row($item, $this->dayGroupDetail($item), $this->itemContext($item));
            }
            foreach ($rest as $item) {
                $shown[$this->itemKey($item)] = true;
            }
            $hidden = max(0, count($rest) - $limit);
            if ($hidden > 0) {
                $blocks->note(sprintf($this->language->__('reminders.more'), $hidden));
            }
            if ($today['routine']['count'] > 0) {
                $blocks->note(sprintf($this->language->__('reminders.routine'), $today['routine']['count']));
            }
            $blocks->closePanel();
        }

        return $shown;
    }

    /**
     * Today's first to-do: the first task due today, in the summary's order (due day, then
     * priority). Milestones and projects ending today stay in the list.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>|null
     */
    private function firstUp(array $items): ?array
    {
        foreach ($items as $item) {
            if ($item['kind'] === 'task' && $item['daysUntil'] <= 0) {
                return $item;
            }
        }

        return null;
    }

    /** "task:12": one item, so it's listed once. */
    private function itemKey(array $item): string
    {
        return $item['kind'].':'.$item['id'];
    }

    private function itemContext(array $item): string
    {
        return $item['kind'] === 'task' ? 'tickets' : 'reminders';
    }

    /** A This week row's detail next to its day column: the project, or what ends. */
    private function rowDetail(array $item): string
    {
        return match ($item['kind']) {
            'milestone' => trim($this->language->__('reminders.email_milestone_ends').($item['projectName'] !== '' ? ' · '.$item['projectName'] : '')),
            'project' => $this->language->__('reminders.email_project_ends'),
            default => $item['projectName'],
        };
    }

    /**
     * A row's detail under the Today or Tomorrow heading: a to-do's project (the heading says
     * when it's due); for a milestone or project, what ends ("Ends today · Website").
     */
    private function dayGroupDetail(array $item): string
    {
        return $item['kind'] === 'task' ? $item['projectName'] : $this->itemDetail($item, $this->whenText($item['kind'], $item['daysUntil']));
    }

    /** "Monday": the weekday $offset days after $date ('Y-m-d'), or null without a date. */
    private function weekdayOf(?string $date, int $offset): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }

        return $this->dayName((int) CarbonImmutable::parse($date)->addDays($offset)->dayOfWeekIso, false);
    }

    /** Where "Open my day" leads: the web home, with the person's to-dos. */
    private function myDayUrl(): string
    {
        return rtrim($this->trustedAppUrl->forLinks(), '/').'/dashboard/home';
    }

    /**
     * The whole email in the account-email frame ({@see LinkEmail::frame()}): the logo, the title
     * ("Morning summary" / "Weekly summary"), the greeting, the blocks, and the footer as small
     * print under the card. Sent as it is, without the notification frame.
     *
     * @param  array<int, string>  $text
     * @param  string  $footer  The small print's HTML, already escaped.
     * @return array{html: string, text: string}
     */
    private function assemble(SummaryEmailBlocks $blocks, string $label, string $firstname, array $text, string $footer): array
    {
        $plainGreeting = $firstname !== ''
            ? sprintf($this->language->__('reminders.email_hi_name'), $firstname)
            : trim($this->language->__('email_notifications.link_email_hi'));

        $card = LinkEmail::logo()
            .LinkEmail::title($label)
            .'<p style="margin: 0 0 20px; font-size: 17px; line-height: 1.6; color: '.LinkEmail::TEXT.';">'.$this->escape($plainGreeting).'</p>'
            .$blocks->html();

        return [
            'html' => LinkEmail::frame($card, $footer),
            'text' => $label."\n\n".$plainGreeting."\n\n".rtrim(implode("\n", $text)),
        ];
    }

    /**
     * The subject with the workspace name in front ("Corner Café · This week: 5 due"), so people
     * in more than one workspace can tell them apart. Without a stored name, the subject alone.
     */
    private function withWorkspace(string $subject): string
    {
        $stored = $this->settings->getSetting('companysettings.sitename');
        // Stored escaped (htmlspecialchars + addslashes) by the company settings form.
        $name = is_string($stored) ? trim(stripslashes(html_entity_decode($stored, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) : '';

        return $name === '' ? $subject : sprintf($this->language->__('reminders.email_subject_workspace'), $name, $subject);
    }

    /** "Wed: 2 planned (1 with a set time)". */
    private function plannedLine(array $day): string
    {
        return WeeklyLines::planned($this->language, $day);
    }

    /** "You finished 6 to-dos last week." */
    private function finishedLine(int $count): string
    {
        return WeeklyLines::finished($this->language, $count);
    }

    /** "Today", "Tomorrow", else the weekday ("Fri") of the day $daysUntil after the week's start. */
    private function dayLabel(array $week, int $daysUntil): string
    {
        return match (true) {
            $daysUntil <= 0 => $this->language->__('reminders.email_today'),
            $daysUntil === 1 => $this->language->__('reminders.email_tomorrow'),
            // A week or more away (a morning notice folded into the week): the date, so
            // it can't be read as this week's weekday.
            $daysUntil >= 7 => CarbonImmutable::parse($week['week']['start'])->addDays($daysUntil)->format('M j'),
            default => $this->dayName((int) CarbonImmutable::parse($week['week']['start'])->addDays($daysUntil)->dayOfWeekIso, true),
        };
    }

    private function dayName(int $isoDay, bool $short): string
    {
        return WeeklyLines::dayName($this->language, $isoDay, $short);
    }

    /** "Fri · Project", or just the when-part for a project end. */
    private function itemDetail(array $item, string $when): string
    {
        return $when.($item['projectName'] !== '' && $item['kind'] !== 'project' ? ' · '.$item['projectName'] : '');
    }

    /**
     * The summary time as the recipient reads times: their own time format setting, else the
     * language's default (the scheduler has no session, so it's read from storage).
     */
    private function timeForPerson(int $userId, string $summaryTime): string
    {
        $stored = $this->settings->getSetting('usersettings.'.$userId.'.time_format');
        $format = is_string($stored) && trim($stored) !== '' ? html_entity_decode($stored, ENT_QUOTES) : (string) $this->language->__('language.timeformat');

        return ReminderSettings::formatTime($summaryTime, $format !== '' && $format !== 'language.timeformat' ? $format : 'H:i');
    }

    /**
     * Where the summary's inbox row, email button and push lead: the web home with the "Coming up"
     * panel open. Push data keeps module 'reminders', so apps can route by module instead.
     */
    public function comingUpUrl(): string
    {
        return rtrim($this->trustedAppUrl->forLinks(), '/').'/dashboard/home#/notifications/comingUp';
    }

    /** "2 due today, 1 due tomorrow, 1 coming up". */
    public function countsLine(array $summary): string
    {
        $parts = [];
        if ($summary['dueToday'] > 0) {
            $parts[] = sprintf($this->language->__('reminders.count_today'), $summary['dueToday']);
        }
        if ($summary['dueTomorrow'] > 0) {
            $parts[] = sprintf($this->language->__('reminders.count_tomorrow'), $summary['dueTomorrow']);
        }
        if ($summary['later'] > 0) {
            $parts[] = sprintf($this->language->__('reminders.count_later'), $summary['later']);
        }

        return $parts === [] ? $this->language->__('reminders.summary_title') : implode(', ', $parts);
    }

    /** "Due today", "Due tomorrow", "Due in 3 days"; "Ends …" for milestones and projects. */
    public function whenText(string $kind, int $daysUntil): string
    {
        $prefix = $kind === 'task' ? 'reminders.due' : 'reminders.ends';

        return match (true) {
            $daysUntil <= 0 => $this->language->__($prefix.'_today'),
            $daysUntil === 1 => $this->language->__($prefix.'_tomorrow'),
            default => sprintf($this->language->__($prefix.'_in_days'), $daysUntil),
        };
    }

    /**
     * The push body: the first two items, then "and N more". Plain text, one item per line.
     *
     * @param  array<string, mixed>  $summary
     */
    private function summaryPushBody(array $summary): string
    {
        $lines = [];
        foreach (array_slice($summary['items'], 0, 2) as $item) {
            $lines[] = $item['title'].' · '.$this->whenText($item['kind'], $item['daysUntil']);
        }

        $rest = count($summary['items']) - count($lines) + $summary['moreCount'];
        if ($summary['routine']['count'] > 0) {
            $lines[] = sprintf($this->language->__('reminders.routine'), $summary['routine']['count']);
        }
        if ($rest > 0) {
            $lines[] = sprintf($this->language->__('reminders.more'), $rest);
        }

        return implode("\n", $lines);
    }

    /**
     * The morning email: "First up today" (today's first to-do), then the rest grouped by day
     * (today, tomorrow, the rest of the next 7 days, later), a button to the home page, and a
     * footer that says why this email came and where to change it. The text part mirrors it.
     *
     * @param  array<string, mixed>  $summary
     * @param  string  $displayTime  The summary time as the person reads times ("02:00 PM", "14:00").
     * @return array{html: string, text: string}
     */
    public function summaryEmail(array $summary, string $homeUrl, string $firstname, string $displayTime): array
    {
        $blocks = new SummaryEmailBlocks($this->language);
        $blocks->intro($this->language->__('reminders.email_intro'));

        $first = $this->firstUp($summary['items']);

        $groups = [
            'today' => ['heading' => $this->language->__('reminders.email_today'), 'items' => []],
            'tomorrow' => ['heading' => $this->language->__('reminders.email_tomorrow'), 'items' => []],
            'week' => ['heading' => $this->language->__('reminders.email_this_week'), 'items' => []],
            // "more" can list a started to-do due weeks away: it isn't "this week".
            'later' => ['heading' => $this->language->__('reminders.email_later'), 'items' => []],
        ];
        foreach ($summary['items'] as $item) {
            if ($first !== null && $this->itemKey($item) === $this->itemKey($first)) {
                continue;
            }
            $group = match (true) {
                $item['daysUntil'] <= 0 => 'today',
                $item['daysUntil'] === 1 => 'tomorrow',
                $item['daysUntil'] <= 7 => 'week',
                default => 'later',
            };
            $groups[$group]['items'][] = $item;
        }

        foreach ($groups as $key => $group) {
            $routine = $key === 'today' && $summary['routine']['count'] > 0
                ? sprintf($this->language->__('reminders.routine'), $summary['routine']['count'])
                : null;
            $hasFirst = $key === 'today' && $first !== null;
            if ($group['items'] === [] && $routine === null && ! $hasFirst) {
                continue;
            }

            $badge = match ($key) {
                'today' => SummaryEmailBlocks::BADGE_TODAY,
                'tomorrow' => SummaryEmailBlocks::BADGE_TOMORROW,
                default => null,
            };
            $blocks->openPanel($group['heading'], $badge, $badge !== null ? $this->weekdayOf($summary['date'], $key === 'today' ? 0 : 1) : null);
            if ($hasFirst) {
                $blocks->firstUp($first, $this->dayGroupDetail($first), $this->language->__('reminders.email_open_day'), $this->myDayUrl(), $this->itemContext($first));
            }
            foreach ($group['items'] as $item) {
                // Under Today and Tomorrow the heading already says when a to-do is due.
                $detail = $badge !== null ? $this->dayGroupDetail($item) : $this->itemDetail($item, $this->whenText($item['kind'], $item['daysUntil']));
                $blocks->row($item, $detail, $this->itemContext($item));
            }
            if ($routine !== null) {
                $blocks->note($routine);
            }
            $blocks->closePanel();
        }

        if ($summary['moreCount'] > 0) {
            $blocks->note(sprintf($this->language->__('reminders.more'), $summary['moreCount']));
        }
        if ($summary['overdueCount'] > 0) {
            $blocks->note(sprintf($this->language->__('reminders.still_open'), $summary['overdueCount']));
        }

        $blocks->button($this->language->__('reminders.email_button'), $homeUrl);

        $settingsUrl = MailerCore::notificationEmailUrl(rtrim($this->trustedAppUrl->forLinks(), '/').'/users/editOwn#notifications', 'reminders');
        $footer = sprintf($this->language->__('reminders.email_footer'), $this->escape($displayTime), $this->escape($settingsUrl));
        $text = $blocks->text();
        $text[] = '';
        $text[] = sprintf($this->language->__('reminders.email_footer_text'), $displayTime, $settingsUrl);

        return $this->assemble($blocks, $this->language->__('reminders.email_label_morning'), $firstname, $text, $footer);
    }

    /**
     * Sends a summary email. The HTML is the whole email (the frame included), so the mailer
     * sends it without its notification frame.
     *
     * @param  array{html: string, text: string}  $email
     */
    private function sendMail(string $to, string $subject, array $email): void
    {
        $mailer = app()->make(MailerCore::class);
        $mailer->setContext('reminders');
        $mailer->setSubject($subject);
        $mailer->setHtml($email['html'], true);
        $mailer->setText($email['text']);
        $mailer->sendMail([$to], 'Leantime');
    }

    /** The per-user push switch: on unless stored as '0'. */
    private function pushEnabled(int $userId): bool
    {
        $stored = $this->settings->getSetting('usersettings.'.$userId.'.pushNotifications');

        return $stored === false || $stored === null || $stored === '' || (string) $stored === '1';
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
