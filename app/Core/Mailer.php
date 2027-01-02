<?php

namespace Leantime\Core;

use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Events\DispatchesEvents;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\Http\TrustedAppUrl;
use Leantime\Core\Support\NameSanitizer;
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Mail class - mails with php mail()
 *
 * @version 1.0
 *
 * @license GNU/AGPL-3.0, see license.txt
 */
class Mailer
{
    use DispatchesEvents;

    public string $cc;

    public string $bcc;

    public string $text = '';

    public string $subject;

    public string $context;

    private PHPMailer $mailAgent;

    /**
     * @var string
     */
    private mixed $emailDomain;

    private Language $language;

    private string $logo;

    private string $companyColor;

    private string $html;

    /**
     * Sender display name (brand) shown in the From header, from LEAN_EMAIL_FROM_NAME.
     */
    private string $fromBrandName = self::DEFAULT_FROM_NAME;

    /**
     * Sender display name used when LEAN_EMAIL_FROM_NAME is not configured.
     */
    public const DEFAULT_FROM_NAME = 'Leantime';

    private bool $hideWrapper = false;

    /**
     * Put this in the src of an <img> in HTML sent without the frame (setHtml($html, true)):
     * the mailer swaps it for the workspace logo, the same one the frame shows.
     */
    public const LOGO_SRC = '%%leantime-workspace-logo%%';

    /** The logo emails show when the workspace has none of its own: the current Leantime logo. */
    public const DEFAULT_LOGO = '/dist/images/logo_email.png';

    /**
     * Greeting above the content; null uses the standard "Hi," greeting.
     */
    private ?string $headline = null;

    /**
     * HTML under the message; null uses the standard "unsubscribe" line.
     */
    private ?string $footer = null;

    public bool $nl2br = true;

    /**
     * __construct - get configurations
     */
    public function __construct(Environment $config, Language $language)
    {
        if ($config->email != '') {
            $this->emailDomain = $config->email;
        } else {
            $this->emailDomain = 'no-reply@'.self::fallbackSenderHost((string) $config->appUrl);
        }

        $this->emailDomain = self::dispatch_filter('fromEmail', $this->emailDomain, $this);

        $this->fromBrandName = self::resolveFromBrandName((string) ($config->emailFromName ?? ''));

        // PHPMailer
        $this->mailAgent = new PHPMailer(false);

        $this->mailAgent->CharSet = 'UTF-8';                    // Ensure UTF-8 is used for emails
        // Use SMTP or php mail().
        if (filter_var($config->useSMTP, FILTER_VALIDATE_BOOLEAN) === true) {
            if ($config->debug) {
                $this->mailAgent->SMTPDebug = 4;                // ensure all aspects (connection, TLS, SMTP, etc) are covered
                $this->mailAgent->Debugoutput = function ($str, $level): void {

                    Log::debug($level.' '.$str);
                };
            } else {
                $this->mailAgent->SMTPDebug = 0;
            }

            $this->mailAgent->Timeout = 20;

            $this->mailAgent->isSMTP();                                      // Set mailer to use SMTP
            $this->mailAgent->Host = $config->smtpHosts;          // Specify main and backup SMTP servers

            if (isset($config->smtpAuth)) {
                $this->mailAgent->SMTPAuth = filter_var($config->smtpAuth, FILTER_VALIDATE_BOOLEAN);             // Enable SMTP user/password authentication
            } else {
                $this->mailAgent->SMTPAuth = true;
            }

            $this->mailAgent->Username = $config->smtpUsername;                 // SMTP username
            $this->mailAgent->Password = $config->smtpPassword;                           // SMTP password
            $this->mailAgent->SMTPAutoTLS = $config->smtpAutoTLS ?? true;                 // Enable TLS encryption automatically if a server supports it
            $this->mailAgent->SMTPSecure = $config->smtpSecure;                            // Enable TLS encryption, `ssl` also accepted
            $this->mailAgent->Port = (int) $config->smtpPort;                                    // TCP port to connect to
            if (isset($config->smtpSSLNoverify) && filter_var($config->smtpSSLNoverify, FILTER_VALIDATE_BOOLEAN) === true) {     // If enabled, don't verify certifcates: accept self-signed or expired certs.
                $this->mailAgent->SMTPOptions = [
                    'ssl' => [
                        'verify_peer' => false,
                        'verify_peer_name' => false,
                        'allow_self_signed' => true,
                    ],
                ];
            }
        } else {
            $this->mailAgent->isMail();
        }

        $this->logo = ! session()->has('companysettings.logoPath') ? self::DEFAULT_LOGO : session('companysettings.logoPath');
        $this->companyColor = ! session()->has('companysettings.primarycolor') ? '#006c9e' : session('companysettings.primarycolor');

        $this->language = $language;
    }

