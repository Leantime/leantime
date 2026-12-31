<?php

namespace Leantime\Domain\Plugins\Models;

/**
 * Why a plugin can't be installed or turned on: what happened, what to do, and the help page about it.
 *
 * The message is plain text. It can come from the marketplace, so it is always shown escaped.
 */
final class PluginProblem
{
    private const DOCS = 'https://docs.leantime.io';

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

    /** A problem with a key someone just typed => our own text. Any other refusal keeps the marketplace's text. */
    private const TYPED_KEY_PROBLEMS = [
        'license_key_missing' => 'text.plugin_install_key_missing',
        'license_key_unknown' => 'text.plugin_install_key_unknown',
        'not_in_bundle' => 'text.plugin_install_not_in_bundle',
        'plan_ended' => 'text.plugin_install_plan_ended',
        'no_activations_left' => 'text.plugin_install_no_activations_left',
    ];

    /**
     * @param  string  $problem  What kind of problem it is.
     * @param  string  $message  Plain text.
     * @param  string  $help  What the `problemHelp` filter is asked for: the name of the help page.
     * @param  string|null  $helpUrl  The marketplace's own help page for this answer. Shown in place of the
     *                                filter's link, never next to it.
     */
    private function __construct(
        public readonly string $problem,
        public readonly string $message,
        public readonly string $help = 'plugin-wont-enable',
        public readonly ?string $helpUrl = null,
    ) {}

    /**
     * @param  string  $problem  A text.plugin_problem_* string.
     * @param  int|string  ...$values  For the placeholders in its text.
     */
    public static function of(string $problem, int|string ...$values): self
    {
        return new self(
            $problem,
            sprintf(__('text.plugin_problem_'.$problem), ...$values),
            $problem === 'files_missing' ? 'plugin-files-missing' : 'plugin-wont-enable'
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
            ? self::of('too_many_users_limit', $userLimit, $userCount)
            : self::of($problem, ...($problem === 'too_many_users' ? [$userCount] : []));

        // Our own text has both numbers and names the buttons here, so it wins when it can say them.
        $written = $string('reason') !== '' && $error !== '' && $error !== $reason && ! ($problem === 'too_many_users' && $userLimit > 0);

        return new self(
            $problem,
            $written ? html_entity_decode(strip_tags($error), ENT_QUOTES) : $own->message,
            helpUrl: self::trustedUrl($string('help_url'))
        );
    }

    /**
     * The marketplace's answer that a key someone just typed can't be used here, or that it won't hand
     * out the plugin: like {@see fromMarketplace()}, without the words about a saved key.
     *
     * @param  array<string, mixed>  $answer
     * @param  int  $userCount  The active users this Leantime reported.
     */
    public static function fromTypedKey(array $answer, int $userCount): self
    {
        $problem = self::fromMarketplace($answer, $userCount);
        $own = self::TYPED_KEY_PROBLEMS[$problem->problem] ?? null;

        return $own === null ? $problem : new self($problem->problem, __($own), $problem->help, $problem->helpUrl);
    }

    /**
     * The marketplace didn't answer.
     */
    public static function unreachable(): self
    {
        return new self('unreachable', __('notification.marketplace_unreachable'), 'marketplace-unreachable');
    }

    /**
     * Installing it got no answer, and it isn't there.
     */
    public static function notInstalled(string $name): self
    {
        return new self('not_installed', sprintf(__('text.plugin_not_installed'), $name), '');
    }

    /**
     * A problem that already has its words, from an exception meant for the administrator.
     */
    public static function because(string $message): self
    {
        return $message === __('notification.marketplace_unreachable') ? self::unreachable() : new self('', $message, '');
    }

    /**
     * Whether another license key is what fixes it.
     */
    public static function needsKey(string $problem): bool
    {
        return in_array($problem, ['license_key_missing', 'license_key_unknown', 'not_in_bundle'], true);
    }

    /**
     * A link from the marketplace, only when it goes to Leantime's docs.
     */
    private static function trustedUrl(string $url): ?string
    {
        return str_starts_with($url, self::DOCS.'/') ? $url : null;
    }
}
