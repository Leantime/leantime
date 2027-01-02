<?php

namespace Leantime\Domain\Auth\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\HasApiTokens;
use Leantime\Core\Auth\AccountStatus;
use Leantime\Core\Auth\IdleTimeout;
use Leantime\Core\Auth\PasswordFingerprint;
use Leantime\Core\Configuration\Environment as EnvironmentCore;
use Leantime\Core\Controller\Frontcontroller as FrontcontrollerCore;
use Leantime\Core\Events\DispatchesEvents;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\Http\TrustedAppUrl;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Mailer as MailerCore;
use Leantime\Core\Support\FormToken;
use Leantime\Core\UI\Theme;
use Leantime\Domain\Auth\Events\LoginSucceeded;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Domain\Auth\Repositories\AccessTokenRepository;
use Leantime\Domain\Auth\Repositories\Auth as AuthRepository;
use Leantime\Domain\Ldap\Services\Ldap;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Users\Events\UserCreated;
use Leantime\Domain\Users\Repositories\Users as UserRepository;
use Ramsey\Uuid\Uuid;

class Auth implements Authenticatable
{
    use DispatchesEvents, HasApiTokens, \Illuminate\Auth\Authenticatable;

    private ?SessionManager $session = null;

    /**
     * @var string userrole (admin, client, employee)
     */
    public string $role = '';

    public array $settings = [];

    /**
     * @var int time for cookie
     */
    public mixed $cookieTime;

    public string $error = '';

    public string $success = '';

    public string|bool $resetInProgress = false;

    /**
     * How often can a user reset a password before it has to be changed
     */
    public int $pwResetLimit = 5;

    private EnvironmentCore $config;

    public LanguageCore $language;

    public SettingRepository $settingsRepo;

    public AuthRepository $authRepo;

    public UserRepository $userRepo;

    /**
     * Session key of the URL to return to after sign-in ({@see self::rememberIntendedUrl()}).
     */
    public const INTENDED_URL_SESSION_KEY = 'auth.intendedUrl';

    private AccessTokenRepository $tokenRepo;

    /**
     * __construct - getInstance of session and get sessionId and refers to login if post is set
     *
     * @throws BindingResolutionException
     */
    public function __construct(
        EnvironmentCore $config,
        ?SessionManager $session,
        LanguageCore $language,
        SettingRepository $settingsRepo,
        AuthRepository $authRepo,
        UserRepository $userRepo,
        AccessTokenRepository $tokenRepo
    ) {
        $this->config = $config;
        $this->session = $session;
        $this->language = $language;
        $this->settingsRepo = $settingsRepo;
        $this->authRepo = $authRepo;
        $this->userRepo = $userRepo;
        $this->tokenRepo = $tokenRepo;

        $this->cookieTime = $this->config->sessionExpiration;
    }

    /**
     * @return string|bool returns role as string or false on failure
     *
     * @throws BindingResolutionException
     */
    public static function getRoleToCheck(bool $forceGlobalRoleCheck): string|bool
    {
        if (session()->exists('userdata') === false) {
            return false;
        }

        if ($forceGlobalRoleCheck) {
            $roleToCheck = session('userdata.role');
            // If projectRole is not defined or if it is set to inherited
        } elseif (! session()->exists('userdata.projectRole') || session('userdata.projectRole') == 'inherited' || session('userdata.projectRole') == '') {
            $roleToCheck = session('userdata.role');
            // Do not overwrite admin or owner roles
        } elseif (Roles::isAtLeast(session('userdata.role'), Roles::$manager)) {
            $roleToCheck = session('userdata.role');
            // In all other cases check the project role
        } else {
            $roleToCheck = session('userdata.projectRole');
        }

        // Ensure the role is a valid role. An unresolvable role here makes the permission engine
        // deny EVERYTHING (every #[RequiresPermission] check fails) — so log it loudly with
        // context. This exact breadcrumb ("invalid role detected: 50") is what surfaced the 3.9.x
        // Bearer regression where a session stored the raw role int instead of its name string.
        if (in_array($roleToCheck, Roles::getRoles()) === false) {

            Log::warning('Invalid role in session — authorization will deny everything. Resolved role: '.var_export($roleToCheck, true).' (user '.(session('userdata.id') ?? 'guest').'). Expected one of: '.implode(', ', Roles::getRoles()));

            return false;
        }

        return $roleToCheck;
    }

