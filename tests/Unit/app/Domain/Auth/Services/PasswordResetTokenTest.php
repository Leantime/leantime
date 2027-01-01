<?php

namespace Unit\app\Domain\Auth\Services;

use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use Leantime\Core\Configuration\Environment as EnvironmentCore;
use Leantime\Core\Http\TrustedAppUrl;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Mailer as MailerCore;
use Leantime\Domain\Auth\Repositories\AccessTokenRepository;
use Leantime\Domain\Auth\Repositories\Auth as AuthRepository;
use Leantime\Domain\Auth\Services\Auth as AuthService;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Users\Repositories\Users as UserRepository;
use Unit\TestCase;

/**
 * Password reset tokens must be unguessable and must never be stored in a usable form:
 * the emailed token comes from the CSPRNG and only its sha256 hash reaches the database,
 * so every lookup (validate + change) hashes the incoming token first.
 */
final class PasswordResetTokenTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private function trustAppUrl(?string $trustedUrl): void
    {
        app()->instance(TrustedAppUrl::class, $this->make(TrustedAppUrl::class, ['get' => fn (): ?string => $trustedUrl]));
    }

    private function captureMail(array &$sentHtml): void
    {
        app()->instance(MailerCore::class, $this->make(MailerCore::class, [
            'setContext' => fn (): null => null,
            'setSubject' => fn (): null => null,
            'setHtml' => function ($html) use (&$sentHtml): void {
                $sentHtml[] = $html;
            },
            'sendMail' => fn (): bool => true,
        ]));
    }

    private function makeService(AuthRepository $authRepo, ?UserRepository $userRepo = null): AuthService
    {
        return new AuthService(
            $this->make(EnvironmentCore::class),
            $this->make(SessionManager::class),
            $this->make(LanguageCore::class, ['__' => fn (string $index): string => '%s']),
            $this->make(SettingRepository::class),
            $authRepo,
            $userRepo ?? $this->make(UserRepository::class),
            $this->make(AccessTokenRepository::class),
        );
    }

    public function test_reset_email_carries_random_token_and_only_its_hash_is_stored(): void
    {
        $storedHashes = [];
        $authRepo = $this->make(AuthRepository::class, [
            'setPWResetLink' => function (int $userId, string $resetLink) use (&$storedHashes): bool {
                $storedHashes[] = $resetLink;

                return true;
            },
        ]);
        $userRepo = $this->make(UserRepository::class, [
            'getUserByEmail' => fn (): array => ['id' => 3, 'username' => 'jane@example.com', 'pwResetCount' => 0],
        ]);

        $sentHtml = [];
        $this->captureMail($sentHtml);
        $this->trustAppUrl('https://pm.example.com');

        $service = $this->makeService($authRepo, $userRepo);

        $this->assertTrue($service->generateLinkAndSendEmail('jane@example.com'));
        $this->assertTrue($service->generateLinkAndSendEmail('jane@example.com'));

        $tokens = array_map(function (string $html): string {
            $this->assertMatchesRegularExpression('#href="https://pm\.example\.com/auth/resetPw/([0-9a-f]{64})"#', $html);
            preg_match('#/auth/resetPw/([0-9a-f]{64})"#', $html, $match);

            return $match[1];
        }, $sentHtml);

        $this->assertNotSame($tokens[0], $tokens[1], 'each reset request mints a fresh token');

        foreach ($tokens as $i => $token) {
            $this->assertSame(hash('sha256', $token), $storedHashes[$i], 'the database only ever sees the hash');
            $this->assertNotSame($token, $storedHashes[$i]);
        }
    }

    public function test_the_reset_uses_the_id_and_address_of_the_account(): void
    {
        $reset = $sentTo = null;
        app()->instance(MailerCore::class, $this->make(MailerCore::class, [
            'setContext' => fn (): null => null,
            'setSubject' => fn (): null => null,
            'setHtml' => fn (): null => null,
            'sendMail' => function (array $to) use (&$sentTo): bool {
                $sentTo = $to;

                return true;
            },
        ]));
        $this->trustAppUrl('https://pm.example.com');

        $authRepo = $this->make(AuthRepository::class, [
            'setPWResetLink' => function (int $userId) use (&$reset): bool {
                $reset = $userId;

                return true;
            },
        ]);
        $userRepo = $this->make(UserRepository::class, [
            'getUserByEmail' => fn (): array => ['id' => 3, 'username' => 'jane@example.com', 'pwResetCount' => 0],
        ]);

        $this->assertTrue($this->makeService($authRepo, $userRepo)->generateLinkAndSendEmail('Jane@Example.com'));
        $this->assertSame(['jane@example.com'], $sentTo);
        $this->assertSame(3, $reset);
    }

    public function test_reset_link_uses_the_trusted_url_even_when_the_request_host_differs(): void
    {
        app()->instance('request', Request::create('http://evil.attacker.test/auth/resetPw', 'POST'));

        $sentHtml = [];
        $this->captureMail($sentHtml);
        $this->trustAppUrl('https://pm.example.com');

        $authRepo = $this->make(AuthRepository::class, ['setPWResetLink' => fn (): bool => true]);
        $userRepo = $this->make(UserRepository::class, [
            'getUserByEmail' => fn (): array => ['id' => 3, 'username' => 'jane@example.com', 'pwResetCount' => 0],
        ]);

        $this->assertTrue($this->makeService($authRepo, $userRepo)->generateLinkAndSendEmail('jane@example.com'));

        $this->assertCount(1, $sentHtml);
        $this->assertStringContainsString('https://pm.example.com/auth/resetPw/', $sentHtml[0]);
        $this->assertStringNotContainsString('evil.attacker.test', $sentHtml[0]);
    }

    public function test_no_reset_email_and_no_token_without_a_trusted_url(): void
    {
        app()->instance('request', Request::create('http://evil.attacker.test/auth/resetPw', 'POST'));

        $sentHtml = [];
        $this->captureMail($sentHtml);
        $this->trustAppUrl(null);

        $authRepo = $this->make(AuthRepository::class, [
            'setPWResetLink' => function (): void {
                $this->fail('no reset token may be minted when the link cannot be trusted');
            },
        ]);
        $userRepo = $this->make(UserRepository::class, [
            'getUserByEmail' => fn (): array => ['id' => 3, 'username' => 'jane@example.com', 'pwResetCount' => 0],
        ]);

        $this->assertFalse($this->makeService($authRepo, $userRepo)->generateLinkAndSendEmail('jane@example.com'));
        $this->assertSame([], $sentHtml);
    }

    public function test_validate_and_change_look_up_the_hash_of_the_token(): void
    {
        $lookedUp = [];
        $authRepo = $this->make(AuthRepository::class, [
            'validateResetLink' => function (string $hash) use (&$lookedUp): bool {
                $lookedUp[] = $hash;

                return true;
            },
            'changePW' => function (string $password, string $hash) use (&$lookedUp): bool {
                $lookedUp[] = $hash;

                return true;
            },
        ]);

        $service = $this->makeService($authRepo);

        $this->assertTrue($service->validateResetLink('plain-token'));
        $this->assertTrue($service->changePw('StrongPass1!', 'plain-token'));

        $this->assertSame([hash('sha256', 'plain-token'), hash('sha256', 'plain-token')], $lookedUp);
    }

    public function test_empty_token_never_reaches_the_repository(): void
    {
        $authRepo = $this->make(AuthRepository::class, [
            'validateResetLink' => function (): void {
                $this->fail('empty token must not be looked up');
            },
            'changePW' => function (): void {
                $this->fail('empty token must not be looked up');
            },
        ]);

        $service = $this->makeService($authRepo);

        $this->assertFalse($service->validateResetLink(''));
        $this->assertFalse($service->changePw('StrongPass1!', ''));
    }
}
