<?php

namespace Leantime\Domain\Notifications\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Http\TrustedAppUrl;
use Leantime\Core\Language;
use Leantime\Core\Mailer;
use Leantime\Core\Support\UserLocale;
use Leantime\Core\Support\UserLocales;
use Leantime\Domain\Projects\Repositories\Projects as ProjectRepository;
use Leantime\Domain\Setting\Repositories\Setting;

/**
 * Writes the email digest for one person: the subject, greeting, HTML and plain-text body, and
 * footer. Sending, timing and deciding what is new or already seen stay with the queue
 * ({@see \Leantime\Domain\Queue\Workers\EmailWorker}).
 *
 * New items are grouped by what they are about: a task's changes sit together under its name and
 * project, one short line each ("Marcel moved this to Done") with the time in the reader's
 * timezone, language and time format, a comment quoted under its line, and one button into
 * Leantime. Repeated lines from one save show once. Rows queued with a summary (see
 * Queue::queueMessageToUsers()) are grouped; older rows and producers without one show their
 * own subject and message.
 */
class EmailDigest
{
    public function __construct(
        private readonly Setting $settingsRepo,
        private Language $language,
        private readonly UserLocales $locales,
        private readonly ?ProjectRepository $projects = null,
        private readonly ?TrustedAppUrl $trustedAppUrl = null,
    ) {}

    /**
     * Forgets the project names and company colour looked up so far. Call once per queue run, so
     * a renamed project or changed colour shows in the next run.
     */
    public function reset(): void
    {
        $this->projectNames = [];
        $this->brandColor = null;
    }

    /**
     * The digest for one person.
     *
     * @param  array<string, array<string, mixed>>  $new  Queued rows they haven't seen, by msghash.
     * @param  array<string, array<string, mixed>>  $seen  Queued rows they already read in Leantime.
     * @param  array<string, mixed>  $user  Their user row (id, firstname).
     * @param  string  $lastSentAt  When their previous digest went out (UTC), '' if never.
     * @return array{subject: string, headline: string, footer: ?string, html: string, text: string}
     */
    public function compose(array $new, array $seen, array $user, string $lastSentAt = ''): array
    {
        $reader = $this->locales->forUser((int) ($user['id'] ?? 0));

        return [
            'subject' => count($new) === 1
                ? (string) current($new)['subject']
                : $this->language->__('email_notifications.latest_updates_subject'),
            'headline' => $this->greeting($user),
            'footer' => $this->footerHtml(),
            'html' => $this->html($new, $seen, $reader, $lastSentAt),
            'text' => $this->text($new, $seen, $user, $reader, $lastSentAt),
        ];
    }

