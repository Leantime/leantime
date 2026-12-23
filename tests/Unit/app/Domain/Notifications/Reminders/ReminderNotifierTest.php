<?php

namespace Unit\app\Domain\Notifications\Reminders;

use Carbon\CarbonImmutable;
use Leantime\Core\Http\TrustedAppUrl;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Mailer as MailerCore;
use Leantime\Domain\Notifications\Services\Notifications as NotificationService;
use Leantime\Domain\Notifications\Services\Push;
use Leantime\Domain\Notifications\Services\ReminderNotifier;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Unit\TestCase;

/**
 * The morning summary goes through the existing channels: the inbox always and first, email right
 * away when the person kept email on, push when they kept push on.
 */
final class ReminderNotifierTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<int, array<string, mixed>> */
    private array $inbox = [];

    /** @var array<int, array{to: array, subject: string, html: string, standalone: bool, text: string}> */
    private array $emails = [];

    /** @var array<int, array{userIds: array, title: string, body: string, data: array}> */
    private array $pushes = [];

    /** @var array<string, string> */
    private array $settings = [];

    private bool $pushFails = false;

    private ?bool $inboxResult = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->inbox = [];
        $this->emails = [];
        $this->pushes = [];
        $this->settings = [];
        $this->pushFails = false;
        $this->inboxResult = true;

        $mail = ['subject' => '', 'html' => '', 'standalone' => false, 'text' => ''];
        app()->instance(MailerCore::class, $this->make(MailerCore::class, [
            'setContext' => fn (): null => null,
            'setSubject' => function ($subject) use (&$mail): void {
                $mail['subject'] = $subject;
            },
            'setHtml' => function ($html, $hideWrapper = false) use (&$mail): void {
                $mail['html'] = $html;
                $mail['standalone'] = $hideWrapper;
            },
            'setText' => function ($text) use (&$mail): void {
                $mail['text'] = $text;
            },
            'sendMail' => function (array $to) use (&$mail): bool {
                $this->emails[] = ['to' => $to] + $mail;

                return true;
            },
        ]));
    }

    private function notifier(): ReminderNotifier
    {
        $strings = parse_ini_file(APP_ROOT.'/app/Language/en-US.ini', false, INI_SCANNER_RAW);

        return new ReminderNotifier(
            $this->make(NotificationService::class, ['addNotifications' => function (array $rows): ?bool {
                if ($this->inboxResult === true) {
                    $this->inbox = array_merge($this->inbox, $rows);
                }

                return $this->inboxResult;
            }]),
            $this->make(SettingRepository::class, ['getSetting' => fn (string $key) => $this->settings[$key] ?? false]),
            $this->make(LanguageCore::class, ['__' => fn (string $key) => $strings[$key] ?? $key]),
            $this->make(Push::class, ['send' => function (array $userIds, string $title, string $body, array $data = []): void {
                if ($this->pushFails) {
                    throw new \RuntimeException('relay down');
                }
                $this->pushes[] = compact('userIds', 'title', 'body', 'data');
            }]),
            $this->make(TrustedAppUrl::class, ['forLinks' => fn (): string => 'https://pm.example.test']),
        );
    }

    private function summary(): array
    {
        $item = fn (string $kind, int $id, string $title, int $days): array => ['kind' => $kind, 'id' => $id, 'title' => $title, 'projectId' => 1, 'projectName' => 'Website', 'due' => '', 'daysUntil' => $days, 'url' => 'https://pm.example.test/x/'.$id];

        return [
            'date' => '2026-11-22',
            'items' => [$item('task', 1, 'Send the invoice', 0), $item('task', 2, 'Call <Ada>', 1), $item('milestone', 3, 'Beta', 7)],
            'moreCount' => 2,
            'routine' => ['count' => 1, 'items' => []],
            'overdueCount' => 3,
            'dueToday' => 2,
            'dueTomorrow' => 1,
            'later' => 3,
            'isEmpty' => false,
        ];
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-11-22 08:00:00', 'UTC');
    }

    public function test_a_summary_goes_to_the_inbox_email_and_push(): void
    {
        $this->notifier()->sendSummary(['id' => 7, 'notifications' => 1, 'username' => 'sam@example.test'], $this->summary(), $this->now());

        $this->assertCount(1, $this->inbox);
        $this->assertSame('morning_summary', $this->inbox[0]['type']);
        $this->assertSame('reminders', $this->inbox[0]['module']);
        $this->assertSame('Your morning summary: 2 due today, 1 due tomorrow, 3 coming up', $this->inbox[0]['message']);
        $this->assertSame('2026-11-22 08:00:00', $this->inbox[0]['datetime']);
        $this->assertSame('https://pm.example.test/dashboard/home#/notifications/comingUp', $this->inbox[0]['url'], 'the row opens the Coming up panel');

        $this->assertCount(1, $this->emails);
        $this->assertSame(['sam@example.test'], $this->emails[0]['to']);
        $this->assertSame('Coming up: 2 due today, 1 due tomorrow, 3 coming up', $this->emails[0]['subject']);
        $this->assertStringContainsString('Call &lt;Ada&gt;', $this->emails[0]['html'], 'titles are escaped');
        $this->assertStringContainsString('>Tomorrow</td><td style="padding-left: 10px; font-size: 15px; line-height: 1.4; color: #4a5a63;">Monday</td>', $this->emails[0]['html'], 'the Tomorrow badge names the day');
        $this->assertStringNotContainsString('Due tomorrow', $this->emails[0]['html'], 'under the Tomorrow heading the row shows only its project');
        $this->assertStringContainsString('Ends in 7 days', $this->emails[0]['html']);
        $this->assertStringContainsString('And 2 more', $this->emails[0]['html']);
        $this->assertStringContainsString('3 still open from earlier', $this->emails[0]['html']);
        $this->assertStringNotContainsString("\n", $this->emails[0]['html'], 'the mailer turns newlines into breaks');

        $this->assertCount(1, $this->pushes);
        $this->assertSame([7], $this->pushes[0]['userIds']);
        $this->assertSame('2 due today, 1 due tomorrow, 3 coming up', $this->pushes[0]['title']);
        $this->assertSame("Send the invoice · Due today\nCall <Ada> · Due tomorrow\nRepeating to-dos today: 1\nAnd 3 more", $this->pushes[0]['body']);
        $this->assertSame(['module' => 'reminders', 'moduleId' => '0', 'type' => 'morning_summary', 'threadId' => 'morning-summary', 'url' => 'https://pm.example.test/dashboard/home#/notifications/comingUp', 'tier' => Push::TIER_DIRECT, 'category' => Push::CATEGORY_NONE], $this->pushes[0]['data']);
    }

    public function test_the_email_greets_by_name_groups_by_day_and_explains_its_own_settings(): void
    {
        $this->notifier()->sendSummary(
            ['id' => 7, 'notifications' => 1, 'username' => 'sam@example.test', 'firstname' => 'Sam <B>'],
            $this->summary(),
            $this->now(),
            '07:30'
        );

        $email = $this->emails[0];
        $html = $email['html'];
        $this->assertTrue($email['standalone'], 'the HTML is the whole email: the account-email frame, not the notification one');
        $this->assertStringContainsString('>Morning summary</h1>', $html, 'it says which summary it is');
        $this->assertStringContainsString('>Hi Sam &lt;B&gt;,</p>', $html, 'the name is escaped');
        $this->assertStringContainsString('bgcolor="#f2f6f8"', $html, 'the account emails\' page');
        $this->assertStringContainsString('src="'.MailerCore::LOGO_SRC.'"', $html, 'the workspace logo');
        $this->assertLessThan(strpos($html, '>Morning summary</h1>'), strpos($html, MailerCore::LOGO_SRC));
        $firstUp = strpos($html, '>First up<');
        $today = strpos($html, '>Today<');
        $tomorrow = strpos($html, '>Tomorrow<');
        $week = strpos($html, '>Coming up this week<');
        $this->assertNotFalse($firstUp);
        $this->assertNotFalse($today);
        $this->assertTrue($today < $firstUp && $firstUp < strpos($html, 'Send the invoice') && strpos($html, 'Send the invoice') < $tomorrow, 'today\'s first to-do is First up, inside Today');
        $this->assertSame(1, substr_count($html, 'Send the invoice'), 'and is not listed again under Today');
        $this->assertMatchesRegularExpression('#<a href="https://pm.example.test/dashboard/home" [^>]*>Open my day</a>#', $html, 'Open my day leads to the web home');
        $this->assertTrue($tomorrow < strpos($html, 'Call &lt;Ada&gt;') && strpos($html, 'Call &lt;Ada&gt;') < $week, 'tomorrow\'s to-do sits under Tomorrow');
        $this->assertLessThan(strpos($html, 'Beta'), $week, 'the milestone sits under Coming up this week');
        $this->assertTrue($today < strpos($html, 'Repeating to-dos today: 1') && strpos($html, 'Repeating to-dos today: 1') < $tomorrow, 'the routine line belongs to Today');
        $this->assertStringContainsString('https://pm.example.test/x/1', $html, 'each item links to it');
        $this->assertStringContainsString('>See what&#039;s coming up</a>', $html);
        $this->assertStringContainsString('href="https://pm.example.test/dashboard/home#/notifications/comingUp"', $html, 'the closing button opens the Coming up panel');
        $this->assertStringNotContainsString("\n", $html);

        $this->assertStringContainsString('at 7:30 AM (your time)', $html, 'no time format of their own: the language default (h:i A)');
        $this->assertStringContainsString("href='https://pm.example.test/users/editOwn#notifications'", $html);
        $this->assertGreaterThan(strpos($html, '>See what&#039;s coming up</a>'), strpos($html, 'at 7:30 AM (your time)'), 'the settings line is small print under the card');
        $this->assertStringNotContainsString('unsubscribe', $html);

        $text = $email['text'];
        $this->assertStringStartsWith("Morning summary\n\nHi Sam <B>,\n\nHere is what's coming up for you.", $text);
        $this->assertStringContainsString("Today · Sunday\nFirst up: Send the invoice (Website): https://pm.example.test/x/1\nOpen my day: https://pm.example.test/dashboard/home\nRepeating to-dos today: 1", $text);
        $this->assertStringContainsString("Tomorrow · Monday\n- Call <Ada> (Website): https://pm.example.test/x/2", $text);
        $this->assertMatchesRegularExpression('#<td bgcolor="\#006c9e"[^>]*>Today</td>#', $html, 'Today: a filled badge');
        $this->assertSame(1, substr_count($html, 'bgcolor="#e8f3f7"'), 'only the Today panel is tinted');
        $this->assertMatchesRegularExpression('#<td style="background-color: \#ffffff; color: \#006c9e; border: 1px solid \#006c9e;[^>]*>Tomorrow</td>#', $html, 'Tomorrow: an outlined one');
        $this->assertStringContainsString("Coming up this week\n- Beta (Ends in 7 days · Website): https://pm.example.test/x/3", $text);
        $this->assertStringContainsString('3 still open from earlier', $text);
        $this->assertStringContainsString("See what's coming up: https://pm.example.test/dashboard/home#/notifications/comingUp", $text);
        $this->assertStringContainsString('at 7:30 AM (your time). Change the time or turn it off in your notification settings: https://pm.example.test/users/editOwn#notifications', $text);
    }

    public function test_nothing_leaves_the_server_when_the_inbox_row_is_not_written(): void
    {
        foreach ([false, null] as $result) {
            $this->inboxResult = $result;
            try {
                $this->notifier()->sendSummary(['id' => 7, 'notifications' => 1, 'username' => 'sam@example.test'], $this->summary(), $this->now());
                $this->fail('a summary without its inbox record');
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame([], $this->emails);
        $this->assertSame([], $this->pushes);
    }

    public function test_items_more_than_a_week_away_are_not_called_this_week(): void
    {
        $summary = $this->summary();
        $summary['items'][] = ['kind' => 'task', 'id' => 4, 'title' => 'Write the annual report', 'projectId' => 1, 'projectName' => 'Website', 'due' => '', 'daysUntil' => 12, 'url' => 'https://pm.example.test/x/4'];

        $email = $this->notifier()->summaryEmail($summary, 'https://pm.example.test/dashboard/home', 'Sam', '08:00 AM');

        $week = strpos($email['html'], '>Coming up this week<');
        $later = strpos($email['html'], '>Later<');
        $this->assertNotFalse($later);
        $this->assertTrue($week < strpos($email['html'], 'Beta') && strpos($email['html'], 'Beta') < $later, '7 days away is this week');
        $this->assertLessThan(strpos($email['html'], 'Write the annual report'), $later, '12 days away is later');
        $this->assertStringContainsString("Later\n- Write the annual report (Due in 12 days · Website)", $email['text']);
    }

    public function test_the_email_names_the_time_in_the_recipient_s_own_format(): void
    {
        $user = ['id' => 7, 'notifications' => 1, 'username' => 'sam@example.test'];

        $this->settings['usersettings.7.time_format'] = 'H:i';
        $this->notifier()->sendSummary($user, $this->summary(), $this->now(), '14:00');
        $this->assertStringContainsString('at 14:00 (your time)', $this->emails[0]['html'], '24-hour');

        $this->settings['usersettings.7.time_format'] = 'h:i A';
        $this->notifier()->sendSummary($user, $this->summary(), $this->now(), '14:00');
        $this->assertStringContainsString('at 2:00 PM (your time)', $this->emails[1]['html'], '12-hour');
        $this->assertStringContainsString('at 2:00 PM (your time). Change the time', $this->emails[1]['text']);

        $this->settings['usersettings.8.time_format'] = 'H:i'; // someone else's setting doesn't count
        unset($this->settings['usersettings.7.time_format']);
        $this->notifier()->sendSummary($user, $this->summary(), $this->now(), '14:00');
        $this->assertStringContainsString('at 2:00 PM (your time)', $this->emails[2]['html'], 'the language default');
    }

    public function test_the_email_falls_back_to_the_plain_greeting_without_a_first_name(): void
    {
        $this->notifier()->sendSummary(['id' => 7, 'notifications' => 1, 'username' => 'sam@example.test', 'firstname' => ''], $this->summary(), $this->now());

        $this->assertStringContainsString('>Hi there,</p>', $this->emails[0]['html']);
        $this->assertStringContainsString("Morning summary\n\nHi there,\n\n", $this->emails[0]['text']);
        $this->assertStringContainsString('at 8:00 AM (your time)', $this->emails[0]['html'], 'the default time');
    }

    public function test_the_inbox_row_is_written_before_email_and_push(): void
    {
        $order = [];
        $notifier = new ReminderNotifier(
            $this->make(NotificationService::class, ['addNotifications' => function () use (&$order): bool {
                $order[] = 'inbox';

                return true;
            }]),
            $this->make(SettingRepository::class, ['getSetting' => fn (): bool => false]),
            $this->make(LanguageCore::class, ['__' => fn (string $key): string => $key]),
            $this->make(Push::class, ['send' => function () use (&$order): void {
                $order[] = 'push';
            }]),
            $this->make(TrustedAppUrl::class, ['forLinks' => fn (): string => 'https://pm.example.test']),
        );
        app()->instance(MailerCore::class, $this->make(MailerCore::class, [
            'setContext' => fn (): null => null, 'setSubject' => fn (): null => null, 'setHtml' => fn (): null => null, 'setText' => fn (): null => null,
            'sendMail' => function () use (&$order): bool {
                $order[] = 'email';

                return true;
            },
        ]));

        $notifier->sendSummary(['id' => 7, 'notifications' => 1, 'username' => 'sam@example.test'], $this->summary(), $this->now());

        $this->assertSame(['inbox', 'email', 'push'], $order);
    }

    public function test_email_and_push_follow_the_person_s_switches_and_one_failure_never_stops_the_rest(): void
    {
        $this->settings['usersettings.7.pushNotifications'] = '0';
        $this->notifier()->sendSummary(['id' => 7, 'notifications' => 0, 'username' => 'sam@example.test'], $this->summary(), $this->now());
        $this->assertCount(1, $this->inbox);
        $this->assertSame([], $this->emails);
        $this->assertSame([], $this->pushes);

        $this->settings = [];
        $this->pushFails = true;
        $this->notifier()->sendSummary(['id' => 7, 'notifications' => 1, 'username' => 'sam@example.test'], $this->summary(), $this->now());
        $this->assertCount(2, $this->inbox);
        $this->assertCount(1, $this->emails);
    }

    /** A week as WeeklySummaryBuilder::buildWeek() returns it: Monday 2026-11-23 to Sunday. */
    private function week(bool $withToday = false, bool $withPlugin = true): array
    {
        $item = fn (string $kind, int $id, string $title, int $days): array => ['kind' => $kind, 'id' => $id, 'title' => $title, 'projectId' => 1, 'projectName' => 'Website', 'due' => '', 'daysUntil' => $days, 'url' => 'https://pm.example.test/x/'.$id, 'isYours' => true];
        $ahead = [
            'kind' => 'ahead',
            'items' => [$item('task', 1, 'Send the invoice', 0), $item('milestone', 3, 'Beta', 3), $item('task', 2, 'Call <Ada>', 4)],
            'moreCount' => 2,
            'dueCount' => 4,
            'endingCount' => 1,
            'planned' => [['date' => '2026-11-25', 'count' => 2, 'timeBoxed' => 1], ['date' => '2026-11-26', 'count' => 1, 'timeBoxed' => 0]],
            'plannedCount' => 3,
            'routine' => ['count' => 1],
            'overdueCount' => 2,
        ];
        $lookBack = [
            'kind' => 'lookBack', 'start' => '2026-11-16', 'end' => '2026-11-22', 'count' => 6,
            'items' => [
                ['kind' => 'task', 'id' => 9, 'title' => 'Ship v2', 'projectId' => 1, 'projectName' => 'Website', 'url' => 'https://pm.example.test/x/9', 'isYours' => true, 'milestoneId' => null, 'finishedAt' => '2026-11-20T10:00:00Z', 'closedBy' => ['userId' => 8, 'name' => 'Marcel']],
            ],
        ];
        $today = $withToday ? ['kind' => 'today'] + $this->summary() : null;
        $plugin = ['kind' => 'plugin:myweek.picks', 'title' => 'What you picked', 'lines' => ['Sooner: 2'], 'url' => 'https://pm.example.test/my-week', 'countsForSending' => true];

        return [
            'week' => ['start' => '2026-11-23', 'end' => '2026-11-29'],
            'today' => $today,
            'ahead' => $ahead,
            'lookBack' => $lookBack,
            'sections' => array_values(array_filter([$today, $ahead, $lookBack, $withPlugin ? $plugin : null])),
            'isEmpty' => false,
        ];
    }

    public function test_a_weekly_summary_writes_its_own_inbox_row_first(): void
    {
        $this->notifier()->recordWeekly(['id' => 7, 'notifications' => 1], $this->week(), CarbonImmutable::parse('2026-11-23 08:00:00', 'UTC'));

        $this->assertCount(1, $this->inbox);
        $this->assertSame('weekly_summary', $this->inbox[0]['type']);
        $this->assertSame(0, $this->inbox[0]['moduleId'], 'without Today');
        $this->assertSame('reminders', $this->inbox[0]['module']);
        $this->assertSame('Your week: 5 due, 3 planned', $this->inbox[0]['message']);
        $this->assertSame('https://pm.example.test/dashboard/home#/notifications/thisWeek', $this->inbox[0]['url']);
        $this->assertSame('2026-11-23 08:00:00', $this->inbox[0]['datetime']);

        $this->inboxResult = null;
        $this->expectException(\RuntimeException::class);
        $this->notifier()->recordWeekly(['id' => 7, 'notifications' => 1], $this->week(), CarbonImmutable::parse('2026-11-23 08:00:00', 'UTC'));
    }

    public function test_a_weekly_row_with_today_says_so(): void
    {
        $this->notifier()->recordWeekly(['id' => 7, 'notifications' => 1], $this->week(withToday: true), CarbonImmutable::parse('2026-11-23 08:00:00', 'UTC'));

        $this->assertSame(1, $this->inbox[0]['moduleId'], 'the morning summary reads this');
    }

    public function test_a_week_of_only_planned_days_or_routines_still_has_a_push_body(): void
    {
        $week = $this->week(withPlugin: false);
        $week['ahead']['items'] = [];
        $week['lookBack'] = null;
        $week['sections'] = [$week['ahead']];

        $this->notifier()->deliverWeekly(['id' => 7, 'notifications' => 0], $week, 1, '08:00');

        $this->assertSame("Wed: 2 planned (1 with a set time)\nThu: 1 planned\nRepeating to-dos this week: 1", $this->pushes[0]['body']);
    }

    public function test_the_weekly_push_is_routed_like_the_morning_one_and_says_whether_today_is_in_it(): void
    {
        $this->notifier()->deliverWeekly(['id' => 7, 'notifications' => 0], $this->week(withToday: true), 1, '08:00');

        $this->assertSame([], $this->emails, 'email off');
        $this->assertCount(1, $this->pushes);
        $this->assertSame('This week: 5 due, 3 planned', $this->pushes[0]['title']);
        $this->assertSame("Today: 2 due today, 1 due tomorrow, 3 coming up\nSend the invoice · Today\nBeta · Thu", $this->pushes[0]['body'], 'about three short lines, today first');
        $this->assertSame(['module' => 'reminders', 'moduleId' => '0', 'type' => 'weekly_summary', 'threadId' => 'weekly-summary', 'url' => 'https://pm.example.test/dashboard/home#/notifications/thisWeek', 'includesToday' => '1', 'tier' => Push::TIER_DIRECT, 'category' => Push::CATEGORY_NONE], $this->pushes[0]['data']);

        $this->pushes = [];
        $this->notifier()->deliverWeekly(['id' => 7, 'notifications' => 0], $this->week(), 1, '08:00');
        $this->assertSame('0', $this->pushes[0]['data']['includesToday']);
        $this->assertSame("Send the invoice · Today\nBeta · Thu\nYou finished 6 to-dos last week.", $this->pushes[0]['body']);
    }

    public function test_the_weekly_email_has_this_week_last_week_and_plugin_sections(): void
    {
        $this->settings['usersettings.7.time_format'] = 'h:i A';

        $this->notifier()->deliverWeekly(['id' => 7, 'notifications' => 1, 'username' => 'sam@example.test', 'firstname' => 'Sam'], $this->week(), 5, '16:30');

        $this->assertCount(1, $this->emails);
        $email = $this->emails[0];
        $this->assertSame(['sam@example.test'], $email['to']);
        $this->assertSame('This week: 5 due, 3 planned', $email['subject']);
        $this->assertTrue($email['standalone']);
        $this->assertStringContainsString('>Weekly summary</h1>', $email['html']);
        $this->assertStringContainsString('>Hi Sam,</p>', $email['html']);

        foreach (['Here is your week.', 'This week', 'Send the invoice', '>Today<', 'Beta', 'Milestone ends · Website', '>Thu<', 'Call &lt;Ada&gt;', '>Fri<', 'And 2 more', 'Repeating to-dos this week: 1',
            'Wed: 2 planned (1 with a set time)', 'Thu: 1 planned', '2 still open from earlier',
            'Last week', 'You finished 6 to-dos last week.', 'Ship v2', 'Website · closed by Marcel',
            'What you picked', 'Sooner: 2', 'See your week'] as $text) {
            $this->assertStringContainsString($text, $email['html']);
        }
        $this->assertStringNotContainsString('<Ada>', $email['html'], 'escaped');
        $this->assertStringContainsString('dashboard/home#/notifications/thisWeek', $email['html']);
        $this->assertStringContainsString('on Friday at 4:30 PM (your time)', $email['html'], 'the person\'s day and time format');
        $this->assertStringContainsString('- Call <Ada> (Fri · Website): ', $email['text'], 'the text part mirrors it');
        $this->assertStringNotContainsString('<p', $email['text']);
    }

    public function test_the_weekly_email_puts_today_first_when_it_is_folded_in(): void
    {
        $this->notifier()->deliverWeekly(['id' => 7, 'notifications' => 1, 'username' => 'sam@example.test'], $this->week(withToday: true, withPlugin: false), 1, '08:00');

        $html = $this->emails[0]['html'];
        $this->assertLessThan(strpos($html, '>This week<'), strpos($html, '>Today<'));
        $this->assertStringContainsString('Repeating to-dos today: 1', $html);
        $this->assertStringNotContainsString('What you picked', $html);
    }

    public function test_with_today_folded_in_each_to_do_is_listed_once(): void
    {
        $week = $this->week(withToday: true, withPlugin: false);

        $email = $this->notifier()->weeklyEmail($week, 'https://pm.example.test/week', 'Sam', 'Monday', '08:00 AM');
        $html = $email['html'];

        $this->assertStringContainsString('Here is today and your week.', $html);
        $this->assertStringContainsString('Your morning summary is part of this email today.', $html);
        $this->assertLessThan(strpos($html, '>This week<'), strpos($html, '>First up<'));
        $this->assertSame(1, substr_count($html, 'Send the invoice'), 'First up today, not again under This week');
        $this->assertSame(1, substr_count($html, 'Call &lt;Ada&gt;'), 'tomorrow\'s to-do is left to This week');
        $this->assertSame(1, substr_count($html, '>Beta<'));
        $this->assertStringNotContainsString('And 2 more</p></div><div', substr($html, 0, (int) strpos($html, '>This week<')), 'the morning part has no "more" line of its own');
        $this->assertStringContainsString('First up: Send the invoice (Website)', $email['text']);
        $this->assertStringStartsWith("Weekly summary\n\nHi Sam,", $email['text']);
    }

    public function test_with_today_folded_in_the_week_still_says_how_many_more_there_are(): void
    {
        $week = $this->week(withToday: true, withPlugin: false);
        // Everything the week lists is already shown above, but more is waiting.
        $week['ahead']['items'] = [$week['ahead']['items'][0]];
        $week['today']['items'] = [$week['today']['items'][0]];
        $week['ahead']['routine'] = ['count' => 0];
        $week['ahead']['planned'] = [];

        $email = $this->notifier()->weeklyEmail($week, 'https://pm.example.test/week', 'Sam', 'Monday', '08:00 AM');

        $this->assertStringContainsString('>This week<', $email['html']);
        $this->assertStringContainsString('And 2 more', $email['html']);
        $this->assertStringContainsString("This week\nAnd 2 more", $email['text']);
    }

    public function test_a_week_ahead_notice_from_the_morning_summary_is_kept(): void
    {
        $week = $this->week(withToday: true, withPlugin: false);
        // The morning summary warns about a milestone ending in 7 days; the week covers 0-6.
        $week['today']['items'][] = ['kind' => 'milestone', 'id' => 8, 'title' => 'Launch', 'projectId' => 1, 'projectName' => 'Website', 'due' => '', 'daysUntil' => 7, 'url' => 'https://pm.example.test/x/8'];

        $email = $this->notifier()->weeklyEmail($week, 'https://pm.example.test/week', 'Sam', 'Monday', '08:00 AM');

        $this->assertSame(1, substr_count($email['html'], '>Launch<'), 'listed once, under This week');
        $this->assertGreaterThan(strpos($email['html'], '>This week<'), strpos($email['html'], '>Launch<'));
        $this->assertStringContainsString('>Nov 30<', $email['html'], 'a week out: the date, not a weekday');
        $this->assertStringContainsString('- Launch (Nov 30 · Website): https://pm.example.test/x/8', $email['text']);
    }

    /** Whole lists, as the dispatcher builds them when Today is folded in (no limit, no "more"). */
    private function wholeWeek(array $todayItems, array $aheadItems): array
    {
        $week = $this->week(withToday: true, withPlugin: false);
        $week['today']['items'] = $todayItems;
        $week['today']['moreCount'] = 0;
        $week['today']['routine'] = ['count' => 0, 'items' => []];
        $week['ahead']['items'] = $aheadItems;
        $week['ahead']['moreCount'] = 0;
        $week['ahead']['routine'] = ['count' => 0];
        $week['ahead']['planned'] = [];
        $week['ahead']['overdueCount'] = 0;

        return $week;
    }

    private function item(string $kind, int $id, string $title, int $days): array
    {
        return ['kind' => $kind, 'id' => $id, 'title' => $title, 'projectId' => 1, 'projectName' => 'Website', 'due' => '', 'daysUntil' => $days, 'url' => 'https://pm.example.test/x/'.$id, 'priority' => null];
    }

    public function test_the_combined_email_counts_more_only_for_what_it_leaves_out(): void
    {
        // Five milestones end today and a to-do is due tomorrow: all six are listed, nothing "more".
        $endingToday = array_map(fn (int $i): array => $this->item('milestone', 20 + $i, 'Milestone '.$i, 0), range(1, 5));
        $tomorrow = $this->item('task', 30, 'Call the printer', 1);
        $email = $this->notifier()->weeklyEmail($this->wholeWeek(array_merge($endingToday, [$tomorrow]), array_merge($endingToday, [$tomorrow])), 'https://pm.example.test/week', 'Sam', 'Monday', '08:00 AM');

        foreach (range(1, 5) as $i) {
            $this->assertSame(1, substr_count($email['html'], '>Milestone '.$i.'<'));
        }
        $this->assertSame(1, substr_count($email['html'], '>Call the printer<'));
        $this->assertStringNotContainsString('more', $email['text']);
    }

    public function test_the_combined_email_says_how_many_week_ahead_notices_it_leaves_out(): void
    {
        // Six milestones end in seven days (morning notices past the week): five listed, "And 1 more".
        $weekOut = array_map(fn (int $i): array => $this->item('milestone', 40 + $i, 'Launch '.$i, 7), range(1, 6));
        $email = $this->notifier()->weeklyEmail($this->wholeWeek(array_merge([$this->item('task', 1, 'Send the invoice', 0)], $weekOut), []), 'https://pm.example.test/week', 'Sam', 'Monday', '08:00 AM');

        $this->assertSame(5, preg_match_all('/>Launch \d</', $email['html']));
        $this->assertStringContainsString('And 1 more', $email['html']);
        $this->assertStringContainsString('And 1 more', $email['text']);
    }

    public function test_today_lists_at_most_five_and_counts_the_rest(): void
    {
        $dueToday = array_map(fn (int $i): array => $this->item('task', 50 + $i, 'Today task '.$i, 0), range(1, 7));
        $email = $this->notifier()->weeklyEmail($this->wholeWeek($dueToday, $dueToday), 'https://pm.example.test/week', 'Sam', 'Monday', '08:00 AM');

        $this->assertSame(5, preg_match_all('/>Today task \d</', $email['html']), 'First up and four more');
        $this->assertStringContainsString('And 2 more', $email['html']);
        $this->assertStringNotContainsString('>This week<', $email['html'], 'the two left out are not listed again under This week');
    }

    public function test_priority_shows_on_first_up_and_only_high_or_critical_in_lists(): void
    {
        $week = $this->week(withToday: true, withPlugin: false);
        $week['today']['items'][0]['priority'] = 3;
        $week['ahead']['items'][1]['priority'] = 4;
        $week['ahead']['items'][2]['priority'] = 2;

        $email = $this->notifier()->weeklyEmail($week, 'https://pm.example.test/week', 'Sam', 'Monday', '08:00 AM');
        $html = $email['html'];

        $this->assertStringContainsString('border-left: 3px solid #fdab3d;', $html, 'First up: Medium edge');
        $this->assertStringContainsString('<strong style="color: #8a5300;">Medium</strong> · Website', $html);
        $this->assertStringNotContainsString('>Low<', $html, 'Low is left out of the list');
        $this->assertStringNotContainsString('#75BB1B', $html);
        $this->assertStringContainsString('border-left: 3px solid #BB1B25;', $html, 'High gets an edge in the list');
        $this->assertStringContainsString('<strong style="color: #a50e0e;">High</strong> · Website', $html, 'and the word, so color is not the only sign');
        $this->assertStringContainsString('- Call <Ada> (High · Fri · Website): ', $email['text']);
    }

    public function test_tomorrow_gets_a_pill_in_this_week(): void
    {
        $week = $this->week(withPlugin: false);
        $week['ahead']['items'][1]['daysUntil'] = 1;

        $html = $this->notifier()->weeklyEmail($week, 'https://pm.example.test/week', 'Sam', 'Monday', '08:00 AM')['html'];

        $this->assertMatchesRegularExpression('/border-radius: 999px;[^>]*>Tomorrow<\/span>/', $html);
    }

    public function test_the_subject_starts_with_the_workspace_name(): void
    {
        // As the company settings form stores "Sam's Café & Co": htmlspecialchars(addslashes(...)).
        $this->settings['companysettings.sitename'] = htmlspecialchars(addslashes("Sam's Café & Co"));
        $user = ['id' => 7, 'notifications' => 1, 'username' => 'sam@example.test'];

        $this->notifier()->sendSummary($user, $this->summary(), $this->now());
        $this->notifier()->deliverWeekly($user, $this->week(), 1, '08:00');

        $this->assertSame("Sam's Café & Co · Coming up: 2 due today, 1 due tomorrow, 3 coming up", $this->emails[0]['subject'], 'stored escaped, sent plain');
        $this->assertSame("Sam's Café & Co · This week: 5 due, 3 planned", $this->emails[1]['subject']);
    }

    public function test_the_weekly_counts_line_falls_back_to_the_look_back_then_the_title(): void
    {
        $week = $this->week();
        $week['ahead'] = ['dueCount' => 0, 'endingCount' => 0, 'plannedCount' => 0] + $week['ahead'];
        $this->assertSame('6 finished last week', $this->notifier()->weeklyCountsLine($week));

        $week['lookBack'] = null;
        $this->assertSame('Your week', $this->notifier()->weeklyCountsLine($week));
    }
}