    /**
     * login - Validate POST-data with DB
     *
     *
     *
     * @throws BindingResolutionException
     */
    public function login(string $username, string $password): bool
    {
        self::dispatch_event('beforeLoginCheck', ['username' => $username, 'password' => $password]);

        // different identity providers can live here
        // they all need to
        // // A: ensure the user is in leantime (with a valid role) and if not create the user
        // // B: set the session variables
        // // C: update users from the identity provider,
        // Try Ldap
        if ($this->config->useLdap === true && extension_loaded('ldap')) {
            $ldap = app()->make(Ldap::class);

            if ($ldap->connect() && $ldap->bind($username, $password)) {
                // Update username to include domain
                $usernameWDomain = $ldap->getEmail($username);
                // Get the user whatever their status: an account an admin deactivated must be
                // refused, not mistaken for a new one (creating it again hits the unique username).
                $user = $this->userRepo->getUserByEmail($usernameWDomain, '');

                if ($user !== false && ! AccountStatus::isActive($user)) {
                    Log::info('Ldap login refused: the Leantime account is not active');
                    $this->logFailedLogin($username);

                    return false;
                }

                $ldapUser = $ldap->getSingleUser($username);

                if ($ldapUser === false) {
                    return false;
                }

                // If user does not exist create user
                if (! $user) {
                    $userArray = [
                        'firstname' => $ldapUser['firstname'],
                        'lastname' => $ldapUser['lastname'],
                        'phone' => $ldapUser['phone'],
                        'user' => $ldapUser['user'],
                        'role' => $ldapUser['role'],
                        'department' => $ldapUser['department'],
                        'jobTitle' => $ldapUser['jobTitle'],
                        'jobLevel' => $ldapUser['jobLevel'],
                        'password' => '',
                        'clientId' => '',
                        'source' => 'ldap',
                        'status' => 'a',
                    ];

                    $userId = $this->userRepo->addUser($userArray);

                    if ($userId !== false) {
                        UserCreated::dispatch(userId: (int) $userId, role: (int) $userArray['role'], source: 'ldap');

                        $user = $this->userRepo->getUserByEmail($usernameWDomain);
                    } else {

                        Log::error('Ldap user creation failed.');

                        return false;
                    }

                    // @TODO: create a better login response. This will return that the username or password was not correct
                } else {
                    $user['firstname'] = $ldapUser['firstname'];
                    $user['lastname'] = $ldapUser['lastname'];
                    $user['phone'] = $ldapUser['phone'];
                    $user['user'] = $user['username'];
                    $user['department'] = $ldapUser['department'];
                    $user['jobTitle'] = $ldapUser['jobTitle'];
                    $user['jobLevel'] = $ldapUser['jobLevel'];

                    $this->userRepo->editUser($user, $user['id']);
                }

                if ($user !== false) {
                    $this->setUserSession($user, true);
                    $this->learnTrustedAppUrl($user);
                    $this->dispatchLoginSucceeded($user, 'ldap');

                    return true;
                } else {

                    Log::info('Could not retrieve user by email');

                    return false;
                }
            }

            // Don't return false, to allow the standard login provider to check the db for contractors or clients not
            // in ldap
        } elseif ($this->config->useLdap === true && ! extension_loaded('ldap')) {
            Log::error("Can't use ldap. Extension not installed");
        }

        // TODO: Single Sign On?
        // Standard login
        // Check if the user is in our db
        // Check even if ldap is turned on to allow contractors and clients to have an account
        $user = $this->authRepo->getUserByLogin($username, $password);

        if ($user !== false) {
            $this->setUserSession($user);
            $this->learnTrustedAppUrl($user);
            $this->dispatchLoginSucceeded($user, 'password');

            self::dispatch_event('afterLoginCheck', ['username' => $username, 'password' => $password, 'authService' => app()->make(self::class)]);

            return true;
        } else {
            $this->logFailedLogin($username);
            self::dispatch_event('afterLoginCheck', ['username' => $username, 'password' => $password, 'authService' => app()->make(self::class)]);

            return false;
        }
    }

    /**
     * dispatchLoginSucceeded - reports a completed sign-in as {@see LoginSucceeded}.
     *
     * Accounts that still owe their two-factor code have not finished signing in,
     * so for them the method is parked in the session and the event fires from
     * {@see self::set2FAVerified()} once the second factor passed. Otherwise it fires right away
     * (and any method parked by an abandoned 2FA sign-in is dropped).
     *
     * @internal Not exposed over JSON-RPC; called by the interactive login flows only.
     *
     * @param  array  $user  the zp_user row that just signed in
     * @param  string  $method  how the user authenticated ('password', 'ldap', 'oidc', 'token', ...)
     */
    public function dispatchLoginSucceeded(array $user, string $method): void
    {
        if ($this->awaitsSecondFactor($user)) {
            session(['auth.pendingLoginMethod' => $method]);

            return;
        }

        session()->forget('auth.pendingLoginMethod');

        LoginSucceeded::dispatch(userId: (int) $user['id'], method: $method);
    }

