<?php

namespace Tests\Unit\app\Domain\Oidc\Services;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Language;
use Leantime\Domain\Auth\Services\Auth as AuthService;
use Leantime\Domain\Oidc\Services\Oidc;
use Leantime\Domain\Users\Repositories\Users as UserRepository;

/**
 * Providers may send the email and names only from the userinfo endpoint, not in the id_token
 * (#4333). Nextcloud and Authelia do by default, and sign-in failed with "Unable to read email".
 *
 * Runs the whole callback with a signed id_token and a faked provider.
 */
final class OidcUserInfoClaimsTest extends \Unit\TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const COMPLETE = ['email' => 'ada@example.com', 'given_name' => 'Ada', 'family_name' => 'Lovelace'];

    private ?string $lookedUpEmail = null;

    private ?array $savedUser = null;

    /**
     * Signs in with these claims in the id_token and this answer from the userinfo endpoint.
     *
     * @param  array<string, string>  $overrides  settings that differ from the usual ones
     */
    private function signIn(array $idTokenClaims, mixed $userInfoResponse, array $overrides = []): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

        $settings = $overrides + [
            'oidcProviderUrl' => 'https://idp.example.com',
            'oidcClientId' => 'leantime-client',
            'oidcAuthUrl' => 'https://idp.example.com/authorize',
            'oidcTokenUrl' => 'https://idp.example.com/token',
            'oidcJwksUrl' => 'https://idp.example.com/jwks',
            'oidcUserInfoUrl' => 'https://idp.example.com/userinfo',
            'oidcCertificateString' => openssl_pkey_get_details($key)['key'],
            'oidcFieldEmail' => 'email',
            'oidcFieldFirstName' => 'given_name',
            'oidcFieldLastName' => 'family_name',
        ];

        $oidc = new Oidc(
            $this->make(Environment::class, ['get' => fn ($name, $default = null) => $settings[$name] ?? $default]),
            $this->make(Language::class, ['__' => fn (string $index): string => $index]),
            $this->make(AuthService::class, [
                'setUserSession' => fn (): null => null,
                'learnTrustedAppUrl' => fn (): null => null,
                'dispatchLoginSucceeded' => fn (): null => null,
            ]),
            $this->make(UserRepository::class, [
                'getUserByEmail' => function (string $email): array {
                    $this->lookedUpEmail = $email;

                    return [
                        'id' => 7, 'username' => $email, 'firstname' => '', 'lastname' => '', 'phone' => '',
                        'jobTitle' => '', 'jobLevel' => '', 'department' => '', 'role' => 20, 'status' => 'a',
                    ];
                },
                'editUser' => function (array $user): bool {
                    $this->savedUser = $user;

                    return true;
                },
            ]),
        );

        $oidc->buildLoginUrl();

        $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $token = $encode(json_encode(['alg' => 'RS256', 'kid' => 'test'])).'.'.$encode(json_encode($idTokenClaims + [
            'iss' => 'https://idp.example.com',
            'aud' => 'leantime-client',
            'sub' => 'ada',
            'iat' => time(),
            'exp' => time() + 300,
            'nonce' => session('oidc.nonce'),
        ]));
        openssl_sign($token, $signature, $key, OPENSSL_ALGO_SHA256);

        Http::fake([
            'https://idp.example.com/token' => Http::response(['id_token' => $token.'.'.$encode($signature), 'access_token' => 'the-access-token']),
            'https://idp.example.com/userinfo*' => $userInfoResponse,
        ]);

        $oidc->callback('the-code', session('oidc.state'));
    }

    private function assertRefused(string $error, array $idTokenClaims, mixed $userInfoResponse): void
    {
        try {
            $this->signIn($idTokenClaims, $userInfoResponse);
            $this->fail('The sign-in must be refused');
        } catch (\RuntimeException $e) {
            $this->assertSame($error, $e->getMessage());
        }

        $this->assertNull($this->lookedUpEmail);
    }

    public function test_email_and_names_missing_from_the_id_token_come_from_userinfo(): void
    {
        $this->signIn([], Http::response(['sub' => 'ada', 'email_verified' => true] + self::COMPLETE));

        $this->assertSame('ada@example.com', $this->lookedUpEmail);
        $this->assertSame('Ada', $this->savedUser['firstname']);
        $this->assertSame('Lovelace', $this->savedUser['lastname']);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://idp.example.com/userinfo'
            && $request->hasHeader('Authorization', 'Bearer the-access-token'));
    }

    public function test_a_complete_id_token_does_not_ask_userinfo(): void
    {
        $this->signIn(self::COMPLETE, Http::response([], 500));

        $this->assertSame('ada@example.com', $this->lookedUpEmail);
        Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://idp.example.com/userinfo');
    }

    public function test_id_token_values_win_over_userinfo(): void
    {
        $this->signIn(
            ['email' => 'ada@example.com', 'given_name' => ''],
            Http::response(['sub' => 'ada', 'email' => 'other@example.com', 'email_verified' => false, 'given_name' => 'Ada']),
        );

        $this->assertSame('ada@example.com', $this->lookedUpEmail);
        $this->assertSame('Ada', $this->savedUser['firstname']);
    }

    public function test_userinfo_about_someone_else_is_ignored(): void
    {
        $this->assertRefused('oidc.error.emailUnavailable', [], Http::response(['sub' => 'eve'] + self::COMPLETE));
    }

    public function test_userinfo_without_a_subject_is_ignored(): void
    {
        $this->assertRefused('oidc.error.emailUnavailable', [], Http::response(self::COMPLETE));
    }

    public function test_an_unverified_email_from_userinfo_is_refused_whatever_the_id_token_says(): void
    {
        $this->assertRefused(
            'oidc.error.emailNotVerified',
            ['email_verified' => true],
            Http::response(['sub' => 'ada', 'email_verified' => false] + self::COMPLETE),
        );
    }

    public function test_a_verified_email_from_userinfo_is_accepted_whatever_the_id_token_says(): void
    {
        $this->signIn(['email_verified' => false], Http::response(['sub' => 'ada', 'email_verified' => true] + self::COMPLETE));

        $this->assertSame('ada@example.com', $this->lookedUpEmail);
    }

    public function test_nested_fields_are_filled_in_one_by_one(): void
    {
        $this->signIn(
            ['profile' => ['given_name' => 'Ada']],
            Http::response(['sub' => 'ada', 'profile' => ['email' => 'ada@example.com', 'given_name' => 'Other', 'family_name' => 'Lovelace']]),
            ['oidcFieldEmail' => 'profile.email', 'oidcFieldFirstName' => 'profile.given_name', 'oidcFieldLastName' => 'profile.family_name'],
        );

        $this->assertSame('ada@example.com', $this->lookedUpEmail);
        $this->assertSame('Ada', $this->savedUser['firstname']);
        $this->assertSame('Lovelace', $this->savedUser['lastname']);
    }

    public function test_several_userinfo_urls_are_checked_and_used_one_by_one(): void
    {
        $this->signIn(
            [],
            Http::sequence()
                ->push(['sub' => 'eve', 'email' => 'eve@example.com'])
                ->push(['sub' => 'ada', 'email' => 'ada@example.com', 'email_verified' => true])
                ->push(['sub' => 'ada', 'email_verified' => false, 'given_name' => 'Ada', 'family_name' => 'Lovelace']),
            ['oidcUserInfoUrl' => 'https://idp.example.com/userinfo1,https://idp.example.com/userinfo2,https://idp.example.com/userinfo3'],
        );

        $this->assertSame('ada@example.com', $this->lookedUpEmail);
        $this->assertSame('Ada', $this->savedUser['firstname']);
        $this->assertSame('Lovelace', $this->savedUser['lastname']);
    }

    public function test_a_userinfo_error_is_logged_without_the_response(): void
    {
        Log::spy();

        $this->signIn(['email' => 'ada@example.com'], Http::response('{"phone":"555-0100"}', 500));

        Log::shouldHaveReceived('error')->once()->with('OIDC: could not read the userinfo endpoint: HTTP 500');
    }

    public function test_a_failing_userinfo_endpoint_does_not_stop_a_sign_in_that_has_the_email(): void
    {
        $this->signIn(['email' => 'ada@example.com'], Http::response('down', 503));

        $this->assertSame('ada@example.com', $this->lookedUpEmail);
    }
}
