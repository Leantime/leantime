<?php

namespace Unit\app\Core\Middleware;

use Leantime\Core\Auth\IdleTimeout;
use Leantime\Core\Auth\PasswordFingerprint;
use Leantime\Core\Configuration\Environment as EnvironmentCore;
use Leantime\Core\Http\ApiRequest;
use Leantime\Core\Http\HtmxRequest;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Middleware\AuthenticateSession;
use Leantime\Domain\Auth\Repositories\AccessTokenRepository;
use Leantime\Domain\Auth\Repositories\Auth as AuthRepository;
use Leantime\Domain\Auth\Services\Auth as AuthService;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Users\Repositories\Users as UserRepository;
use Symfony\Component\HttpFoundation\Response;

/**
 * Session lifecycle hardening:
 *  - deactivating or deleting a user logs out their open sessions on the next request (#4042);
 *  - a password change (reset, admin edit, own change elsewhere) logs out every other session,
 *    while the session that changed its own password stays signed in;
 *  - login regenerates the session id (no fixation) and logout destroys the session.
 */
final class AuthenticateSessionTest extends \Unit\TestCase
{
    use \Codeception\Test\Feature\Stub;

    private int $logoutCalls = 0;

    /** The stored company setting; false = never set. */
    private string|false $idleTimeoutSetting = false;

    protected function setUp(): void
    {
        parent::setUp();

        session()->flush();
        $this->logoutCalls = 0;

        app()->instance(AuthService::class, $this->make(AuthService::class, [
            'logout' => function (): void {
                $this->logoutCalls++;
            },
        ]));
    }

    /**
     * Middleware whose user lookup returns a row with the given password hash and account status
     * (false = the user no longer exists).
     */
    private function middlewareWithPasswordHash(string|false $passwordHash, int &$lookups = 0, string $status = 'a'): AuthenticateSession
    {
        $userRepo = $this->make(UserRepository::class, [
            'getUser' => function ($id) use ($passwordHash, &$lookups, $status): false|array {
                $lookups++;

                return $passwordHash === false ? false : ['id' => (int) $id, 'password' => $passwordHash, 'status' => $status];
            },
        ]);

        return new AuthenticateSession($userRepo, new IdleTimeout($this->make(SettingRepository::class, [
            'getSetting' => fn (): string|false => $this->idleTimeoutSetting,
        ])));
    }

    private function attachSession(IncomingRequest $request): IncomingRequest
    {
        $request->setLaravelSession(app('session')->driver());

        return $request;
    }

    private function runMiddleware(AuthenticateSession $middleware, IncomingRequest $request, bool &$reachedNext): Response
    {
        return $middleware->handle($request, function () use (&$reachedNext): Response {
            $reachedNext = true;

            return new Response('ok');
        });
    }

    public function test_session_with_current_password_passes(): void
    {
        session(['userdata' => ['id' => 7, 'pwfp' => PasswordFingerprint::of('$2y$hash-current')]]);

        $reached = false;
        $response = $this->runMiddleware($this->middlewareWithPasswordHash('$2y$hash-current'), $this->attachSession(IncomingRequest::create('/dashboard/home')), $reached);

        $this->assertTrue($reached);
        $this->assertSame('ok', $response->getContent());
        $this->assertSame(0, $this->logoutCalls);
    }

    public function test_session_is_logged_out_after_password_changed_elsewhere(): void
    {
        session(['userdata' => ['id' => 7, 'pwfp' => PasswordFingerprint::of('$2y$hash-old')]]);

        $reached = false;
        $response = $this->runMiddleware($this->middlewareWithPasswordHash('$2y$hash-new'), $this->attachSession(IncomingRequest::create('/dashboard/home')), $reached);

        $this->assertFalse($reached, 'the request must not reach the app');
        $this->assertSame(1, $this->logoutCalls);
        $this->assertTrue($response->isRedirect(BASE_URL.'/auth/login'));
    }

    public function test_htmx_request_gets_client_side_redirect(): void
    {
        session(['userdata' => ['id' => 7, 'pwfp' => PasswordFingerprint::of('$2y$hash-old')]]);

        $reached = false;
        $response = $this->runMiddleware($this->middlewareWithPasswordHash('$2y$hash-new'), $this->attachSession(HtmxRequest::create('/hx/tickets/foo')), $reached);

        $this->assertFalse($reached);
        $this->assertSame(BASE_URL.'/auth/login', $response->headers->get('HX-Redirect'));
    }

    public function test_deleted_user_is_logged_out(): void
    {
        session(['userdata' => ['id' => 7, 'pwfp' => PasswordFingerprint::of('$2y$x')]]);

        $reached = false;
        $this->runMiddleware($this->middlewareWithPasswordHash(false), $this->attachSession(IncomingRequest::create('/dashboard/home')), $reached);

        $this->assertFalse($reached);
        $this->assertSame(1, $this->logoutCalls);
    }