    /**
     * learnTrustedAppUrl - records the URL of this sign-in as the trusted app URL for email links
     * when the user is an owner/admin and no URL is known yet (see {@see TrustedAppUrl}).
     *
     * Accounts that still owe their two-factor code are skipped here: their sign-in is not complete
     * until the second factor is verified, so the URL is learned then instead
     * ({@see self::learnTrustedAppUrlAfter2FA()}). A password alone never teaches the URL.
     *
     * Never interrupts the login: a failure is logged and ignored.
     *
     * @internal Not exposed over JSON-RPC; called by the interactive login flows only.
     *
     * @param  array  $user  the zp_user row that just signed in
     */
    public function learnTrustedAppUrl(array $user): void
    {
        if ($this->awaitsSecondFactor($user)) {
            return;
        }

        $this->recordTrustedAppUrl($user['role'] ?? null);
    }

    /**
     * Whether the sign-in {@see self::setUserSession()} just started still needs the two-factor code.
     *
     * @param  array  $user  the zp_user row that just signed in
     */
    private function awaitsSecondFactor(array $user): bool
    {
        return ! empty($user['twoFAEnabled']) && ! session('userdata.twoFAVerified');
    }

    /**
     * learnTrustedAppUrlAfter2FA - records the trusted app URL once the current session has
     * passed its second factor (same rules as {@see self::learnTrustedAppUrl()}).
     *
     * @internal Not exposed over JSON-RPC; called by the 2FA verification flow only.
     */
    public function learnTrustedAppUrlAfter2FA(): void
    {
        if (! session('userdata.twoFAVerified')) {
            return;
        }

        $this->recordTrustedAppUrl(session('userdata.role'));
    }

    /**
     * Hands the role and current request to {@see TrustedAppUrl::learnFromAdminLogin()}; never throws.
     *
     * @param  mixed  $role  the signed-in user's role (numeric key or role name)
     */
    private function recordTrustedAppUrl(mixed $role): void
    {
        try {
            app()->make(TrustedAppUrl::class)->learnFromAdminLogin($role, request());
        } catch (\Throwable $e) {
            Log::warning('Could not record the application URL at login: '.$e->getMessage());
        }
    }

    /**
     * Create a new personal access token
     */
    public function createToken(string $name, array $abilities = ['*']): array
    {
        if (! $this->loggedIn()) {
            throw new \Exception('User must be authenticated to create token');
        }

        return $this->tokenRepo->createToken($this->getUserId(), $name, $abilities);
    }

    /**
     * setUserSession - establishes the web session for an authenticated user.
     *
     * When the session does not already belong to this user (a fresh login) the session id is
     * regenerated first, so an id planted before authentication can never be carried into the
     * authenticated session. The same happens when a session that was still waiting for the
     * two-factor code is completed by single sign-on. The session is also pinned to the user's current password hash
     * (see {@see PasswordFingerprint}) so a later password change logs it out.
     *
     * @param  mixed  $user  the zp_user row
     * @param  bool  $isExternalAuth  true when the account is managed outside Leantime (its profile fields are
     *                                read-only). Says nothing about the second factor: LDAP is external and
     *                                still a password.
     * @param  bool  $secondFactorSatisfied  true when this session doesn't have to enter Leantime's two-factor
     *                                       code: a single sign-on provider (OIDC, SAML, Google ...) signed the
     *                                       user in, or the session had already passed. Never for a password or LDAP.
     * @return false|void
     *
     * @throws BindingResolutionException
     */
    public function setUserSession(mixed $user, bool $isExternalAuth = false, bool $secondFactorSatisfied = false)
    {
        if (! $user || ! is_array($user)) {
            return false;
        }

        $isNewLogin = (int) session('userdata.id') !== (int) $user['id'];
        $completesSecondFactor = $secondFactorSatisfied && ! session('userdata.twoFAVerified');
        if ($isNewLogin || $completesSecondFactor) {
            session()->regenerate(true);
            FormToken::renew();
        }

        // Web-login session. Unless the caller says the second factor is satisfied, twoFAVerified is
        // false and the AuthCheck gate asks for the code. Built via the shared factory (role NAME
        // string + consistent fields), with the web-only globalUserId added on top.
        $currentUser = UserSessionBuilder::build($user, isExternalAuth: $isExternalAuth, twoFAVerified: $secondFactorSatisfied);
        $currentUser['globalUserId'] = Uuid::uuid5(Uuid::NAMESPACE_DNS, strtolower($user['username']));

        $currentUser = self::dispatch_filter('user_session_vars', $currentUser);

        // Set after the filter so plugins can't drop it. The row may come from a stripped source
        // without the hash; fall back to the repository so the fingerprint is always real.
        $passwordHash = array_key_exists('password', $user)
            ? $user['password']
            : ($this->userRepo->getUser((int) $user['id'], false)['password'] ?? '');
        $currentUser['pwfp'] = PasswordFingerprint::of($passwordHash);

        session(['userdata' => $currentUser]);
        // A new login starts with a fresh idle time.
        session()->forget(IdleTimeout::SESSION_KEY);
        session(['usersettings' => $currentUser['settings']]);

        // The login page itself ran the Localization middleware without a user and cached that,
        // so drop the flag: the next request then loads this user's timezone, language and date/time
        // formats. Without it the session kept the server defaults, and calendars ran in the browser's
        // zone while the server read dates in the default one.
        session()->forget('localization.cached');

        $this->updateUserSessionDB($currentUser['id'], session()->getId());

        // Clear user theme cache on login
        Theme::clearCache();
    }

