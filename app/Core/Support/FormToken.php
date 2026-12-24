<?php

namespace Leantime\Core\Support;

/**
 * The hidden code that account, user, API key and two-factor forms send back, so a save only
 * counts when it came from a form this session was given.
 *
 * One code per sign-in, kept as long as the session lives, the same way the session's CSRF token
 * works. Making a new one on every page load would break every form that is already open: in a
 * second tab, or when a link loads the page ahead of time.
 *
 * Templates print it from the session keys `formTokenName` and `formTokenValue`.
 */
class FormToken
{
    private const NAME_KEY = 'formTokenName';

    private const VALUE_KEY = 'formTokenValue';

    /**
     * Makes sure the session has a code. An existing one stays as it is, so older open forms
     * keep working.
     *
     * A session without one (signed in before this code existed) gets it from its own secret CSRF
     * token, not from chance: the session is saved after a page is drawn, so two pages loading at
     * the same moment would each make up a code, and only the last one would count.
     */
    public static function ensure(): void
    {
        if (self::read(self::NAME_KEY) !== '' && self::read(self::VALUE_KEY) !== '') {
            return;
        }

        $sessionToken = session()->token();
        if (! is_string($sessionToken) || $sessionToken === '') {
            self::renew();

            return;
        }

        session([
            self::NAME_KEY => self::derive($sessionToken, 'name'),
            self::VALUE_KEY => self::derive($sessionToken, 'value'),
        ]);
    }

    private static function derive(string $sessionToken, string $part): string
    {
        return substr(hash_hmac('sha256', 'form-token-'.$part, $sessionToken), 0, 32);
    }

    /**
     * Replaces the code. For the moments the session changes hands or gains rights (signing in,
     * passing the second factor): a code from before must not work after.
     */
    public static function renew(): void
    {
        session([
            self::NAME_KEY => bin2hex(random_bytes(16)),
            self::VALUE_KEY => bin2hex(random_bytes(16)),
        ]);
    }

    /**
     * Whether the submitted form carries this session's code. False when the session has none.
     *
     * @param  array<array-key, mixed>  $submitted  The posted fields.
     */
    public static function matches(array $submitted): bool
    {
        $name = self::read(self::NAME_KEY);
        $value = self::read(self::VALUE_KEY);
        $sent = $submitted[$name] ?? null;

        return $name !== ''
            && $value !== ''
            && is_string($sent)
            && hash_equals($value, $sent);
    }

    private static function read(string $key): string
    {
        $value = session($key);

        return is_string($value) ? $value : '';
    }
}