    /**
     * The digest body: a headline and what it covers, what's new grouped by item, then, when there
     * are any, the seen items as one line each, and one button into Leantime.
     *
     * @param  array<string, array<string, mixed>>  $new
     * @param  array<string, array<string, mixed>>  $seen
     */
    private function html(array $new, array $seen, UserLocale $reader, string $lastSentAt): string
    {
        $now = CarbonImmutable::now($reader->timezone);

        $outputHTML = '<h1 style="margin: 0 0 4px; font-size: 22px; line-height: 1.3; font-weight: 700; color: '.self::TEXT.';">'
            .$this->e($this->language->__('email_notifications.digest_title')).'</h1>';
        $outputHTML .= '<p style="margin: 0 0 16px; font-size: 15px; line-height: 1.5; color: '.self::MUTED.';">'
            .$this->e($this->sinceLine($lastSentAt, $reader, $now)).'</p>';

        if ($seen !== []) {
            $outputHTML .= '<h2 style="margin: 12px 0 3px 0; font-size: 15px; color: '.self::TEXT.';">'.$this->e($this->language->__('email_notifications.digest_new_heading')).'</h2>';
        }

        foreach ($this->groups($new) as $group) {
            $outputHTML .= $this->formatGroup($group, $reader, $now);
        }

        if ($seen !== []) {
            $outputHTML .= '<h2 style="margin: 18px 0 0 0; font-size: 15px; color: '.self::MUTED.';">'.$this->e($this->language->__('email_notifications.digest_seen_heading')).'</h2>';
            $outputHTML .= '<p style="margin: 0 0 3px 0; color: '.self::MUTED.'; font-size: 14px;">'.$this->e($this->language->__('email_notifications.digest_seen_hint')).'</p>';
            foreach ($seen as $chunk) {
                // One quiet line: when, and what it was about. Plain text; the body, with its
                // link, stays out.
                $what = $chunk['summary'] !== null ? $chunk['summary']['title'].' · '.$chunk['summary']['line'] : strip_tags((string) $chunk['subject']);
                $outputHTML .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-top: 1px solid '.self::RULE.';"><tr>'
                    .'<td style="padding: 6px 0; color: '.self::MUTED.'; font-size: 14px;">'.$this->e($what).'</td>'
                    .'<td style="padding: 6px 0 6px 12px; color: '.self::MUTED.'; font-size: 14px; white-space: nowrap; text-align: right;">'.$this->e($this->when((string) $chunk['thedate'], $reader, $now)).'</td>'
                    .'</tr></table>';
            }
        }

        $openUrl = $this->openUrl();
        if ($openUrl !== '') {
            $color = $this->e($this->accentColor());
            $outputHTML .= '<table role="presentation" cellpadding="0" cellspacing="0" style="margin-top: 24px;"><tr><td bgcolor="'.$color.'" style="border-radius: 8px; background: '.$color.';">'
                .'<a href="'.$this->e($openUrl).'" style="display: inline-block; padding: 13px 22px; font-size: 16px; line-height: 20px; font-weight: 600; color: #ffffff; text-decoration: none; border-radius: 8px;">'
                .$this->e($this->language->__('email_notifications.digest_open_leantime')).'</a>'
                .'</td></tr></table>';
        }

        return $outputHTML;
    }