    public function test_active_user_with_uppercase_status_passes(): void
    {
        session(['userdata' => ['id' => 7, 'pwfp' => PasswordFingerprint::of('$2y$x')]]);

        $lookups = 0;
        $reached = false;
        $this->runMiddleware($this->middlewareWithPasswordHash('$2y$x', $lookups, 'A'), $this->attachSession(IncomingRequest::create('/dashboard/home')), $reached);

        $this->assertTrue($reached);
        $this->assertSame(0, $this->logoutCalls);
        $this->assertSame(1, $lookups, 'the status check reuses the one user lookup');
    }

    /**
     * #4042: deactivating a user must end their open sessions on the next request.
     */
    public function test_deactivated_user_is_logged_out_on_next_request(): void
    {
        foreach (['0', '', 'i'] as $inactiveStatus) {
            $this->logoutCalls = 0;
            session(['userdata' => ['id' => 7, 'pwfp' => PasswordFingerprint::of('$2y$x')]]);

            $reached = false;
            $response = $this->runMiddleware($this->middlewareWithPasswordHash('$2y$x', status: $inactiveStatus), $this->attachSession(IncomingRequest::create('/tickets/showTicket/5')), $reached);

            $this->assertFalse($reached, "status '$inactiveStatus' must not reach the app");
            $this->assertSame(1, $this->logoutCalls);
            $this->assertTrue($response->isRedirect(BASE_URL.'/auth/login'));
        }
    }

    public function test_deactivated_user_htmx_request_gets_client_side_redirect(): void
    {
        session(['userdata' => ['id' => 7, 'pwfp' => PasswordFingerprint::of('$2y$x')]]);

        $reached = false;
        $response = $this->runMiddleware($this->middlewareWithPasswordHash('$2y$x', status: '0'), $this->attachSession(HtmxRequest::create('/hx/comments/foo')), $reached);

        $this->assertFalse($reached);
        $this->assertSame(1, $this->logoutCalls);
        $this->assertSame(BASE_URL.'/auth/login', $response->headers->get('HX-Redirect'));
    }

