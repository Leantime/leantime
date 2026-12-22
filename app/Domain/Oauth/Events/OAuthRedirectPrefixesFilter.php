<?php

namespace Leantime\Domain\Oauth\Events;

use Leantime\Core\Events\Concerns\InteractsWithFilters;
use Leantime\Core\Events\Contracts\LeantimeFilter;

/**
 * Extra redirect URL prefixes that OAuth clients may register, added by plugins. This lets a
 * plugin allow its own OAuth callback without the admin editing LEAN_OAUTH_REDIRECT_DOMAINS.
 *
 * The list starts empty. Each listener returns it with its own prefixes added; it can't remove
 * the built-in prefixes or those of other plugins:
 *
 *     EventDispatcher::add_filter_listener(OAuthRedirectPrefixesFilter::class,
 *         fn (array $prefixes) => [...$prefixes, 'https://callback.example.com/oauth/']);
 *
 * Prefixes follow the same rules as LEAN_OAUTH_REDIRECT_DOMAINS: https only, and a "/" is added
 * to the end before matching, so https://callback.example.com never matches
 * https://callback.example.com.other.test. Entries that aren't an https URL with a plain host
 * (no user info, query or fragment) are ignored and logged.
 */
final class OAuthRedirectPrefixesFilter implements LeantimeFilter
{
    use InteractsWithFilters;

    /**
     * @param  array<int, string>  $prefixes  Redirect URL prefixes, e.g. 'https://callback.example.com/oauth/'.
     */
    public function __construct(
        public array $prefixes = [],
    ) {}

    /**
     * The prefixes collected from listeners.
     */
    public function payload(): mixed
    {
        return $this->prefixes;
    }
}