    /**
     * Goes on as another account without signing in again: for the full import, after which the same person
     * has another id. Everything else of the old session is dropped. Whoever got past the second factor stays past it.
     *
     * Deliberately not @api: it signs in without a password. Only for an account that belongs to whoever is signed in.
     *
     * @param  int  $userId  The id the signed-in person has now.
     * @return bool False when there is no such account; then nobody is signed in anymore.
     */
    public function continueAs(int $userId): bool
    {
        [$isExternal, $secondFactor] = [(bool) session('userdata.isExternalAuth'), (bool) session('userdata.twoFAVerified')];
        $this->logout();
        $user = $this->userRepo->getUser($userId, false);
        if (! is_array($user) || ! AccountStatus::isActive($user)) {
            return false;
        }
        $this->setUserSession($user, $isExternal, $secondFactor);

        return true;
    }

    public function updateUserSessionDB(int $userId, string $sessionID): bool
    {
        return $this->authRepo->updateUserSession($userId, $sessionID, (string) time());
    }

    /**
     * logged_in - Check if logged in and Update sessions
     */
    public function loggedIn(): bool
    {
        // Check if we actually have a php session available
        if (session()->exists('userdata')) {
            return true;
            // If the session doesn't have any session data we are out of sync. Start again
        } else {
            return false;
        }
    }

    /**
     * Checks if a user is logged in.
     *
     * @return bool Returns true if the user is logged in, false otherwise.
     */
    public static function isLoggedIn(): bool
    {

        // Check if we actually have a php session available
        if (session()->exists('userdata')) {
            return true;
        } else {
            return false;
        }
    }

    /**
     * logout - destroy sessions and cookies
     *
     *
     * @throws BindingResolutionException
     */
    public function logout(): void
    {

        $this->authRepo->invalidateSession($this->session->getId());

        $sessionsToDestroy = self::dispatch_filter('sessions_vars_to_destroy', [
            'userdata',
            'template',
            'subdomainData',
            'currentProject',
            'currentSprint',
            'projectsettings',
            'currentSubscriptions',
            'lastTicketView',
            'lastFilteredTicketTableView',
        ]);

        foreach ($sessionsToDestroy as $key) {
            session()->forget($key);
        }

        // Drop the whole session and issue a new id + CSRF token so nothing from the
        // authenticated session (including its id) survives the logout.
        session()->invalidate();
        session()->regenerateToken();

        self::dispatch_event('afterSessionDestroy', ['authService' => app()->make(self::class)]);

    }

    /**
     * validateResetLink - validates that the password reset link belongs to a user account in the database
     *
     * Only a hash of the reset token is stored, so the token from the link is hashed
     * before it is looked up.
     *
     * @param  string  $token  the reset token from the password reset link
     */
    public function validateResetLink(string $token): bool
    {
        if ($token === '') {
            return false;
        }

        return $this->authRepo->validateResetLink($this->hashResetToken($token));
    }

    /**
     * hashResetToken - one-way hash of a password reset token as it is stored in the database.
     *
     * The token itself is only ever sent to the user by email; a database read therefore
     * never yields a usable reset link.
     *
     * @param  string  $token  the plain reset token
     * @return string the sha256 hex digest stored in zp_user.pwReset
     */
    private function hashResetToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * getUserByInviteLink - gets the user by invite link
     *
     * @param  string  $hash  invite link hash
     */
    public function getUserByInviteLink(string $hash): bool|array
    {
        return $this->authRepo->getUserByInviteLink($hash);
    }

    /**
     * getPendingInviteToken - the invite token of an account whose owner chose a password in the
     * first onboarding step but left before the last one, so the account is still pending.
     *
     * Such an account can't sign in (only active accounts can), and before this the login page
     * answered "Username or password incorrect!" although both were right. The token is handed
     * out only when the password matches the one the person chose, so it never reveals more than
     * the account owner already knows.
     *
     * @internal Not exposed over JSON-RPC; only the login flow resumes an onboarding.
     *
     * @param  string  $username  the email address entered on the login page
     * @param  string  $password  the password entered on the login page
     * @return string|null the token for /auth/userInvite/{token}, or null when there is no such account
     */
    public function getPendingInviteToken(string $username, string $password): ?string
    {
        if ($username === '' || $password === '') {
            return null;
        }

        $user = $this->userRepo->getUserByEmail($username, 'i');

        if ($user === false || empty($user['password']) || empty($user['pwReset'])) {
            return null;
        }

        if (! password_verify($password, (string) $user['password'])) {
            return null;
        }

        return (string) $user['pwReset'];
    }