    /**
     * The plain-text part: the same content and grouping as the HTML, without the initials.
     *
     * @param  array<string, array<string, mixed>>  $new
     * @param  array<string, array<string, mixed>>  $seen
     * @param  array<string, mixed>  $user
     */
    private function text(array $new, array $seen, array $user, UserLocale $reader, string $lastSentAt): string
    {
        $now = CarbonImmutable::now($reader->timezone);

        $lines = [
            $this->greetingText($user),
            '',
            $this->language->__('email_notifications.digest_title'),
            $this->sinceLine($lastSentAt, $reader, $now),
        ];

        foreach ($this->groups($new) as $group) {
            $lines[] = '';
            $first = $group['rows'][0];
            if ($first['summary'] === null) {
                $lines[] = strip_tags((string) $first['subject']).' · '.$this->when((string) $first['thedate'], $reader, $now);
                $lines[] = $this->plainText((string) $first['message']);

                continue;
            }

            $project = $this->projectName((int) $first['projectId']);
            if ($project !== '') {
                $lines[] = mb_strtoupper($project);
            }
            $newest = $group['rows'][count($group['rows']) - 1];
            $lines[] = $newest['summary']['title'];
            $url = $this->groupUrl($group);
            if ($url !== '') {
                $lines[] = $url;
            }
            foreach ($this->events($group['rows']) as $event) {
                $lines[] = '- '.$event['line'].' · '.$this->when($event['thedate'], $reader, $now);
                if ($event['detail'] !== '') {
                    $lines[] = '  '.$event['detail'];
                }
                if ($event['quote'] !== '') {
                    $lines[] = '  "'.$event['quote'].'"';
                }
            }
        }

        if ($seen !== []) {
            $lines[] = '';
            $lines[] = $this->language->__('email_notifications.digest_seen_heading');
            foreach ($seen as $chunk) {
                $what = $chunk['summary'] !== null ? $chunk['summary']['title'].' · '.$chunk['summary']['line'] : strip_tags((string) $chunk['subject']);
                $lines[] = '- '.$what.' · '.$this->when((string) $chunk['thedate'], $reader, $now);
            }
        }

        $openUrl = $this->openUrl();
        if ($openUrl !== '') {
            $lines[] = '';
            $lines[] = $this->language->__('email_notifications.digest_open_leantime').': '.$openUrl;
        }
        $settingsUrl = $this->settingsUrl();
        if ($settingsUrl !== '') {
            $lines[] = '';
            $lines[] = sprintf($this->language->__('email_notifications.digest_footer_text'), $settingsUrl);
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * An email's HTML message as plain text, keeping where its links go: "Click here
     * (https://…)", since the plain-text part has no other way to open the item.
     */
    private function plainText(string $html): string
    {
        $withTargets = preg_replace_callback(
            '/<a\s[^>]*href\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)<\/a>/is',
            static function (array $m): string {
                $text = trim(strip_tags($m[3]));
                $url = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');

                return $text !== '' && $text !== $url ? $text.' ('.$url.')' : $url;
            },
            $html
        ) ?? $html;

        return trim(html_entity_decode(strip_tags($withTargets), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** "Hi Gloria," with the person's first name, else the standard greeting. Escaped HTML. */
    private function greeting(array $user): string
    {
        return $this->e($this->greetingText($user));
    }

    /** @param  array<string, mixed>  $user */
    private function greetingText(array $user): string
    {
        $first = trim(strip_tags((string) ($user['firstname'] ?? '')));

        return $first !== ''
            ? sprintf($this->language->__('email_notifications.digest_greeting'), $first)
            : trim($this->language->__('email_notifications.hi'));
    }

    /** Under the email: when it comes, and where to change it. Null when no link can be built. */
    private function footerHtml(): ?string
    {
        $settingsUrl = $this->settingsUrl();

        return $settingsUrl === '' ? null : sprintf($this->language->__('email_notifications.digest_footer'), $this->e($settingsUrl));
    }

    /** "What changed since your last email (Saturday 9:00 PM)." or, without one, the general intro. */
    private function sinceLine(string $lastSentAt, UserLocale $reader, CarbonImmutable $now): string
    {
        $when = $lastSentAt !== '' ? $this->when($lastSentAt, $reader, $now) : '';

        return $when !== ''
            ? sprintf($this->language->__('email_notifications.digest_since'), $when)
            : $this->language->__('email_notifications.digest_intro');
    }

    /**
     * Two copies of one line closer together than this came from the same save (one save can
     * raise the same notification twice); further apart, they are separate changes.
     */
    private const SAME_SAVE_SECONDS = 120;

    /**
     * A comment and a change by the same person this close together read as one event: "Marcel
     * commented and moved this to Done".
     */
    private const MERGE_SECONDS = 300;

    /** Text colours. Each is at least 4.5:1 on white and on the light grey of a quoted comment. */
    private const TEXT = '#1f2328';

    private const MUTED = '#4b5563';

    private const RULE = '#e3e6ea';

    /** Links and the button fall back to this when the company colour is too light to read. */
    private const ACCENT_FALLBACK = '#00607d';

    /**
     * Project names looked up during one handleQueue() run, by project id.
     *
     * @var array<int, string>
     */
    private array $projectNames = [];

    /** The company colour, looked up once per handleQueue() run. */
    private ?string $brandColor = null;

    /**
     * New rows grouped by the item they are about, newest change first; within an item, oldest
     * first, a line repeated by the same save shown once. The same line again later is a new
     * change (Done, In Progress, then Done again) and stays. Rows without a summary stay on
     * their own.
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return array<int, array{rows: array<int, array<string, mixed>>, latest: string}>
     */
    private function groups(array $rows): array
    {
        $groups = [];
        foreach ($rows as $hash => $row) {
            $key = $row['summary'] !== null ? 'g:'.$row['projectId'].':'.$row['summary']['group'] : 'r:'.$hash;
            $groups[$key]['rows'][] = $row;
            $groups[$key]['latest'] = max($groups[$key]['latest'] ?? '', (string) $row['thedate']);
        }

        foreach ($groups as &$group) {
            usort($group['rows'], fn (array $a, array $b): int => strcmp((string) $a['thedate'], (string) $b['thedate']));
            $lastKept = null;
            $group['rows'] = array_values(array_filter($group['rows'], function (array $row) use (&$lastKept): bool {
                if ($row['summary'] === null) {
                    return true;
                }
                // The title is part of it: an update and a rename in the same two minutes read the
                // same line but carry different names, and the newest name heads the item.
                // So is who did it: two people with the same first name can write the same words.
                $fingerprint = $row['summary']['actorId']."\n".$row['summary']['title']."\n".$row['summary']['line']."\n".$row['summary']['quote']."\n".$row['summary']['detail'];
                $at = $this->utc((string) $row['thedate'])?->getTimestamp() ?? 0;
                if ($lastKept !== null && $lastKept['fingerprint'] === $fingerprint && abs($at - $lastKept['at']) <= self::SAME_SAVE_SECONDS) {
                    return false;
                }
                $lastKept = ['fingerprint' => $fingerprint, 'at' => $at];

                return true;
            }));
        }
        unset($group);

        uasort($groups, fn (array $a, array $b): int => strcmp($b['latest'], $a['latest']));

        return array_values($groups);
    }

    /**
     * One item: its project, its name as a link, and a line per change (who in bold, what, when),
     * with a change's details and a quoted comment under its line. A comment and a change by the
     * same person moments apart are one line. A row without a summary shows its subject and
     * message as before.
     *
     * @param  array{rows: array<int, array<string, mixed>>, latest: string}  $group
     */
    private function formatGroup(array $group, UserLocale $reader, CarbonImmutable $now): string
    {
        $first = $group['rows'][0];
        $html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-top: 1px solid '.self::RULE.';"><tr><td style="padding: 20px 0 14px;">';

        if ($first['summary'] === null) {
            $html .= '<div style="font-size: 16px; font-weight: 600; line-height: 1.4; color: '.self::TEXT.';">'.$this->e(strip_tags((string) $first['subject']))
                .' <span style="font-size: 15px; font-weight: 400; color: '.self::MUTED.';">&middot; '.$this->e($this->when((string) $first['thedate'], $reader, $now)).'</span></div>';
            $html .= '<div style="margin-top: 6px; font-size: 15px; line-height: 1.5; color: '.self::TEXT.';">'.$first['message'].'</div>';

            return $html.'</td></tr></table>';
        }

        $project = $this->projectName((int) $first['projectId']);
        if ($project !== '') {
            $html .= '<div style="font-size: 13px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: '.self::MUTED.';">'.$this->e($project).'</div>';
        }

        // The item's name as of its newest change (it may have been renamed), as the link to it;
        // the lines below stay oldest first.
        $newest = $group['rows'][count($group['rows']) - 1];
        $title = $this->e($newest['summary']['title']);
        $url = $this->groupUrl($group);
        $titleStyle = 'font-size: 18px; font-weight: 700; line-height: 1.35; overflow-wrap: anywhere; word-break: break-word;';
        $html .= '<div style="margin: 2px 0 10px;">'
            .($url !== ''
                ? '<a href="'.$this->e($url).'" style="'.$titleStyle.' color: '.$this->e($this->accentColor()).'; text-decoration: underline;">'.$title.'</a>'
                : '<span style="'.$titleStyle.' color: '.self::TEXT.';">'.$title.'</span>')
            .'</div>';

        $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">';
        foreach ($this->events($group['rows']) as $event) {
            $html .= '<tr>'
                // The initial is decoration: the name is in the line next to it.
                .'<td width="38" aria-hidden="true" style="width: 38px; padding: 6px 0; vertical-align: top;">'
                .'<div style="width: 28px; height: 28px; border-radius: 14px; background: #dbe7ee; color: '.self::TEXT.'; font-size: 13px; font-weight: 700; line-height: 28px; text-align: center;">'.$this->e($event['initial']).'</div>'
                .'</td>'
                .'<td style="padding: 9px 0 6px; vertical-align: top; overflow-wrap: anywhere; word-break: break-word;">'
                .'<div style="font-size: 15px; line-height: 1.45; color: '.self::TEXT.';">'.$this->eventLineHtml($event)
                .' <span style="color: '.self::MUTED.';">&middot; '.$this->e($this->when($event['thedate'], $reader, $now)).'</span></div>';
            if ($event['detail'] !== '') {
                $html .= '<div style="font-size: 15px; line-height: 1.5; color: '.self::MUTED.';">'.$this->e($event['detail']).'</div>';
            }
            if ($event['quote'] !== '') {
                $html .= '<div style="margin: 6px 0 2px; padding: 10px 12px; background: #f1f3f5; border-radius: 8px; font-size: 15px; line-height: 1.5; color: '.self::TEXT.'; overflow-wrap: anywhere; word-break: break-word;">'.$this->e($event['quote']).'</div>';
            }
            $html .= '</td></tr>';
        }
        $html .= '</table>';

        return $html.'</td></tr></table>';
    }

    /**
     * An item's rows as events, oldest first: a comment and a change by the same person within
     * {@see MERGE_SECONDS} of each other become one ("commented and moved this to Done"), with the
     * comment quoted under it.
     *
     * @param  array<int, array<string, mixed>>  $rows  Rows with a summary, oldest first.
     * @return array<int, array{actor: string, line: string, detail: string, quote: string, thedate: string, initial: string}>
     */
    private function events(array $rows): array
    {
        $events = [];
        $count = count($rows);
        for ($i = 0; $i < $count; $i++) {
            $row = $rows[$i];
            $next = $rows[$i + 1] ?? null;
            if ($next !== null && $this->joins($row, $next)) {
                $actor = $row['summary']['actor'];
                $events[] = $this->event(
                    $actor,
                    $actor.' '.sprintf(
                        $this->language->__('email_notifications.digest_and'),
                        $this->afterActor($row['summary']['line'], $actor),
                        $this->afterActor($next['summary']['line'], $actor)
                    ),
                    trim($row['summary']['detail'].' '.$next['summary']['detail']),
                    $row['summary']['quote'] !== '' ? $row['summary']['quote'] : $next['summary']['quote'],
                    (string) $next['thedate'],
                );
                $i++;

                continue;
            }

            $events[] = $this->event(
                $row['summary']['actor'],
                $row['summary']['line'],
                $row['summary']['detail'],
                $row['summary']['quote'],
                (string) $row['thedate'],
            );
        }

        return $events;
    }

    /** Whether two neighbouring rows are a comment and a change by the same person (by id), moments apart. */
    private function joins(array $a, array $b): bool
    {
        $actor = $a['summary']['actor'];
        // The same person by id, not just the same first name; rows without an id stay apart.
        if ($a['summary']['actorId'] <= 0 || $a['summary']['actorId'] !== $b['summary']['actorId']) {
            return false;
        }
        if ($actor === '' || $actor !== $b['summary']['actor']) {
            return false;
        }
        // Only when both lines start with the name, so joining them reads correctly.
        if (! str_starts_with($a['summary']['line'], $actor.' ') || ! str_starts_with($b['summary']['line'], $actor.' ')) {
            return false;
        }
        // Exactly one of the two is a comment.
        if ($a['summary']['comment'] === $b['summary']['comment']) {
            return false;
        }
        $at = $this->utc((string) $a['thedate'])?->getTimestamp();
        $bt = $this->utc((string) $b['thedate'])?->getTimestamp();

        return $at !== null && $bt !== null && abs($bt - $at) <= self::MERGE_SECONDS;
    }

    /** @return array{actor: string, line: string, detail: string, quote: string, thedate: string, initial: string} */
    private function event(string $actor, string $line, string $detail, string $quote, string $thedate): array
    {
        $source = $actor !== '' ? $actor : $line;

        return [
            'actor' => $actor,
            'line' => $line,
            'detail' => $detail,
            'quote' => $quote,
            'thedate' => $thedate,
            'initial' => mb_strtoupper(mb_substr(trim($source), 0, 1)),
        ];
    }

    /** The line with the person's name in bold when it starts with it. Escaped HTML. */
    private function eventLineHtml(array $event): string
    {
        $actor = $event['actor'];
        if ($actor !== '' && str_starts_with($event['line'], $actor.' ')) {
            return '<strong style="font-weight: 600;">'.$this->e($actor).'</strong>'.$this->e(substr($event['line'], strlen($actor)));
        }

        return $this->e($event['line']);
    }

    private function afterActor(string $line, string $actor): string
    {
        return trim(substr($line, strlen($actor)));
    }

    /** The newest link any of an item's rows carries; '' when none does. */
    private function groupUrl(array $group): string
    {
        $url = '';
        foreach ($group['rows'] as $row) {
            if ($row['summary'] !== null && $row['summary']['url'] !== '') {
                $url = $row['summary']['url'];
            }
        }

        return $url;
    }

    /**
     * The company colour for links and the button, unless white text on it (or it on white) would
     * be under 4.5:1; then a dark teal that passes.
     */
    private function accentColor(): string
    {
        $color = $this->brandColor();

        return self::contrastWithWhite($color) >= 4.5 ? $color : self::ACCENT_FALLBACK;
    }

    /** WCAG contrast ratio between a #rgb / #rrggbb colour and white. */
    private static function contrastWithWhite(string $hex): float
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }
        if (strlen($hex) < 6) {
            return 0.0;
        }
        $channel = static function (string $pair): float {
            $c = hexdec($pair) / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };
        $luminance = 0.2126 * $channel(substr($hex, 0, 2)) + 0.7152 * $channel(substr($hex, 2, 2)) + 0.0722 * $channel(substr($hex, 4, 2));

        return 1.05 / ($luminance + 0.05);
    }

    /** The app's home, for the one button; '' when no trusted URL is known. */
    private function openUrl(): string
    {
        $base = $this->appUrl();

        return $base === '' ? '' : Mailer::notificationEmailUrl($base.'/dashboard/home', 'latest_updates');
    }

    /** The person's notification settings; '' when no trusted URL is known. */
    private function settingsUrl(): string
    {
        $base = $this->appUrl();

        return $base === '' ? '' : Mailer::notificationEmailUrl($base.'/users/editOwn#notifications', 'latest_updates');
    }

    private function appUrl(): string
    {
        try {
            return rtrim(($this->trustedAppUrl ?? app(TrustedAppUrl::class))->forLinks(), '/');
        } catch (\Throwable) {
            return '';
        }
    }

    /** The company's primary colour, as the email around the digest uses it (Mailer). Once per run. */
    private function brandColor(): string
    {
        if ($this->brandColor !== null) {
            return $this->brandColor;
        }

        $color = $this->settingsRepo->getSetting('companysettings.primarycolor');

        return $this->brandColor = is_string($color) && preg_match('/^#[0-9a-fA-F]{3,8}$/', $color) === 1 ? $color : '#006c9e';
    }

    /**
     * A UTC database time as the reader would say it, in their timezone, language and time
     * format: "4:02 PM" today, "Yesterday 4:02 PM", "Saturday 9:00 PM" within the week, else
     * "Fri, Nov 14, 4:02 PM". '' when it isn't a time.
     */
    private function when(string $utc, UserLocale $reader, CarbonImmutable $now): string
    {
        if ($this->utc($utc) === null) {
            return '';
        }

        try {
            return dtHelper()->parseDbDateTime($utc)->formatFriendlyDateTimeForUser($reader, $now);
        } catch (\Throwable) {
            return '';
        }
    }

    /** Parses a UTC `Y-m-d H:i:s` database timestamp; null when it isn't one. */
    private function utc(string $dateTime): ?\DateTimeImmutable
    {
        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dateTime, new \DateTimeZone('UTC'));

        return $parsed === false ? null : $parsed;
    }

    private function projectName(int $projectId): string
    {
        if ($projectId <= 0) {
            return '';
        }

        // Once per project per run: a digest repeats the same few projects many times over.
        if (array_key_exists($projectId, $this->projectNames)) {
            return $this->projectNames[$projectId];
        }

        try {
            $project = ($this->projects ?? app(ProjectRepository::class))->getProject($projectId);
        } catch (\Throwable) {
            return '';
        }

        return $this->projectNames[$projectId] = is_array($project) ? trim(strip_tags((string) ($project['name'] ?? ''))) : '';
    }

    private function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