    /**
     * fallbackSenderHost - host for the no-reply sender when LEAN_EMAIL_RETURN is not configured.
     *
     * Uses the configured application URL. Only when that is missing too does it fall back to the
     * request host, and then only if it is a syntactically valid hostname — the raw Host header is
     * client controlled and must not be copied into mail headers as is.
     *
     * @param  string  $appUrl  the configured LEAN_APP_URL (may be empty)
     */
    public static function fallbackSenderHost(string $appUrl): string
    {
        $configuredHost = $appUrl !== '' ? parse_url($appUrl, PHP_URL_HOST) : null;

        if (is_string($configuredHost) && $configuredHost !== '') {
            return strtolower($configuredHost);
        }

        $requestHost = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));

        if ($requestHost !== '' && filter_var($requestHost, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false) {
            return $requestHost;
        }

        return 'localhost';
    }

    /**
     * resolveFromBrandName - the brand part of the From display name.
     *
     * Admins can set it via LEAN_EMAIL_FROM_NAME; when unset (or empty after sanitizing) the
     * historical "Leantime" default is kept.
     *
     * @param  string  $configuredName  the configured LEAN_EMAIL_FROM_NAME (may be empty)
     */
    public static function resolveFromBrandName(string $configuredName): string
    {
        $brandName = NameSanitizer::clean($configuredName);

        if ($brandName === '') {
            return self::DEFAULT_FROM_NAME;
        }

        return $brandName;
    }

    /**
     * buildFromDisplayName - the full From display name for an outgoing email.
     *
     * Callers pass a fixed label (e.g. a project name or "Leantime"). A label equal to the
     * brand (or the legacy "Leantime" default) collapses to just the brand; anything else
     * is shown as "Label (Brand)". The label is sanitized because the From display name must
     * never carry user-controlled content (invite-spam abuse used attacker firstnames here).
     *
     * @param  mixed  $callerLabel  the from label passed to sendMail()
     * @param  string  $brandName  the resolved brand name, see resolveFromBrandName()
     */
    public static function buildFromDisplayName(mixed $callerLabel, string $brandName): string
    {
        $label = NameSanitizer::clean($callerLabel);

        $labelIsJustTheBrand = $label === ''
            || strcasecmp($label, $brandName) === 0
            || strcasecmp($label, self::DEFAULT_FROM_NAME) === 0;

        if ($labelIsJustTheBrand) {
            return $brandName;
        }

        return $label.' ('.$brandName.')';
    }

    /**
     * Turns an email's HTML into readable plain text for the plain-text part of the message.
     *
     * Links keep their address, so a reader of the plain-text part can still follow them:
     * a link whose text differs from its address becomes "text: address".
     *
     * @param  string  $html  The HTML to convert.
     * @return string The plain text.
     */
    public static function htmlToText(string $html): string
    {
        // Parts that are never read: head, styles, scripts and comments (Outlook's
        // conditional tables live in comments).
        $html = preg_replace('/<(head|style|script)\b[^>]*>.*?<\/\1>|<!--.*?-->/is', '', $html) ?? $html;

        // A link becomes its words and address. The result is escaped again, because the
        // whole text is stripped and decoded once more below: decoding it twice would turn
        // a label's "&lt;token&gt;" into a tag that strip_tags drops, or change an address.
        $reEscape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
        $text = preg_replace_callback(
            '/<a\s[^>]*href\s*=\s*([\'"])(.*?)\1[^>]*>(.*?)<\/a>/is',
            static function (array $match) use ($reEscape): string {
                $href = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $label = trim(html_entity_decode(strip_tags($match[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $address = str_starts_with(strtolower($href), 'mailto:') ? substr($href, 7) : $href;

                if ($label === '' || $label === $address || $label === $href) {
                    return $reEscape($address);
                }

                return $reEscape($label.': '.$address);
            },
            $html
        ) ?? $html;

        $text = preg_replace('/<br\b[^<>]*>?/i', "\n", $text) ?? $text;
        $text = preg_replace('/<\/(p|div|tr|li|h[1-6]|table)>/i', "\n", $text) ?? $text;
        // Cells side by side stay apart ("Due  Friday", not "DueFriday"); spaces at a line's
        // end are trimmed below.
        $text = preg_replace('/<\/t[dh]>/i', '  ', $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Unicode mode, so a line break never matches a byte inside a character (0x85 is part
        // of "ą" or "т" in UTF-8). Text that isn't valid UTF-8 splits on plain line breaks.
        $parts = preg_split('/\R/u', $text);
        if ($parts === false) {
            $parts = preg_split('/\r\n|\n|\r/', $text) ?: [$text];
        }
        $lines = array_map(trim(...), $parts);
        $text = preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)) ?? '';

        return trim($text);
    }

    /**
     * Pass an app URL that goes into a notification email through the `notificationEmailUrl`
     * filter (full name: leantime.core.mailer.notificationEmailUrl), so plugins can rewrite email
     * links — e.g. append campaign parameters. Listeners receive the URL and ['type' => $type];
     * without listeners (or on an empty result) the URL is returned unchanged.
     *
     * @param  string  $url  The app URL put into the email.
     * @param  string  $type  The notification type/module (tickets, comments, mention, ...).
     * @return string The URL to put into the email.
     */
    public static function notificationEmailUrl(string $url, string $type): string
    {
        $filteredUrl = EventDispatcher::dispatch_filter('notificationEmailUrl', $url, ['type' => $type], 'leantime.core.mailer');

        return is_string($filteredUrl) && $filteredUrl !== '' ? $filteredUrl : $url;
    }

    /**
     * setContext - sets the context for the mailing
     * (used for filters & events)
     */
    public function setContext($context): void
    {
        $this->context = $context;
    }

    /**
     * setText - sets the mailtext
     */
    public function setText($text): void
    {
        $this->text = $text;
    }

    /**
     * The email's HTML in a wrapper that says which language it is in, so screen readers read it
     * with the right voice and mail apps offer translation only when it's needed. A wrapper and not
     * <html lang>: most mail apps drop the html tag. A code that isn't one (a language file
     * without it) leaves the HTML as it is.
     */
    public static function withLanguage(string $html, string $code): string
    {
        return preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})*$/i', $code) === 1
            ? '<div lang="'.$code.'">'.$html.'</div>'
            : $html;
    }

    /**
     * setHTML - set Mail html (no function yet)
     */
    public function setHtml($html, bool $hideWrapper = false): void
    {
        $this->hideWrapper = $hideWrapper;
        $this->html = $html;
    }

    /**
     * Replaces the standard "Hi," greeting with this HTML (escape any user data first).
     */
    public function setHeadline(?string $headline): void
    {
        $this->headline = $headline;
    }

    /**
     * Replaces the standard "unsubscribe" line under the message with this HTML, for emails
     * that explain their own settings (escape any user data first).
     */
    public function setFooter(?string $footer): void
    {
        $this->footer = $footer;
    }

    /**
     * setSubject - set mail subject
     */
    public function setSubject($subject): void
    {
        $this->subject = $subject;
    }

    /**
     * dispatchMailerEvent - dispatches a mailer event
     */
    private function dispatchMailerEvent(string $hookname, $payload, array $additional_params = []): void
    {
        $this->dispatchMailerHook('event', $hookname, $payload, $additional_params);
    }

    /**
     * dispatchMailerFilter - dispatches a mailer filter
     */
    private function dispatchMailerFilter(string $hookname, $payload, array $additional_params = []): mixed
    {
        return $this->dispatchMailerHook('filter', $hookname, $payload, $additional_params);
    }

    /**
     * dispatchMailerHook - dispatches a mailer hook
     *
     * @throws BindingResolutionException
     */
    private function dispatchMailerHook(string $type, $hookname, $payload, array $additional_params = []): mixed
    {
        if ($type !== 'filter' && $type !== 'event') {
            return false;
        }

        $hooks = [$hookname];

        if (! empty($this->context)) {
            $hooks[] = "$hookname.{$this->context}";
        }

        $filteredValue = null;
        foreach ($hooks as $hook) {
            if ($type === 'filter') {
                $filteredValue = self::dispatch_filter($hook, $payload, $additional_params);
            } elseif ($type === 'event') {
                self::dispatch_event($hook, $payload);
            }
        }

        if ($type === 'filter') {
            return $filteredValue;
        }

        return null;
    }

    /**
     * sendMail - send the mail with mail()
     *
     * Send failures (bad SMTP credentials, unreachable host…) are logged, not thrown, so
     * one bad recipient doesn't stop the others. The return value says whether EVERY recipient
     * was sent, so callers can stop reporting success for mail that never left (#1795).
     *
     * @return bool True when every recipient was sent successfully.
     *
     * @throws Exception
     */
    public function sendMail(array $to, $from): bool
    {
        $allSent = true;

        $this->dispatchMailerEvent('beforeSendMail', []);

        $to = $this->dispatchMailerFilter('sendMailTo', $to, []);
        $from = $this->dispatchMailerFilter('sendMailFrom', $from, []);

        $this->mailAgent->isHTML(true); // Set email format to HTML

        $fromDisplay = self::buildFromDisplayName($from, $this->fromBrandName);

        $this->mailAgent->setFrom($this->emailDomain, $fromDisplay);

        $this->mailAgent->Subject = $this->subject;

        // The app's own logos (the white SVG and the old blue PNG) mean no logo of the workspace's own.
        if (str_contains($this->logo, 'images/logo.svg') || str_contains($this->logo, 'images/logo_blue.png')) {
            $this->logo = self::DEFAULT_LOGO;
        }

        $logoParts = parse_url($this->logo);

        if (isset($logoParts['scheme'])) {
            // Logo is URL
            $inlineLogoContent = $this->logo;
        } else {
            if (file_exists(ROOT.''.$this->logo) && $this->logo !== '' && is_file(ROOT.''.$this->logo)) {
                // Logo comes from local file system
                $this->mailAgent->addEmbeddedImage(ROOT.''.$this->logo, 'companylogo');
            } else {
                $this->mailAgent->addEmbeddedImage(ROOT.self::DEFAULT_LOGO, 'companylogo');
            }

            $inlineLogoContent = 'cid:companylogo';
        }

        // Emails leave the request, so the profile link uses the trusted app URL when one is known.
        $profileUrl = self::notificationEmailUrl(
            app()->make(TrustedAppUrl::class)->forLinks().'/users/editOwn/',
            (string) ($this->context ?? 'email')
        );

        $headline = $this->headline ?? $this->language->__('email_notifications.hi');
        $footer = $this->footer ?? sprintf($this->language->__('email_notifications.unsubscribe'), $profileUrl);

        $mailBody = $this->hideWrapper ? str_replace(self::LOGO_SRC, htmlspecialchars((string) $inlineLogoContent, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $this->html) : app('blade.compiler')::render(
            $this->dispatchMailerFilter('bodyTemplate', '<table role="presentation" width="100%" style="width:100%; background:#fefefe; padding:15px 8px; ">
                <tr>
                    <td align="center" valign="top">
                        <!--[if mso]><table role="presentation" width="600" align="center" cellpadding="0" cellspacing="0"><tr><td><![endif]-->
                        <table role="presentation" width="100%" style="width:100%; max-width:600px; background-color:#ffffff; border:1px solid #ccc; border-radius:5px;">
                            <tr>
                                <td style="padding:20px 10px; text-align:center;">
                                   <img alt="Logo" src="{!! $inlineLogoContent !!}" width="150" style="width:150px;">
                                </td>
                            </tr>
                            <tr>
                                <td style=\'padding:10px; font-family:"Lato","Helvetica Neue",helvetica,sans-serif; color:#666; font-size:16px; line-height:1.7; overflow-wrap:anywhere; word-break:break-word;\'>
                                    {!! $headline !!}
                                    <br/>
                                    {!! $content !!}
                                    <br/><br/>
                                </td>
                            </tr>
                        </table>
                        <!--[if mso]></td></tr></table><![endif]-->
                    </td>
                </tr>
                <tr>
                    <td align="center" style=\'padding:10px; font-family:"Lato","Helvetica Neue",helvetica,sans-serif; color:#666; font-size:14px; line-height:1.7; overflow-wrap:anywhere; word-break:break-word;\'>
                        {!! $unsub_link !!}
                    </td>
                </tr>
            </table>'),
            $this->dispatchMailerFilter(
                'mailBodyParams',
                [
                    'inlineLogoContent' => $inlineLogoContent,
                    'headline' => $headline,
                    'content' => $this->nl2br ? nl2br($this->html) : $this->html,
                    'unsub_link' => $footer,
                ]
            )
        );

        $mailBody = $this->dispatchMailerFilter(
            'bodyContent',
            $mailBody,
            [
                [
                    'companyColor' => $this->companyColor,
                    'logoUrl' => $inlineLogoContent,
                    'languageHiText' => $headline,
                    'emailContentsHtml' => nl2br($this->html),
                    'unsubLink' => $footer,
                ],
            ]
        );

        $this->mailAgent->Body = self::withLanguage($mailBody, (string) $this->language->__('language.code'));

        // A plain-text part next to the HTML one. Strict mail filters score HTML-only mail as
        // spam, so when the caller set no text, it is built from the HTML actually sent (with or
        // without the frame, after the body filters), so both parts say the same thing.
        $plainText = trim($this->text) !== ''
            ? $this->text
            : self::htmlToText($mailBody);

        $altBody = $this->dispatchMailerFilter(
            'altBody',
            $plainText,
            []
        );

        $this->mailAgent->AltBody = $altBody;

        if (is_array($to)) {
            $to = array_unique($to);

            foreach ($to as $recip) {
                try {
                    $this->mailAgent->addAddress($recip);

                    // PHPMailer runs with exceptions off, so most SMTP failures return false
                    // instead of throwing.
                    if (! $this->mailAgent->send()) {
                        $allSent = false;
                        Log::error($this->mailAgent->ErrorInfo);
                    }
                } catch (Exception $e) {
                    $allSent = false;
                    Log::error($this->mailAgent->ErrorInfo);
                    Log::error($e);
                }

                $this->mailAgent->clearAllRecipients();
            }
        }

        $this->dispatchMailerEvent('afterSendMail', $to);

        return $allSent;
    }
}
