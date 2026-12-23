<?php

namespace Tests\Unit\app\Domain\Oidc\Services;

use Leantime\Core\Configuration\Environment;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\Language;
use Leantime\Domain\Auth\Services\Auth as AuthService;
use Leantime\Domain\Oidc\Events\OidcSignInFilter;
use Leantime\Domain\Oidc\Services\Oidc;
use Leantime\Domain\Oidc\Services\OidcMobileCode;
use Leantime\Domain\Users\Repositories\Users as UserRepository;

/**
 * An OIDC login must not get past an account an admin deactivated in Leantime.
 *
 * The lookup only found active accounts, so a deactivated user looked new: with user creation on,
 * the login inserted the account again, failed on the unique username and showed the database
 * error on the login page.
 */
final class OidcLoginAccountStatusTest extends \Unit\TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<int, mixed> arguments of the last setUserSession() call */
    private array $sessionArguments = [];

    private function oidc(array $row, array &$writes, int &$sessionsStarted, bool $known = true): Oidc
    {
        $settings = [
            'oidcProviderUrl' => 'https://idp.example.com',
            'oidcClientId' => 'leantime-client',
            'oidcFieldEmail' => 'email',
            'oidcCreateUser' => true,
        ];

        $config = $this->make(Environment::class, [
            'get' => fn ($key, $default = null) => $settings[$key] ?? $default,
        ]);

        $userRepo = $this->make(UserRepository::class, [
            'getUserByEmail' => fn (string $email, string $status = 'a'): bool|array => ! $known || $status === 'a' && strtolower($row['status']) !== 'a' ? false : $row,
            'addUser' => function () use (&$writes, $known): string|false {
                $writes[] = 'addUser';

                return $known ? '99' : false;
            },
            'editUser' => function () use (&$writes): bool {
                $writes[] = 'editUser';

                return true;
            },
        ]);

        $authService = $this->make(AuthService::class, [
            'setUserSession' => function (...$arguments) use (&$sessionsStarted): void {
                $this->sessionArguments = $arguments;
                $sessionsStarted++;
            },
            'learnTrustedAppUrl' => fn (): null => null,
            'dispatchLoginSucceeded' => fn (): null => null,
        ]);

        return new Oidc(
            $config,
            $this->make(Language::class, ['__' => fn (string $index): string => $index]),
            $authService,
            $userRepo,
        );
    }

    private function login(Oidc $oidc, array $userInfo): mixed
    {
        $login = new \ReflectionMethod(Oidc::class, 'login');

        return $login->invoke($oidc, $userInfo);
    }

    private function row(string $status): array
    {
        return [
            'id' => 7,
            'username' => 'ada@example.com',
            'firstname' => 'Ada',
            'lastname' => '',
            'phone' => '',
            'jobTitle' => '',
            'jobLevel' => '',
            'department' => '',
            'role' => 20,
            'status' => $status,
        ];
    }

    public static function inactiveStatuses(): array
    {
        return [
            'deactivated' => [''],
            'deactivated (0)' => ['0'],
            'invited, not accepted yet' => ['i'],
        ];
    }

    /**
     * @dataProvider inactiveStatuses
     */
    public function test_oidc_login_refuses_an_account_that_is_not_active(string $status): void
    {
        $writes = [];
        $sessionsStarted = 0;
        $oidc = $this->oidc($this->row($status), $writes, $sessionsStarted);

        try {
            $this->login($oidc, ['email' => 'ada@example.com', 'email_verified' => true]);
            $this->fail('An account that is not active must not sign in');
        } catch (\RuntimeException $e) {
            $this->assertSame('oidc.error.userInactive', $e->getMessage());
        }

        $this->assertSame([], $writes, 'The account must be neither created again nor updated');
        $this->assertSame(0, $sessionsStarted);
    }

    public function test_oidc_login_says_so_when_no_account_can_be_added(): void
    {
        $writes = [];
        $sessionsStarted = 0;
        $oidc = $this->oidc($this->row('a'), $writes, $sessionsStarted, known: false);

        try {
            $this->login($oidc, ['email' => 'ada@example.com', 'email_verified' => true]);
            $this->fail('There is no account to sign in to');
        } catch (\RuntimeException $e) {
            $this->assertSame('oidc.error.accountNotFound', $e->getMessage());
        }

        $this->assertSame(['addUser'], $writes);
        $this->assertSame(0, $sessionsStarted);
    }

    public function test_oidc_login_still_signs_in_an_active_account(): void
    {
        $writes = [];
        $sessionsStarted = 0;
        $oidc = $this->oidc($this->row('a'), $writes, $sessionsStarted);

        $this->login($oidc, ['email' => 'ada@example.com', 'email_verified' => true]);

        $this->assertSame(['editUser'], $writes);
        $this->assertSame(1, $sessionsStarted);
        $this->assertTrue($this->sessionArguments[2] ?? false, 'single sign-on does not owe the two-factor code');
    }

    public function test_the_app_gets_a_code_that_does_not_owe_the_second_factor(): void
    {
        $writes = [];
        $sessionsStarted = 0;
        $oidc = $this->oidc($this->row('a'), $writes, $sessionsStarted);
        session(['oidc.mobile' => true, 'oidc.mobileRedirect' => 'leantime://oidc-callback', 'oidc.mobileChallenge' => 'challenge']);

        $location = $this->login($oidc, ['email' => 'ada@example.com', 'email_verified' => true])->headers->get('Location');

        parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);
        $data = app(OidcMobileCode::class)->peekCode($query['code'] ?? '');
        $this->assertSame(7, $data['userId'] ?? null);
        $this->assertTrue($data['secondFactorSatisfied']);
    }

    public function test_a_sign_in_rule_can_refuse_before_the_account_is_touched(): void
    {
        $writes = [];
        $sessionsStarted = 0;
        $oidc = $this->oidc($this->row('a'), $writes, $sessionsStarted);

        $registry = new \ReflectionProperty(EventDispatcher::class, 'filterRegistry');
        $version = new \ReflectionProperty(EventDispatcher::class, 'filterRegistryVersion');
        $savedRegistry = $registry->getValue();
        $savedVersion = $version->getValue();

        // e.g. AdvancedAuth's "Restrict to specific domain"
        EventDispatcher::add_filter_listener(
            OidcSignInFilter::class,
            fn (?string $refusal, OidcSignInFilter $filter): ?string => $filter->email === 'ada@example.com' ? 'Not an allowed domain' : $refusal
        );

        try {
            $this->login($oidc, ['email' => 'ada@example.com', 'email_verified' => true]);
            $this->fail('A refused sign-in must not continue');
        } catch (\RuntimeException $e) {
            $this->assertSame('Not an allowed domain', $e->getMessage());
        } finally {
            $registry->setValue(null, $savedRegistry);
            $version->setValue(null, $savedVersion);
        }

        $this->assertSame([], $writes);
        $this->assertSame(0, $sessionsStarted);
    }
}