    /**
     * sendResetLinkAfterResponse - emails a password reset link once the page has been answered.
     *
     * Reaching a mail server can take many seconds. A failure is logged; the person gets the same
     * answer either way.
     *
     * @param  string  $username  The email address someone entered.
     *
     * @internal Not exposed over JSON-RPC.
     */
    public function sendResetLinkAfterResponse(string $username): void
    {
        EventDispatcher::add_event_listener(
            'leantime.core.http.httpkernel.terminate.request_terminated',
            function () use ($username): void {
                ignore_user_abort(true);

                try {
                    $this->generateLinkAndSendEmail($username);
                } catch (\Throwable $e) {
                    Log::error($e);
                }
            }
        );
    }

    /**
     * generateLinkAndSendEmail - generates a password reset link and emails it to the user
     *
     * The link is built from the trusted application URL ({@see TrustedAppUrl}), never from the
     * request host. When no trusted URL is known no email is sent and a warning is logged.
     *
     * @param  string  $username  the account's email address
     * @return bool returns true on success, false on failure
     *
     * @throws BindingResolutionException
     */
    public function generateLinkAndSendEmail(string $username): bool
    {

        // The emailed link carries the reset token, so it must point at a URL we trust. Without
        // one, the only other source is the request's Host header, which the (unauthenticated)
        // caller controls. The caller sees the same response either way.
        $trustedAppUrl = app()->make(TrustedAppUrl::class)->get();
        if ($trustedAppUrl === null) {
            Log::warning('Password reset email not sent: the application URL is unknown. Set LEAN_APP_URL to your public URL (e.g. https://pm.example.com), or sign in once as an administrator on that URL.');

            return false;
        }

        $userFromDB = $this->userRepo->getUserByEmail($username);

        if ($userFromDB !== false && count($userFromDB) > 0) {
            if ($userFromDB['pwResetCount'] < $this->pwResetLimit) {
                // As it is spelled on the account.
                $address = (string) $userFromDB['username'];

                // 256 bits from the CSPRNG. Only the hash is persisted; the plain token
                // exists solely in the emailed link.
                $resetToken = bin2hex(random_bytes(32));

                $result = $this->authRepo->setPWResetLink((int) $userFromDB['id'], $this->hashResetToken($resetToken));

                if ($result) {
                    // Don't queue, send right away
                    $mailer = app()->make(MailerCore::class);
                    $mailer->setContext('password_reset');
                    $mailer->setSubject($this->language->__('email_notifications.password_reset_subject'));
                    $actual_link = $trustedAppUrl.'/auth/resetPw/'.$resetToken;
                    // The builder escapes every value it puts into the HTML, and the email carries
                    // its own plain-text part (strict mail filters score HTML-only mail as spam).
                    $email = (new PasswordResetEmail($this->language))->build($actual_link, $address, $this->workspaceName());
                    // Its own layout, not the notification frame (no unsubscribe line: it isn't a
                    // notification setting). The footer line says why it came.
                    $mailer->setHtml($email['html'], true);
                    $mailer->setText($email['text']);
                    $to = [$address];
                    // The same sender as every other Leantime email: "Leantime System" read as
                    // "Leantime System (Leantime)".
                    $mailer->sendMail($to, 'Leantime');

                    return true;
                }
            } elseif ($this->config->debug) {

                Log::warning('PW reset failed: maximum request count has been reached for user '.$userFromDB['id']);
            }
        }

        return false;
    }

