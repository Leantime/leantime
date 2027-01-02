<?php

namespace Leantime\Domain\Oidc\Services;

use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Auth\AccountStatus;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\Language;
use Leantime\Domain\Auth\Services\Auth as AuthService;
use Leantime\Domain\Oidc\Events\OidcSignInFilter;
use Leantime\Domain\Users\Events\UserCreated;
use Leantime\Domain\Users\Repositories\Users as UserRepository;
use OpenSSLAsymmetricKey;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Math\BigInteger;
use Symfony\Component\HttpFoundation\Response;

class Oidc
{
    private readonly AuthService $authService;

    public UserRepository $userRepo;

    private bool $configLoaded = false;

    private readonly string $providerUrl;

    private readonly string $autoDiscoverUrl;

    private readonly string $clientId;

    private readonly string $clientSecret;

    private string $authUrl;

    private string $tokenUrl;

    private string $jwksUrl;

    private string $userInfoUrl;

    private readonly string $certificateString;

    private readonly string $certificateFile;

    private readonly string $scopes;

    private readonly bool $createUser;

    private readonly int $defaultRole; // 20 == editor

    private readonly string $fieldEmail;

    private readonly string $fieldFirstName;

    private readonly string $fieldLastName;

    private readonly string $fieldPhone;

    private readonly string $fieldJobtitle;

    private readonly string $fieldJoblevel;

    private readonly string $fieldDepartment;

    private Language $language;

    private readonly bool $requireVerifiedEmail;

    private readonly bool $skipTlsVerify;

    /**
     * Allowed clock skew in seconds between Leantime and the provider when checking exp/nbf/iat.
     */
    private const CLOCK_LEEWAY_SECONDS = 60;

