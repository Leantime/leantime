<?php

namespace Leantime\Domain\Plugins\Models;

/**
 * Why a plugin can't be turned on: what happened, what to do, and the docs page about it.
 *
 * The message is plain text. It can come from the marketplace, so it is always shown escaped.
 */
final class PluginProblem
{
    private const DOCS = 'https://docs.leantime.io';

    /** The docs section for each problem. A marketplace answer can bring its own ({@see trustedUrl()}). */
    private const HELP = [
        'too_many_users' => '/installation/plugin-licenses/#what-happens-when-we-have-more-users-than-the-license-allows',
        'license_key_missing' => '/installation/plugin-licenses/#where-do-i-find-my-license-key',
        'license_key_unknown' => '/installation/plugin-licenses/#where-do-i-find-my-license-key',
        'no_activations_left' => '/installation/plugin-licenses/#can-i-move-a-plugin-license-to-another-server',
        'not_in_bundle' => '/installation/buy-plugins/#i-bought-a-bundle-which-key-do-i-use',
        'plan_ended' => '/installation/buy-plugins/#do-i-have-to-pay-every-year',
        'order_not_complete' => '/installation/plugin-licenses/#where-can-i-get-help-with-a-plugin',
        'license_not_confirmed' => '/installation/plugin-licenses/#where-can-i-get-help-with-a-plugin',
        'needs_newer_leantime' => '/installation/plugin-licenses/#what-happens-to-plugins-when-i-update-leantime',
        'needs_newer_plugin' => '/installation/plugin-licenses/#what-happens-to-plugins-when-i-update-leantime',
        'files_missing' => '/installation/plugin-installation/#plugin-disappears-after-container-restart',
    ];

    /** The marketplace's reason for a refusal => the problem here. */
    private const MARKETPLACE_REASONS = [
        'invalid_user_count' => 'too_many_users',
        'too_many_users' => 'too_many_users',
        'missing required parameters' => 'license_key_missing',
        'missing_license_key' => 'license_key_missing',
        'invalid_license' => 'license_key_unknown',
        'invalid license key' => 'license_key_unknown',
        'license_key_not_found' => 'license_key_unknown',
        'remaining activations is equal to zero' => 'no_activations_left',
        'no_activations_left' => 'no_activations_left',
        'plugin_not_in_bundle' => 'not_in_bundle',
        'bundle_plan_inactive' => 'plan_ended',
        'the purchase matching this product is not complete' => 'order_not_complete',
    ];

    private function __construct(public readonly string $message, public readonly ?string $helpUrl) {}

    /**
     * @param  string  $problem  One of {@see HELP}.
     * @param  int|string  ...$values  For the placeholders in its text.
     */
    public static function of(string $problem, int|string ...$values): self
    {
        return new self(
            sprintf(__('text.plugin_problem_'.$problem), ...$values),
            isset(self::HELP[$problem]) ? self::DOCS.self::HELP[$problem] : null
        );
    }

    /**
     * The marketplace's answer that a plugin may not run here, in words for an administrator.
     *
     * An answer with a "reason" was written to be read: its text is used as it is. Otherwise "error"
     * holds a code or an internal text, which is looked up here and never shown.
     *
     * @param  array<string, mixed>  $answer
     * @param  int  $userCount  The active users this Leantime reported.
     */
    public static function fromMarketplace(array $answer, int $userCount): self
    {
        $string = fn (string $key): string => is_string($answer[$key] ?? null) ? trim($answer[$key]) : '';
        $error = $string('error');
        $reason = $string('reason') ?: $error;
        $problem = self::MARKETPLACE_REASONS[strtolower($reason)] ?? 'license_not_confirmed';
        $userLimit = (int) (is_numeric($answer['user_limit'] ?? null) ? $answer['user_limit'] : 0);

        $own = $problem === 'too_many_users' && $userLimit > 0
            ? new self(sprintf(__('text.plugin_problem_too_many_users_limit'), $userLimit, $userCount), self::DOCS.self::HELP[$problem])
            : self::of($problem, ...($problem === 'too_many_users' ? [$userCount] : []));

        // Our own text has both numbers and names the buttons here, so it wins when it can say them.
        $written = $string('reason') !== '' && $error !== '' && $error !== $reason && ! ($problem === 'too_many_users' && $userLimit > 0);

        return new self(
            $written ? html_entity_decode(strip_tags($error), ENT_QUOTES) : $own->message,
            self::trustedUrl($string('help_url')) ?? $own->helpUrl
        );
    }

    /**
     * A link from the marketplace, only when it goes to Leantime's docs.
     */
    private static function trustedUrl(string $url): ?string
    {
        return str_starts_with($url, self::DOCS.'/') ? $url : null;
    }
}