    /**
     * The workspace name as stored, for the reset email to name it. A read failure only means
     * the email names the address instead; it never stops the reset.
     */
    private function workspaceName(): mixed
    {
        try {
            return $this->settingsRepo->getSetting('companysettings.sitename');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * changePw - sets a new password for the account the reset token belongs to.
     *
     * @param  string  $password  the new plain password
     * @param  string  $token  the reset token from the password reset link
     * @return bool true when a matching, unexpired reset request was found and updated
     */
    public function changePw(string $password, string $token): bool
    {
        if ($token === '') {
            return false;
        }

        return $this->authRepo->changePW($password, $this->hashResetToken($token));
    }

    /**
     * checkPasswordStrength - validates that a password meets the minimum strength requirements.
     *
     * Password must be at least 8 characters and include an upper case letter,
     * a lower case letter, a number and a special character.
     *
     * @param  string  $password  the password to validate
     * @return bool returns true if the password is strong enough, false otherwise
     */
    public function checkPasswordStrength(string $password): bool
    {
        $uppercase = preg_match('@[A-Z]@', $password);
        $lowercase = preg_match('@[a-z]@', $password);
        $number = preg_match('@[0-9]@', $password);
        $specialChars = preg_match('@[^\w]@', $password);

        if (! $uppercase || ! $lowercase || ! $number || ! $specialChars || strlen($password) < 8) {
            return false;
        }

        return true;
    }

    /**
     * resetPassword - validates and applies a password reset for a given reset link.
     *
     * Performs the password match check, strength check and persists the new
     * password. Returns a status string the caller can map to a notification:
     * 'success', 'mismatch', 'weak' or 'error'.
     *
     * @param  string  $password  the new password
     * @param  string  $passwordConfirm  the password confirmation
     * @param  string  $hash  the password reset link hash
     * @return string one of 'success', 'mismatch', 'weak', 'error'
     *
     * @api
     */
    public function resetPassword(string $password, string $passwordConfirm, string $hash): string
    {
        if (strlen($password) === 0 || $password !== $passwordConfirm) {
            return 'mismatch';
        }

        if (! $this->checkPasswordStrength($password)) {
            return 'weak';
        }

        if ($this->changePw($password, $hash)) {
            return 'success';
        }

        return 'error';
    }

    /**
     * Remember where to send the user once they have signed in. Used for OAuth authorize requests,
     * whose full query string has to survive the login, 2FA and SSO round trips (?redirect= can't
     * carry it through SSO). Only same-instance URLs are accepted.
     */
    public function rememberIntendedUrl(string $url): void
    {
        if (! $this->isOwnUrl($url)) {
            return;
        }

        session([self::INTENDED_URL_SESSION_KEY => $url]);
    }

    /**
     * Where to send a user who just finished signing in: a remembered intended URL wins (once),
     * otherwise the requested redirect, made safe by {@see self::resolveSafeRedirect()}.
     *
     * Call it only where sign-in is complete. Login hands over to 2FA first when 2FA is on, and the
     * intended URL must still be there when 2FA finishes.
     */
    public function postLoginRedirect(?string $requestedRedirect): string
    {
        $intendedUrl = session()->pull(self::INTENDED_URL_SESSION_KEY);

        if (is_string($intendedUrl) && $this->isOwnUrl($intendedUrl)) {
            return $intendedUrl;
        }

        return $this->resolveSafeRedirect($requestedRedirect);
    }

    /**
     * Whether a URL points into this Leantime instance (same base URL, real path boundary).
     */
    private function isOwnUrl(string $url): bool
    {
        $base = rtrim(BASE_URL, '/');

        return $base !== '' && str_starts_with($url, $base.'/') && ! preg_match('/[\x00-\x1F\x7F]/', $url);
    }

    /**
     * resolveSafeRedirect - resolves a user supplied redirect target into a safe,
     * application-internal absolute URL, guarding against open redirects.
     *
     * @param  string|null  $redirect  the raw redirect target (typically from the request)
     * @return string an absolute URL that is safe to redirect to
     *
     * @api
     */
    public function resolveSafeRedirect(?string $redirect): string
    {
        $redirectUrl = BASE_URL.'/dashboard/home';

        if ($redirect !== null && trim($redirect) !== '' && trim($redirect) !== '/') {
            // Normalize backslash-based protocol tricks (e.g. \/\/attacker.com)
            // to forward slashes before any checks.
            $url = str_replace('\\', '/', rawurldecode($redirect));

            // Drop control characters and surrounding whitespace before any guard, so a
            // padded variant (" //evil.com", "%09//evil.com") can't slip past the checks
            // below and can't reach the Location header.
            $url = trim(preg_replace('/[\x00-\x1F\x7F]/', '', $url));

            // Strip the application base URL when present so that same-origin
            // absolute URLs (e.g. https://my-leantime.com/dashboard/home) are
            // treated the same as their relative counterparts.
            //
            // Match only on a real boundary: a bare str_starts_with() would also fire on
            // https://hostile.com/pwn when BASE_URL is https://host, rewriting an external
            // URL into the bogus internal path /ile.com/pwn instead of rejecting it. The
            // same applies to subdirectory installs (BASE_URL /app vs a /application path).
            $base = rtrim(BASE_URL, '/');

            if ($base !== '' && (
                $url === $base
                || str_starts_with($url, $base.'/')
                || str_starts_with($url, $base.'?')
                || str_starts_with($url, $base.'#')
            )) {
                $url = substr($url, strlen($base));
            }

            // Guard: protocol-relative URL (//attacker.com) — explicitly reject.
            // FILTER_VALIDATE_URL treats these as valid without a scheme, but
            // browsers resolve them to the current scheme, making them an open
            // redirect vector.
            if (str_starts_with($url, '//')) {
                return $redirectUrl;
            }

            // Guard: external absolute URL — reject.
            // filter_var returns the URL (truthy) for well-formed absolute URLs
            // with a scheme; relative paths return false.
            if (filter_var($url, FILTER_VALIDATE_URL) !== false) {
                return $redirectUrl;
            }

            // At this point $url is a relative path. Guard against an empty
            // path that could result from stripping a BASE_URL-only input.
            $url = ltrim($url, '/');

            // Block redirect to logout — allowing a POST-login redirect to
            // /auth/logout would create a forced-logout loop. Compare the normalized
            // path so the query string, a trailing slash and casing can't be used to
            // walk around the block (/auth/logout/, /auth/logout?next=/x, /AUTH/logout).
            $path = rtrim(strtolower(strtok($url, '?#')), '/');

            if ($url !== '' && $path !== 'auth/logout') {
                $redirectUrl = BASE_URL.'/'.$url;
            }
        }

        return $redirectUrl;
    }

    /**
     * shouldHideLoginForm - whether this installation asks for the default login form to be hidden,
     * combining the admin setting with the configured disableLoginForm flag.
     *
     * The login page only does so while it shows another way to sign in ({@see offersSignIn()}).
     *
     * @return bool returns true if the default login form should be hidden
     *
     * @api
     */
    public function shouldHideLoginForm(): bool
    {
        $hideLogin = $this->settingsRepo->getSetting('auth.hideDefaultLogin');

        if (! empty($hideLogin) && $hideLogin == 'on') {
            return true;
        }

        return (bool) $this->config->disableLoginForm;
    }

    /**
     * offersSignIn - whether what plugins add to the login page has something to click to sign in: a
     * link or a button. Read from the page itself, because only that says whether a plugin's buttons
     * are really there: its settings stay saved while it is off.
     *
     * Not @api: only the login page needs it.
     *
     * @param  string  $html  What the listeners of the login page's events printed.
     */
    public static function offersSignIn(string $html): bool
    {
        if (trim($html) === '') {
            return false;
        }

        $page = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $page->loadHTML('<?xml encoding="utf-8"?><body>'.$html.'</body>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        // Comments, hidden inputs, switched-off buttons and anything inside a hidden part offer nothing.
        return (new \DOMXPath($page))->query(
            '//*[self::a[normalize-space(@href) != "" or @onclick]'
            .' or self::button[not(@disabled)]'
            .' or self::input[@type="submit" or @type="button" or @type="image"][not(@disabled)]]'
            .'[not(ancestor-or-self::*[@hidden or self::template])]'
        )->length > 0;
    }

    /**
     * getLoginInputPlaceholder - returns the translation key for the login input placeholder
     * depending on whether LDAP authentication is enabled.
     *
     * @return string the placeholder translation key
     *
     * @api
     */
    public function getLoginInputPlaceholder(): string
    {
        if ($this->config->useLdap) {
            return 'input.placeholders.enter_email_or_username';
        }

        return 'input.placeholders.enter_email';
    }

    /**
     * getLoginInputLabel - returns the translation key for the login input label, which names the
     * same choice as the placeholder.
     */
    public function getLoginInputLabel(): string
    {
        return $this->config->useLdap ? 'label.email_or_username' : 'label.email';
    }

    /**
     * @throws BindingResolutionException
     *
     * @deprecated Role ranks no longer decide access in core: check the permission the action
     *             needs instead (`#[RequiresPermission]`, `BaseService::can()`, `@can` in Blade). Kept for plugins.
     */
    public static function userIsAtLeast(string $role, bool $forceGlobalRoleCheck = false): bool
    {

        // Force Global Role check to circumvent projectRole checks for global controllers (users, projects, clients etc)
        $roleToCheck = self::getRoleToCheck($forceGlobalRoleCheck);

        if ($roleToCheck === false) {
            return false;
        }

        if ($role == '' || Roles::getRoleLevel($role) === false) {
            Log::warning('Check for invalid role detected: '.$role);

            return false;
        }

        return Roles::isAtLeast($roleToCheck, $role);
    }

    /**
     * @throws HttpResponseException
     *
     * @deprecated Role ranks no longer decide access in core: check the permission the action
     *             needs instead (`#[RequiresPermission]`, `BaseService::can()`, `@can` in Blade). Kept for plugins.
     */
    public static function authOrRedirect(array|string $role, bool $forceGlobalRoleCheck = false): bool
    {
        if (self::userHasRole($role, $forceGlobalRoleCheck)) {
            return true;
        }

        throw new HttpResponseException(FrontcontrollerCore::redirect(BASE_URL.'/errors/error403'));
    }

    /**
     * @throws BindingResolutionException
     *
     * @deprecated Role ranks no longer decide access in core: check the permission the action
     *             needs instead (`#[RequiresPermission]`, `BaseService::can()`, `@can` in Blade). Kept for plugins.
     */
    public static function userHasRole(string|array $role, bool $forceGlobalRoleCheck = false): bool
    {

        // Force Global Role check to circumvent projectRole checks for global controllers (users, projects, clients etc)
        $roleToCheck = self::getRoleToCheck($forceGlobalRoleCheck);

        // A custom role counts as the built-in role it is based on.
        $baseRole = $roleToCheck === false ? false : Roles::getBaseRole($roleToCheck);

        if (is_array($role) && (in_array($roleToCheck, $role) || in_array($baseRole, $role, true))) {
            return true;
        } elseif ($role == $roleToCheck || ($baseRole !== false && $role === $baseRole)) {
            return true;
        }

        return false;
    }

    public static function getRole(): void {}

    public static function getUserClientId(): mixed
    {
        return session('userdata.clientId');
    }

    public static function getUserId(): mixed
    {
        return session('userdata.id');
    }

    public function use2FA(): mixed
    {
        return session('userdata.twoFAEnabled');
    }

    public function verify2FA(string $code): bool
    {
        return app()->make(SecondFactor::class)->verify((string) session('userdata.twoFASecret'), $code);
    }

    public function get2FAVerified(): mixed
    {
        return session('userdata.twoFAVerified');
    }

    /**
     * set2FAVerified - marks the session as having passed the second factor.
     *
     * The session id is regenerated because the session gains privileges at this point.
     */
    public function set2FAVerified(): void
    {
        session()->regenerate(true);
        FormToken::renew();
        session(['userdata.twoFAVerified' => true]);

        // The sign-in is complete now: report it with the first factor's method (parked by
        // dispatchLoginSucceeded()).
        $pendingLoginMethod = session()->pull('auth.pendingLoginMethod');
        $userId = (int) session('userdata.id');
        if (is_string($pendingLoginMethod) && $userId > 0) {
            LoginSucceeded::dispatch(userId: $userId, method: $pendingLoginMethod);
        }
    }

    private function logFailedLogin(string $user): void
    {
        $user = $user == '' ? 'unknown' : $user;
        $date = new \DateTime;
        $date = $date->format('y:m:d h:i:s');

        // The client's address, honouring the trusted-proxy configuration (LEAN_TRUSTED_PROXIES); behind
        // a reverse proxy REMOTE_ADDR is always the proxy, so every failed login looked like one host.
        $ip = request()->getClientIp() ?? 'unknown';
        $msg = '['.$date.']['.$ip.'] Login failed for user: '.$user;

        Log::info($msg);
    }

    public function getAuthIdentifierName()
    {
        return 'id';
    }

    /**
     * Not implemented yet: the Auth service is never used as the authenticated user object.
     */
    public function getAuthIdentifier()
    {
        return null;
    }

    /**
     * Not implemented yet: the Auth service is never used as the authenticated user object.
     * Authenticatable::getAuthPassword is contractually a string.
     */
    public function getAuthPassword()
    {
        return '';
    }

    public function getAuthPasswordName()
    {
        return 'password';
    }

    public function getRememberToken()
    {
        return ''; // Not implemented yet (Authenticatable::getRememberToken is contractually a string)
    }

    public function setRememberToken($value)
    {
        // Not implemented yet
    }

    public function getRememberTokenName()
    {
        return 'remember_token';
    }

    public function getUserById($id)
    {
        return (object) $this->userRepo->getUser($id);
    }

    public function validateToken(string $token): bool
    {
        $user = $this->getUserByToken($token);

        if ($user) {
            $this->setUserSession($user);
            $this->dispatchLoginSucceeded($user, 'token');

            // Turn off 2FA for token verification
            $this->set2FAVerified();

            return true;
        }

        return false;

    }

    /**
     * Resolve the user behind a personal access token (Bearer).
     *
     * Returns false for an unknown or expired token, and for a token whose user was deleted or
     * deactivated. Records the token's last use on success.
     *
     * @return array<string, mixed>|false The token user's zp_user row, or false when refused.
     */
    public function getUserByToken(string $token): array|bool
    {
        $tokenModel = $this->tokenRepo->findToken($token);

        if (! $tokenModel) {
            return false;
        }

        if ($tokenModel['expires_at'] && strtotime($tokenModel['expires_at']) < time()) {
            return false;
        }

        // Load the user associated with this token. Tokens of a deactivated user stop working.
        $user = $this->userRepo->getUser($tokenModel['tokenable_id']);
        if (! AccountStatus::isActive($user)) {
            return false;
        }

        $this->tokenRepo->updateLastUsedAt($tokenModel['id']);

        return $user;

    }
}