    public function test_deactivated_user_session_api_call_gets_401(): void
    {
        session(['userdata' => ['id' => 7, 'pwfp' => PasswordFingerprint::of('$2y$x')]]);

        $reached = false;
        $response = $this->runMiddleware($this->middlewareWithPasswordHash('$2y$x', status: '0'), $this->attachSession(ApiRequest::create('/api/jsonrpc', 'POST')), $reached);

        $this->assertFalse($reached);
        $this->assertSame(1, $this->logoutCalls);
        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    public function test_legacy_session_without_fingerprint_must_sign_in_again(): void
    {
        session(['userdata' => ['id' => 7]]);

        $reached = false;
        $response = $this->runMiddleware($this->middlewareWithPasswordHash('$2y$hash-current'), $this->attachSession(IncomingRequest::create('/dashboard/home')), $reached);

        $this->assertFalse($reached, 'a session whose password state cannot be verified must not be trusted');
        $this->assertSame(1, $this->logoutCalls);
        $this->assertTrue($response->isRedirect(BASE_URL.'/auth/login'));
    }

    public function test_request_authenticated_by_validated_token_is_not_checked(): void
    {
        session(['userdata' => ['id' => 7]]);

        $request = ApiRequest::create('/api/jsonrpc', 'POST', [], [], [], ['HTTP_X_API_KEY' => 'lt_key_secret']);
        $request->attributes->set(AuthenticateSession::TOKEN_AUTHENTICATED, true);

        $lookups = 0;
        $reached = false;
        $this->runMiddleware($this->middlewareWithPasswordHash('$2y$x', $lookups), $this->attachSession($request), $reached);

        $this->assertTrue($reached);
        $this->assertSame(0, $lookups, 'API key / Bearer sessions carry no fingerprint and need no lookup');
    }

    public function test_bogus_api_key_header_does_not_exempt_a_session_without_fingerprint(): void
    {
        session(['userdata' => ['id' => 7]]);

        // Header present, but AuthCheck authenticated the request through the web session guard.
        $request = ApiRequest::create('/api/jsonrpc', 'POST', [], [], [], ['HTTP_X_API_KEY' => 'bogus']);
        $request->attributes->set(AuthenticateSession::TOKEN_AUTHENTICATED, false);

        $reached = false;
        $this->runMiddleware($this->middlewareWithPasswordHash('$2y$x'), $this->attachSession($request), $reached);

        $this->assertFalse($reached);
        $this->assertSame(1, $this->logoutCalls);
    }

    public function test_browser_jsonrpc_call_without_credential_is_checked_like_the_web_session(): void
    {
        session(['userdata' => ['id' => 7]]);

        $lookups = 0;
        $reached = false;
        $this->runMiddleware($this->middlewareWithPasswordHash('$2y$x', $lookups), $this->attachSession(ApiRequest::create('/api/jsonrpc', 'POST')), $reached);

        $this->assertSame(1, $lookups, 'a session-authenticated API call goes through the fingerprint check');
        $this->assertFalse($reached);
    }

    /**
     * Runs a request of a signed-in user whose last activity was the given number of minutes ago
     * (null = no activity time stored yet) and returns whether it reached the app.
     */
    private function requestAfterIdleMinutes(?int $minutes, IncomingRequest $request, ?Response &$response = null): bool
    {
        session()->flush();
        session(['userdata' => ['id' => 7, 'pwfp' => PasswordFingerprint::of('$2y$x')]]);
        if ($minutes !== null) {
            session([IdleTimeout::SESSION_KEY => time() - $minutes * 60]);
        }

        $reached = false;
        $response = $this->runMiddleware($this->middlewareWithPasswordHash('$2y$x'), $this->attachSession($request), $reached);

        return $reached;
    }

    private function pageLoad(): IncomingRequest
    {
        return IncomingRequest::create('/dashboard/home', server: ['HTTP_SEC_FETCH_MODE' => 'navigate', 'HTTP_SEC_FETCH_DEST' => 'document']);
    }

    public function test_an_idle_session_is_signed_out_even_when_a_page_is_opened(): void
    {
        $this->idleTimeoutSetting = '20';

        $this->assertFalse($this->requestAfterIdleMinutes(20, $this->pageLoad(), $response));
        $this->assertSame(1, $this->logoutCalls);
        $this->assertTrue($response->isRedirect(BASE_URL.'/auth/login?signedOut=idle'));

        $this->assertFalse($this->requestAfterIdleMinutes(20, HtmxRequest::create('/hx/tickets/foo'), $response));
        $this->assertSame(BASE_URL.'/auth/login?signedOut=idle', $response->headers->get('HX-Redirect'));

        $this->assertFalse($this->requestAfterIdleMinutes(20, ApiRequest::create('/api/jsonrpc', 'POST'), $response));
        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    public function test_opening_a_page_counts_as_activity(): void
    {
        $this->idleTimeoutSetting = '20';

        $this->assertTrue($this->requestAfterIdleMinutes(19, $this->pageLoad()));
        $this->assertGreaterThanOrEqual(time() - 5, session(IdleTimeout::SESSION_KEY));

        // Browsers send no Sec-Fetch headers on plain HTTP.
        $this->assertTrue($this->requestAfterIdleMinutes(19, IncomingRequest::create('/dashboard/home', server: ['HTTP_ACCEPT' => 'text/html,*/*'])));
        $this->assertGreaterThanOrEqual(time() - 5, session(IdleTimeout::SESSION_KEY));
    }

    public function test_background_requests_do_not_keep_an_idle_session_alive(): void
    {
        $this->idleTimeoutSetting = '20';

        $background = [
            'htmx widget' => HtmxRequest::create('/hx/widgets/foo', server: ['HTTP_HX_REQUEST' => 'true', 'HTTP_ACCEPT' => 'text/html']),
            'jQuery cron ping' => IncomingRequest::create('/cron/run', server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'text/html']),
            'fetch' => IncomingRequest::create('/api/i18n', server: ['HTTP_SEC_FETCH_MODE' => 'cors', 'HTTP_SEC_FETCH_DEST' => 'empty', 'HTTP_ACCEPT' => 'text/html']),
            'iframe' => IncomingRequest::create('/dashboard/home', server: ['HTTP_SEC_FETCH_MODE' => 'navigate', 'HTTP_SEC_FETCH_DEST' => 'iframe', 'HTTP_ACCEPT' => 'text/html']),
        ];

        foreach ($background as $name => $request) {
            $this->assertTrue($this->requestAfterIdleMinutes(19, $request), $name);
            $this->assertLessThanOrEqual(time() - 19 * 60, session(IdleTimeout::SESSION_KEY), $name);
        }
    }

    public function test_a_session_without_an_activity_time_starts_counting_now(): void
    {
        $this->idleTimeoutSetting = '20';

        $this->assertTrue($this->requestAfterIdleMinutes(null, HtmxRequest::create('/hx/widgets/foo')));
        $this->assertGreaterThanOrEqual(time() - 5, session(IdleTimeout::SESSION_KEY));
    }

    public function test_without_the_setting_nobody_is_signed_out_and_no_old_time_is_kept(): void
    {
        // Never set, off, and a value that isn't offered.
        foreach ([false, '0', '3'] as $setting) {
            $this->idleTimeoutSetting = $setting;

            $this->assertTrue($this->requestAfterIdleMinutes(5000, $this->pageLoad()));
            $this->assertFalse(session()->has(IdleTimeout::SESSION_KEY));
        }
        $this->assertSame(0, $this->logoutCalls);
    }

    public function test_a_validated_token_is_exempt_from_the_idle_timeout(): void
    {
        $this->idleTimeoutSetting = '20';
        session(['userdata' => ['id' => 7], IdleTimeout::SESSION_KEY => time() - 86400]);

        $request = ApiRequest::create('/api/jsonrpc', 'POST');
        $request->attributes->set(AuthenticateSession::TOKEN_AUTHENTICATED, true);

        $reached = false;
        $this->runMiddleware($this->middlewareWithPasswordHash('$2y$x'), $this->attachSession($request), $reached);

        $this->assertTrue($reached);
    }

    public function test_guest_request_is_not_checked(): void
    {
        $lookups = 0;
        $reached = false;
        $this->runMiddleware($this->middlewareWithPasswordHash('$2y$x', $lookups), $this->attachSession(IncomingRequest::create('/auth/login')), $reached);

        $this->assertTrue($reached);
        $this->assertSame(0, $lookups);
    }

    public function test_own_password_change_refreshes_only_the_session_users_fingerprint(): void
    {
        session(['userdata' => ['id' => 7, 'pwfp' => PasswordFingerprint::of('$2y$old')]]);

        // Another user's password changed: this session is untouched.
        PasswordFingerprint::refreshForSessionUser(8, '$2y$someone-else');
        $this->assertSame(PasswordFingerprint::of('$2y$old'), session(PasswordFingerprint::SESSION_KEY));

        // The session user changed their own password: this session follows the new hash.
        PasswordFingerprint::refreshForSessionUser(7, '$2y$new');
        $this->assertSame(PasswordFingerprint::of('$2y$new'), session(PasswordFingerprint::SESSION_KEY));

        $reached = false;
        $this->runMiddleware($this->middlewareWithPasswordHash('$2y$new'), $this->attachSession(IncomingRequest::create('/dashboard/home')), $reached);
        $this->assertTrue($reached, 'the session that changed the password stays signed in');
    }

    public function test_fingerprint_does_not_expose_the_hash(): void
    {
        $fingerprint = PasswordFingerprint::of('$2y$10$abcdefghijklmnopqrstuv');

        $this->assertStringNotContainsString('abcdefghijklmnop', $fingerprint);
        $this->assertSame(64, strlen($fingerprint));
    }

    private function makeAuthService(): AuthService
    {
        return new AuthService(
            $this->make(EnvironmentCore::class),
            app('session'),
            $this->make(LanguageCore::class),
            $this->make(SettingRepository::class),
            $this->make(AuthRepository::class, [
                'updateUserSession' => fn (): bool => true,
                'invalidateSession' => fn (): bool => true,
            ]),
            $this->make(UserRepository::class),
            $this->make(AccessTokenRepository::class),
        );
    }

    public function test_login_regenerates_session_id_and_pins_password(): void
    {
        session()->start();
        session(['preLogin' => 'kept', IdleTimeout::SESSION_KEY => 1]);
        $idBeforeLogin = session()->getId();

        $this->makeAuthService()->setUserSession([
            'id' => 5,
            'firstname' => 'Ada',
            'username' => 'ada@example.com',
            'role' => 20,
            'password' => '$2y$hash-ada',
        ]);

        $this->assertNotSame($idBeforeLogin, session()->getId(), 'a planted pre-login session id must not survive login');
        $this->assertSame(5, session('userdata.id'));
        $this->assertFalse(session()->has(IdleTimeout::SESSION_KEY), 'an old activity time must not end the new login');
        $this->assertSame(PasswordFingerprint::of('$2y$hash-ada'), session(PasswordFingerprint::SESSION_KEY));
    }

    public function test_second_factor_regenerates_session_id(): void
    {
        session()->start();
        session(['userdata' => ['id' => 5, 'twoFAVerified' => false]]);
        $idBefore = session()->getId();

        $this->makeAuthService()->set2FAVerified();

        $this->assertNotSame($idBefore, session()->getId());
        $this->assertTrue(session('userdata.twoFAVerified'));
    }

    public function test_logout_destroys_the_session(): void
    {
        session()->start();
        session(['userdata' => ['id' => 5], 'somePluginState' => 'secret']);
        $idBefore = session()->getId();
        $tokenBefore = session()->token();

        $this->makeAuthService()->logout();

        $this->assertNotSame($idBefore, session()->getId());
        $this->assertNotSame($tokenBefore, session()->token());
        $this->assertFalse(session()->has('userdata'));
        $this->assertFalse(session()->has('somePluginState'));
    }
}