    public function __construct(
        Environment $config,
        Language $language,
        AuthService $authService,
        UserRepository $userRepo
    ) {
        $this->authService = $authService;
        $this->userRepo = $userRepo;
        $this->language = $language;

        // Environment first, then whatever a plugin supplies (AdvancedAuth: settings entered in the UI).
        $oidcConfig = new OidcConfig($config);

        $providerUrl = (string) $oidcConfig->get('oidcProviderUrl', '');

        $this->providerUrl = ! empty($providerUrl) ? $this->trimTrailingSlash($providerUrl) : $providerUrl;
        $this->autoDiscoverUrl = (string) $oidcConfig->get('oidcAutoDiscoverUrl', '');
        $this->clientId = (string) $oidcConfig->get('oidcClientId', '');
        $this->clientSecret = (string) $oidcConfig->get('oidcClientSecret', '');
        $this->authUrl = (string) $oidcConfig->get('oidcAuthUrl', '');
        $this->tokenUrl = (string) $oidcConfig->get('oidcTokenUrl', '');
        $this->jwksUrl = (string) $oidcConfig->get('oidcJwksUrl', '');
        $this->userInfoUrl = (string) $oidcConfig->get('oidcUserInfoUrl', '');
        $this->certificateString = (string) $oidcConfig->get('oidcCertificateString', '');
        $this->certificateFile = (string) $oidcConfig->get('oidcCertificateFile', '');
        $this->scopes = (string) $oidcConfig->get('oidcScopes', '');
        $this->createUser = filter_var($oidcConfig->get('oidcCreateUser', false), FILTER_VALIDATE_BOOLEAN);
        $this->defaultRole = (int) $oidcConfig->get('oidcDefaultRole', 20);

        $this->fieldEmail = (string) $oidcConfig->get('oidcFieldEmail', '');
        $this->fieldFirstName = (string) $oidcConfig->get('oidcFieldFirstName', '');
        $this->fieldLastName = (string) $oidcConfig->get('oidcFieldLastName', '');
        $this->fieldPhone = (string) $oidcConfig->get('oidcFieldPhone', '');
        $this->fieldJobtitle = (string) $oidcConfig->get('oidcFieldJobtitle', '');
        $this->fieldJoblevel = (string) $oidcConfig->get('oidcFieldJoblevel', '');
        $this->fieldDepartment = (string) $oidcConfig->get('oidcFieldDepartment', '');

        $this->requireVerifiedEmail = filter_var($oidcConfig->get('oidcRequireVerifiedEmail', true), FILTER_VALIDATE_BOOLEAN);
        $this->skipTlsVerify = filter_var($oidcConfig->get('oidcSkipTlsVerify', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * HTTP client for provider requests. TLS certificates are verified unless the admin explicitly
     * opted out with LEAN_OIDC_SKIP_TLS_VERIFY.
     */
    private function providerHttp(): PendingRequest
    {
        return $this->skipTlsVerify ? Http::withoutVerifying() : Http::withOptions([]);
    }

    private function trimTrailingSlash(string $str): string
    {
        $almost = strlen($str) - 1;
        if ($str[$almost] === '/') {
            return substr($str, 0, $almost);
        }

        return $str;
    }

    /**
     * Builds the OIDC authorization redirect URL and stores the CSRF state in
     * the session. Returns false when the provider's auth endpoint cannot be
     * resolved (callers treat a falsy result as "OIDC unavailable").
     *
     * @throws GuzzleException
     * @throws \Exception
     */
    public function buildLoginUrl(bool $mobile = false, string $mobileRedirect = '', string $codeChallenge = ''): string|false
    {

        if ($this->getAuthUrl()) {

            $state = $this->generateState();
            session(['oidc.state' => $state]);

            // Bound into the id_token by the provider and checked on callback, so a token minted
            // for a different login attempt can't be replayed into this one.
            $nonce = $this->generateState();
            session(['oidc.nonce' => $nonce]);

            // PKCE (RFC 7636): the provider only hands out tokens to the party that
            // started the login. Providers that require it (e.g. Authelia's
            // `require_pkce: true`) refuse the authorization request without it.
            $codeVerifier = $this->generateCodeVerifier();
            session(['oidc.codeVerifier' => $codeVerifier]);

            // Mobile-brokered SSO: remember that this flow began in the app + where
            // to hand the result back, so the callback mints a token + one-time
            // code instead of a web session. Only a whitelisted app scheme is
            // honored; anything else falls through to the normal web flow. The
            // flags ride the session across the provider round-trip, same as
            // oidc.state.
            if ($mobile && $this->isAllowedMobileRedirect($mobileRedirect)) {
                session([
                    'oidc.mobile' => true,
                    'oidc.mobileRedirect' => $mobileRedirect,
                    'oidc.mobileChallenge' => $codeChallenge,
                ]);
            } else {
                session()->forget(['oidc.mobile', 'oidc.mobileRedirect', 'oidc.mobileChallenge']);
            }

            return $this->getAuthUrl().'?'.http_build_query([
                'client_id' => $this->clientId,
                'redirect_uri' => $this->buildRedirectUrl(),
                'response_type' => 'code',
                'scope' => $this->scopes,
                'state' => $state,
                'nonce' => $nonce,
                'code_challenge' => $this->codeChallengeFor($codeVerifier),
                'code_challenge_method' => 'S256',
            ]);
        }

        return false;
    }

    /**
     * @throws GuzzleException
     */
    private function getAuthUrl(): string|false
    {
        if (! empty($this->authUrl || $this->loadEndpoints())) {
            return $this->authUrl;
        }

        return false;
    }

    /**
     * Completes the login after the provider redirected back with an authorization code:
     * checks the state, exchanges the code (with the PKCE verifier) for tokens and logs the user in.
     *
     * @param  string  $code  authorization code from the provider
     * @param  string  $state  state echoed back by the provider
     *
     * @throws GuzzleException
     * @throws \RuntimeException when the state, token exchange or token is invalid
     */
    public function callback(string $code, string $state): Response
    {
        if (! $this->verifyState($state)) {
            $this->displayError('oidc.error.invalidState');
        }

        // One-time use, like the state.
        $expectedNonce = (string) session('oidc.nonce');
        session()->forget('oidc.nonce');

        $codeVerifier = (string) session('oidc.codeVerifier');
        session()->forget('oidc.codeVerifier');

        $tokens = $this->requestTokens($code, $codeVerifier);

        if (! is_array($tokens)) {
            $this->displayError($tokens);
        }

        $userInfo = null;
        // echo '<pre>' . print_r($tokens, true) . '</pre>';
        if (isset($tokens['id_token'])) {
            $userInfo = $this->decodeJWT($tokens['id_token'], $expectedNonce);

            if ($userInfo !== null && isset($tokens['access_token'])) {
                $userInfo = $this->addMissingClaims($userInfo, (string) $tokens['access_token']);
            }
        } elseif (isset($tokens['access_token'])) {
            // fallback to OAuth userinfo endpoint
            $userInfo = $this->pollUserInfo($tokens['access_token']);
        } else {
            $this->displayError('oidc.error.unsupportedToken');
        }

        if ($userInfo == null) {
            // TODO: invalid token
            $this->displayError('oidc.error.invalidToken');
        }

        return $this->login($userInfo);
    }

    /**
     * @throws GuzzleException
     */
    private function pollUserInfo(string $token): array
    {
        return $this->getMultiUrl($this->userInfoUrl, $token);
    }

    /**
     * Fills in what the id_token leaves out from the userinfo endpoint. Providers may send the email
     * and names only there (OpenID Connect Core 5.4), as Nextcloud and Authelia do by default.
     *
     * Asks only while the email or a name is missing. Values in the id_token win.
     *
     * @param  array  $claims  verified id_token claims
     * @param  string  $accessToken  access token issued with the id_token
     * @return array the claims, completed by the responses about the same person
     */
    private function addMissingClaims(array $claims, string $accessToken): array
    {
        // Several URLs may be configured. Each response is checked and used on its own.
        foreach (array_filter(explode(',', $this->userInfoUrl)) as $url) {
            if ($this->missingFields($claims, [$this->fieldEmail, $this->fieldFirstName, $this->fieldLastName]) === []) {
                break;
            }

            try {
                $userInfo = $this->getMultiUrl($url, $accessToken);
            } catch (\Throwable $e) {
                // The id_token is valid without it: a missing name must not stop the sign-in, and
                // login() reports a missing email. The message can quote the response, which holds
                // personal data, so it stays out of the log.
                Log::error('OIDC: could not read the userinfo endpoint: '
                    .($e instanceof RequestException ? 'HTTP '.$e->response->status() : $e::class));

                continue;
            }

            // OpenID Connect Core 5.3.2: claims about anyone else must not be used.
            if (! isset($claims['sub'], $userInfo['sub']) || $userInfo['sub'] !== $claims['sub']) {
                Log::error('OIDC: ignored a userinfo response, its sub does not match the id_token');

                continue;
            }

            $claims = $this->mergeUserInfo($claims, $userInfo);
        }

        return $claims;
    }

    /**
     * Adds what the claims don't have yet, field by field, so a nested field (profile.email) is
     * filled in when the claims already hold another part of the same group.
     *
     * @param  array  $claims  the claims so far, which win
     * @param  array  $userInfo  a userinfo response about the same person
     */
    private function mergeUserInfo(array $claims, array $userInfo): array
    {
        $fields = [
            $this->fieldEmail, $this->fieldFirstName, $this->fieldLastName, $this->fieldPhone,
            $this->fieldJobtitle, $this->fieldJoblevel, $this->fieldDepartment,
        ];
        $emailFromUserInfo = false;

        foreach ($this->missingFields($claims, $fields) as $field) {
            $value = $this->readMultilayerKey($userInfo, $field);
            if ($value === '') {
                continue;
            }

            data_set($claims, $field, $value);
            $emailFromUserInfo = $emailFromUserInfo || $field === $this->fieldEmail;
        }

        // email_verified speaks only for the email it came with.
        if ($emailFromUserInfo) {
            unset($claims['email_verified']);
        } else {
            unset($userInfo['email_verified']);
        }

        return $claims + $userInfo;
    }

    /**
     * @param  array  $claims  claims to look in
     * @param  array<int, string>  $fields  configured field paths; empty ones are not in use
     * @return array<int, string> the fields without a value
     */
    private function missingFields(array $claims, array $fields): array
    {
        return array_filter(
            $fields,
            fn (string $field): bool => $field !== '' && $this->readMultilayerKey($claims, $field) === ''
        );
    }

    private function login(array $userInfo): Response
    {
        // Capture the mobile-origin flags up front — before setUserSession may
        // rebuild the session below — so the brokered redirect survives it.
        $isMobile = (bool) session('oidc.mobile');
        $mobileRedirect = (string) session('oidc.mobileRedirect');
        $mobileChallenge = (string) session('oidc.mobileChallenge');

        $userName = $this->readMultilayerKey($userInfo, $this->fieldEmail);

        if (! $userName) {
            $this->displayError('oidc.error.emailUnavailable');
        }

        // Accounts are matched by email, so an address the provider itself flags as unverified
        // must not be able to sign into (or create) the account that owns it.
        if (! $this->emailVerificationAccepted($userInfo)) {
            $this->displayError('oidc.error.emailNotVerified');
        }

        // A plugin rule (e.g. AdvancedAuth's allowed email domain) may refuse the sign-in before
        // the account is looked up, created or signed in.
        $refusal = OidcSignInFilter::dispatch(refusal: null, email: (string) $userName, claims: $userInfo);
        if (is_string($refusal) && $refusal !== '') {
            Log::info('OIDC login refused by a sign-in rule');

            throw new \RuntimeException($refusal);
        }

        // Look the user up whatever their status: an account an admin deactivated (or an invite not
        // accepted yet) must be refused, not mistaken for a new one.
        $user = $this->userRepo->getUserByEmail($userName, '');

        if ($user !== false && ! AccountStatus::isActive($user)) {
            Log::info('OIDC login refused: the Leantime account is not active');
            $this->displayError('oidc.error.userInactive');
        }

        if ($user === false) {
            if ($this->createUser) {
                // create user if it doesn't exist yet
                $userArray = [
                    'firstname' => $this->readMultilayerKey($userInfo, $this->fieldFirstName),
                    'lastname' => $this->readMultilayerKey($userInfo, $this->fieldLastName),
                    'phone' => $this->readMultilayerKey($userInfo, $this->fieldPhone),
                    'jobTitle' => $this->readMultilayerKey($userInfo, $this->fieldJobtitle),
                    'jobLevel' => $this->readMultilayerKey($userInfo, $this->fieldJoblevel),
                    'department' => $this->readMultilayerKey($userInfo, $this->fieldDepartment),
                    'user' => $userName,
                    'role' => $this->defaultRole,
                    'password' => '',
                    'clientId' => '',
                    'source' => 'oidc',
                    'status' => 'a',
                ];

                $userId = $this->userRepo->addUser($userArray);

                if ($userId !== false) {
                    UserCreated::dispatch(userId: (int) $userId, role: (int) $userArray['role'], source: 'oidc');

                    $user = $this->userRepo->getUserByEmail($userName);
                } else {
                    $this->displayError('oidc.error.accountNotFound');
                }
            } else {
                $this->displayError('oidc.error.user_not_found');
            }
        } else {
            // update user if it exists
            $user['user'] = $user['username'];
            $user['firstname'] = $this->readMultilayerKey($userInfo, $this->fieldFirstName) !== '' ? $this->readMultilayerKey($userInfo, $this->fieldFirstName) : $user['firstname'];
            $user['lastname'] = $this->readMultilayerKey($userInfo, $this->fieldLastName) !== '' ? $this->readMultilayerKey($userInfo, $this->fieldLastName) : $user['lastname'];
            $user['phone'] = $this->readMultilayerKey($userInfo, $this->fieldPhone) !== '' ? $this->readMultilayerKey($userInfo, $this->fieldPhone) : $user['phone'];
            $user['jobTitle'] = $this->readMultilayerKey($userInfo, $this->fieldJobtitle) !== '' ? $this->readMultilayerKey($userInfo, $this->fieldJobtitle) : $user['jobTitle'];
            $user['jobLevel'] = $this->readMultilayerKey($userInfo, $this->fieldJoblevel) !== '' ? $this->readMultilayerKey($userInfo, $this->fieldJoblevel) : $user['jobLevel'];
            $user['department'] = $this->readMultilayerKey($userInfo, $this->fieldDepartment) !== '' ? $this->readMultilayerKey($userInfo, $this->fieldDepartment) : $user['department'];

            $user['role'] = $this->getUserRole($userInfo, $user);

            // $user carries the full zp_user row from getUserByEmail(), including the stored
            // bcrypt password hash and session/reset tokens. Passing those back into editUser()
            // would re-hash the already-hashed password on every login and clobber local
            // credentials, so drop them — OIDC never manages the local password.
            unset($user['password'], $user['session'], $user['pwReset'], $user['pwResetExpiration']);

            $this->userRepo->editUser($user, $user['id']);

            // Get updated user
            $user = $this->userRepo->getUserByEmail($userName);
        }

        // Single sign-on: the provider's own sign-in stands, so Leantime's two-factor code isn't asked for.
        $this->authService->setUserSession($user, false, true);
        $this->authService->learnTrustedAppUrl($user);
        if (is_array($user)) {
            $this->authService->dispatchLoginSucceeded($user, 'oidc');
        }

        // Mobile-brokered SSO: instead of landing on the web dashboard, mint a
        // single-use one-time code bound to this user and hand it to the app via
        // the app-scheme redirect. The app exchanges it for a bearer token at
        // /oidc/mobile/exchange. The token itself never travels in the URL.
        if ($isMobile && $this->isAllowedMobileRedirect($mobileRedirect)) {
            session()->forget(['oidc.mobile', 'oidc.mobileRedirect', 'oidc.mobileChallenge']);

            $code = app(\Leantime\Domain\Oidc\Services\OidcMobileCode::class)
                ->createCode((int) $user['id'], $mobileChallenge !== '' ? $mobileChallenge : null, true);

            $separator = str_contains($mobileRedirect, '?') ? '&' : '?';

            return Frontcontroller::redirect($mobileRedirect.$separator.'code='.urlencode($code), 302);
        }

        return Frontcontroller::redirect($this->authService->postLoginRedirect(null));
    }

    /**
     * Only app-scheme redirects are honored for mobile brokering — never an
     * arbitrary http(s) URL, which would let a crafted login link redirect the
     * one-time code to an attacker.
     */
    private function isAllowedMobileRedirect(string $redirect): bool
    {
        // Also reject whitespace/control chars — the redirect ultimately
        // lands in a Location header, where Symfony rejects control chars
        // (500) and header-injection payloads embed CR/LF.
        if ($redirect !== trim($redirect)) {
            return false;
        }
        if (preg_match('/[\p{C}\s]/u', $redirect) === 1) {
            return false;
        }

        return str_starts_with($redirect, 'leantime://');
    }

    /**
     * Whether the email_verified claim allows this login.
     *
     * A claim that is present must be true (boolean or the string "true"). Providers that do not
     * send the claim at all (Entra ID, GitHub) are accepted. LEAN_OIDC_REQUIRE_VERIFIED_EMAIL=false
     * disables the check.
     *
     * @param  array  $userInfo  claims from the id_token or userinfo endpoint
     */
    private function emailVerificationAccepted(array $userInfo): bool
    {
        if (! $this->requireVerifiedEmail || ! array_key_exists('email_verified', $userInfo)) {
            return true;
        }

        $claim = $userInfo['email_verified'];

        return $claim === true || (is_string($claim) && strtolower($claim) === 'true');
    }

    private function getUserRole(array $userInfo, array $user = []): string
    {
        return $user['role'] ?? 'readonly';
    }

    /**
     * Exchanges the authorization code for tokens at the provider's token endpoint.
     *
     * @param  string  $code  authorization code from the provider
     * @param  string  $codeVerifier  PKCE verifier stored when the login started ('' when none was stored)
     *
     * @throws GuzzleException
     */
    private function requestTokens(string $code, string $codeVerifier = ''): array|string
    {
        $httpClient = $this->providerHttp();

        $tokenRequest = [
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->buildRedirectUrl(),
        ];

        if ($codeVerifier !== '') {
            $tokenRequest['code_verifier'] = $codeVerifier;
        }

        $response = $httpClient->asForm()->post($this->getTokenUrl(), $tokenRequest);

        if ($response->failed()) {
            Log::error('OIDC Token Request Failed: '.$response->body());
            throw new \RuntimeException('Failed to retrieve tokens: '.$response->body());
        }

        $headerArray = [];
        foreach ($response->getHeaders() as $header => $values) {
            $headerArray[strtolower($header)] = $values;
        }
        $contentType = array_pop($headerArray['content-type']);

        switch ($contentType) {
            case 'application/x-www-form-urlencoded; charset=utf-8':
            case 'application/x-www-form-urlencoded':
                $result = [];
                parse_str($response->getBody()->getContents(), $result);

                return $result;
            default:
                return json_decode($response->getBody()->getContents(), true);
        }
    }

    private function readMultilayerKey(array $topic, string $key): string
    {
        $keyList = explode('.', $key);
        $layer = $topic;
        foreach ($keyList as $layerKey) {
            if (! isset($layer[$layerKey])) {
                return '';
            }
            $layer = $layer[$layerKey];
        }

        return $layer;
    }

    /**
     * Verifies the id_token signature and its claims and returns the claims.
     *
     * @param  string  $jwt  the id_token
     * @param  string  $expectedNonce  the nonce sent with the authorization request
     * @return array|null the claims, or null when the signature does not verify
     *
     * @throws GuzzleException
     */
    private function decodeJWT(string $jwt, string $expectedNonce): ?array
    {
        [$header, $content, $signature] = explode('.', $jwt);

        $tokenData = json_decode($this->decodeBase64Url($content), true);

        if ($this->trimTrailingSlash($tokenData['iss']) != $this->providerUrl) {
            $this->displayError('oidc.error.providerMismatch', $tokenData['iss'], $this->providerUrl);
        }

        $headerData = json_decode($this->decodeBase64Url($header), true);

        if (! isset($headerData['kid'])) {
            throw new \RuntimeException('JWT token could not be decoded');
        }

        $key = $this->getPublicKey($headerData['kid']);

        if ($key === false) {
            return null;
        }

        $data = $header.'.'.$content;

        if (openssl_verify($data, $this->decodeBase64Url($signature), $key, $this->getAlgorythm($header)) !== 1) {
            return null;
        }

        $claimError = $this->validateIdTokenClaims($tokenData, $expectedNonce, time());

        if ($claimError !== null) {
            Log::warning('OIDC: rejected id_token: '.$claimError);
            $this->displayError('oidc.error.invalidClaims', $claimError);
        }

        return $tokenData;
    }

    /**
     * Checks the id_token claims that bind it to this client and this login attempt
     * (OpenID Connect Core 3.1.3.7): audience, authorized party, lifetime and nonce.
     *
     * @param  array  $claims  decoded id_token payload
     * @param  string  $expectedNonce  nonce stored when the login started
     * @param  int  $now  current unix time
     * @return string|null the reason the token is invalid, or null when it is valid
     */
    private function validateIdTokenClaims(array $claims, string $expectedNonce, int $now): ?string
    {
        $audiences = $claims['aud'] ?? [];
        $audiences = is_array($audiences) ? $audiences : [$audiences];

        if ($this->clientId === '' || ! in_array($this->clientId, $audiences, true)) {
            return 'audience mismatch';
        }

        // azp identifies the party the token was issued to: required when there are several
        // audiences, and must name this client whenever it is present.
        if (count($audiences) > 1 && ! isset($claims['azp'])) {
            return 'missing authorized party';
        }

        if (isset($claims['azp']) && $claims['azp'] !== $this->clientId) {
            return 'authorized party mismatch';
        }

        if (! isset($claims['exp']) || ! is_numeric($claims['exp'])) {
            return 'missing expiry';
        }

        if ((int) $claims['exp'] + self::CLOCK_LEEWAY_SECONDS < $now) {
            return 'token expired';
        }

        if (isset($claims['nbf']) && (! is_numeric($claims['nbf']) || (int) $claims['nbf'] - self::CLOCK_LEEWAY_SECONDS > $now)) {
            return 'token not yet valid';
        }

        if (! isset($claims['iat']) || ! is_numeric($claims['iat'])) {
            return 'missing issue time';
        }

        if ((int) $claims['iat'] - self::CLOCK_LEEWAY_SECONDS > $now) {
            return 'token issued in the future';
        }

        $nonce = $claims['nonce'] ?? null;

        if ($expectedNonce === '' || ! is_string($nonce) || ! hash_equals($expectedNonce, $nonce)) {
            return 'nonce mismatch';
        }

        return null;
    }

    private function getAlgorythm(string $header): int
    {
        $algorythmName = json_decode($this->decodeBase64Url($header), true)['alg'];

        $map = [
            'RS256' => OPENSSL_ALGO_SHA256,
        ];

        if (! isset($map[$algorythmName])) {
            $this->displayError('oidc.error.unsupportedAlgorythm', $algorythmName);
        }

        return $map[$algorythmName];
    }

    /**
     * @throws GuzzleException
     */
    private function getPublicKey(string $kid): OpenSSLAsymmetricKey|false
    {
        if ($this->certificateString) {
            return openssl_pkey_get_public($this->certificateString);
        }
        if ($this->certificateFile) {
            return openssl_pkey_get_public(file_get_contents($this->certificateFile));
        }

        $httpClient = $this->providerHttp();
        // AUTH HEADER?
        $response = $httpClient->get($this->getJwksUrl()); // https://cloud.lukas-sieper.de/apps/oidc/jwks
        $keys = json_decode($response->getBody()->getContents(), true);
        if (isset($keys['keys'])) {
            $keys = $keys['keys'];
        }

        foreach ($keys as $possibleKid => $key) {
            $keySource = '';

            if (is_string($possibleKid)) {
                // old format like https://www.googleapis.com/oauth2/v1/certs
                if ($possibleKid == $kid) {
                    $keySource = $key;
                }
            } elseif (! isset($kid[0]) || $kid == $key['kid']) {
                $keySource = '';
                if (isset($key['x5c'])) {
                    $keySource = '-----BEGIN CERTIFICATE-----'.PHP_EOL.chunk_split($key['x5c'][0], 64, PHP_EOL).'-----END CERTIFICATE-----';
                } elseif (isset($key['n']) && isset($key['e'])) {
                    // Parse the public key from n and e
                    $modulus = $this->base64UrlDecode($key['n']);
                    $exponent = $this->base64UrlDecode($key['e']);
                    $keySource = $this->createPublicKey($modulus, exponent: $exponent);
                } elseif (($key['kty'] ?? '') === 'EC') {
                    // Elliptic-curve keys (ES256 etc.) are not supported yet. Say so explicitly
                    // instead of the generic format hint, which sent deployers looking for a
                    // different JWKS endpoint rather than switching the provider to RSA (#3761).
                    $this->displayError('oidc.error.unsupportedKeyTypeEc');
                } else {
                    $this->displayError('oidc.error.unsupportedKeyFormat');
                }
            }

            if ($keySource) {
                return openssl_pkey_get_public($keySource);
            }
        }

        return false;
    }

    private function base64UrlDecode(string $input): string
    {
        $remainder = strlen($input) % 4;
        if ($remainder) {
            $padlen = 4 - $remainder;
            $input .= str_repeat('=', $padlen);
        }

        return base64_decode(strtr($input, '-_', '+/'));
    }

    // key to PEM
    private function createPublicKey(string $modulus, string $exponent): string
    {

        $rsa = PublicKeyLoader::load([
            'e' => new BigInteger($exponent, 256),
            'n' => new BigInteger($modulus, 256),
        ]);

        return $rsa->__toString();

    }

    /**
     * @throws GuzzleException
     */
    private function getJwksUrl(): string
    {
        $this->loadEndpoints();

        return $this->jwksUrl;
    }

    /**
     * @throws GuzzleException
     */
    private function getTokenUrl(): string|false
    {
        if (! empty($this->tokenUrl || $this->loadEndpoints())) {
            return $this->tokenUrl;
        }

        return false;
    }

    /**
     * @throws GuzzleException
     */
    private function loadEndpoints(): bool
    {
        if ($this->configLoaded) {
            return true;
        }

        if ($this->authUrl && $this->tokenUrl && $this->jwksUrl) {
            $this->configLoaded = true;

            return true;
        }

        $httpClient = $this->providerHttp();
        try {
            // $uri = strlen() ? $this->autoDiscoverUrl : $this->providerUrl;
            $uri = empty($this->autoDiscoverUrl) ? $this->providerUrl : $this->autoDiscoverUrl;
            $response = $httpClient->get($uri.'/.well-known/openid-configuration');
            $endpoints = $response->collect()->toArray();
        } catch (\Exception $e) {

            Log::error('OIDC: '.$e->getMessage());
            Log::error($e);

            return false;
        }
        // load all not yet defined endpoints from well-known configuration

        if (! $this->authUrl) {
            $this->authUrl = $endpoints['authorization_endpoint'];
        }

        if (! $this->tokenUrl) {
            $this->tokenUrl = $endpoints['token_endpoint'];
        }

        if (! $this->jwksUrl) {
            $this->jwksUrl = $endpoints['jwks_uri'];
        }

        if (! $this->userInfoUrl) {
            $this->userInfoUrl = $endpoints['userinfo_endpoint'];
        }

        return true;
    }

    /**
     * @throws GuzzleException
     */
    private function getMultiUrl(string $urls, string $token = ''): array
    {
        $urlList = explode(',', $urls);
        $httpClient = $this->providerHttp();
        $combinedArray = [];

        if ($token) {
            $httpClient->withToken($token);
        }

        foreach ($urlList as $url) {
            $response = $httpClient->get($url)->throw();
            $urlData = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
            if (is_array($urlData)) {
                $combinedArray = array_merge_recursive($combinedArray, $urlData);
            }
        }

        return $combinedArray;
    }

    private function buildRedirectUrl(): string
    {
        return $this->trimTrailingSlash(BASE_URL).'/oidc/callback';

    }

    /**
     * @throws \Exception
     */
    private function generateState(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * A PKCE code verifier (RFC 7636 4.1): 32 random bytes, base64url encoded (43 characters).
     *
     * @throws \Exception
     */
    private function generateCodeVerifier(): string
    {
        return $this->base64UrlEncode(random_bytes(32));
    }

    /**
     * The S256 code challenge for a PKCE verifier (RFC 7636 4.2).
     */
    private function codeChallengeFor(string $codeVerifier): string
    {
        return $this->base64UrlEncode(hash('sha256', $codeVerifier, true));
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * Verifies the state parameter returned by the OIDC provider against the
     * value stored in the session when the login flow was initiated. The state
     * is consumed (one-time use) regardless of the outcome to prevent replay.
     */
    private function verifyState(string $state): bool
    {
        $storedState = (string) session('oidc.state');
        session()->forget('oidc.state');

        return $storedState !== '' && hash_equals($storedState, $state);
    }

    private function decodeBase64Url(string $value): string
    {
        return base64_decode(strtr($value, '-_', '+/'));
    }

    /**
     * @throws HttpResponseException
     */
    private function displayError(string $translationKey, string ...$values): void
    {

        throw new \RuntimeException(sprintf($this->language->__($translationKey), ...$values));
    }
}
