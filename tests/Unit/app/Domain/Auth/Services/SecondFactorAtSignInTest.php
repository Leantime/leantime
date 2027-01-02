<?php

namespace Unit\app\Domain\Auth\Services;

use Leantime\Core\Configuration\Environment as EnvironmentCore;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\Http\TrustedAppUrl;
use Leantime\Core\Language as LanguageCore;
use Leantime\Domain\Auth\Events\LoginSucceeded;
use Leantime\Domain\Auth\Repositories\AccessTokenRepository;
use Leantime\Domain\Auth\Repositories\Auth as AuthRepository;
use Leantime\Domain\Auth\Services\Auth as AuthService;
use Leantime\Domain\Ldap\Services\Ldap;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Users\Repositories\Users as UserRepository;
use Unit\TestCase;

/**
 * Which sign-ins still owe Leantime's two-factor code: a password and LDAP do, single sign-on
 * doesn't, for the same account.
 */
final class SecondFactorAtSignInTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<int, string> methods reported by LoginSucceeded */
    private array $reported = [];

    /** @var array<int, mixed> roles passed to learnFromAdminLogin() */
    private array $learnedRoles = [];

    private array $savedListeners;

    private int $savedListenersVersion;

    protected function setUp(): void
    {
        parent::setUp();

        session()->flush();
        $this->reported = [];
        $this->learnedRoles = [];

        $registry = new \ReflectionProperty(EventDispatcher::class, 'eventRegistry');
        $this->savedListeners = $registry->getValue();
        $this->savedListenersVersion = (new \ReflectionProperty(EventDispatcher::class, 'eventRegistryVersion'))->getValue();
        EventDispatcher::add_event_listener(LoginSucceeded::class, function (LoginSucceeded $event): void {
            $this->reported[] = $event->method;
        });

        app()->instance(TrustedAppUrl::class, $this->make(TrustedAppUrl::class, [
            'learnFromAdminLogin' => function (mixed $role): void {
                $this->learnedRoles[] = $role;
            },
        ]));
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(EventDispatcher::class, 'eventRegistry'))->setValue(null, $this->savedListeners);
        (new \ReflectionProperty(EventDispatcher::class, 'eventRegistryVersion'))->setValue(null, $this->savedListenersVersion);

        parent::tearDown();
    }

    private function user(): array
    {
        return [
            'id' => 5, 'firstname' => 'Ada', 'username' => 'ada@example.com', 'role' => 50,
            'password' => '$2y$hash', 'twoFAEnabled' => 1, 'twoFASecret' => 'SEED',
        ];
    }

    private function service(bool $useLdap = false): AuthService
    {
        $service = new AuthService(
            $this->make(EnvironmentCore::class, ['useLdap' => $useLdap]),
            app('session'),
            $this->make(LanguageCore::class),
            $this->make(SettingRepository::class),
            $this->make(AuthRepository::class, [
                'updateUserSession' => fn (): true => true,
                'invalidateSession' => fn (): true => true,
                'getUserByLogin' => fn (): array => $this->user(),
            ]),
            $this->make(UserRepository::class, [
                'getUserByEmail' => fn (): array => $this->user() + ['status' => 'a'],
                'getUser' => fn (): array => $this->user() + ['status' => 'a'],
                'editUser' => fn (): true => true,
            ]),
            $this->make(AccessTokenRepository::class),
        );
        // login() hands listeners the service from the container.
        app()->instance(AuthService::class, $service);

        return $service;
    }

    public function test_a_password_sign_in_still_owes_the_code(): void
    {
        $this->assertTrue($this->service()->login('ada@example.com', 'secret'));

        $this->assertFalse(session('userdata.twoFAVerified'));
        $this->assertSame([], $this->reported, 'reported once the code is entered');
        $this->assertSame([], $this->learnedRoles);
    }

    public function test_an_ldap_sign_in_still_owes_the_code(): void
    {
        if (! extension_loaded('ldap')) {
            $this->markTestSkipped('login() only tries LDAP with the ldap extension');
        }

        app()->instance(Ldap::class, $this->make(Ldap::class, [
            'connect' => fn (): true => true,
            'bind' => fn (): true => true,
            'getEmail' => fn (): string => 'ada@example.com',
            'getSingleUser' => fn (): array => ['user' => 'ada@example.com', 'firstname' => 'Ada', 'lastname' => '', 'phone' => '', 'department' => '', 'jobTitle' => '', 'jobLevel' => '', 'role' => 50],
        ]));

        $this->assertTrue($this->service(useLdap: true)->login('ada', 'secret'));

        // External, but a password: isExternalAuth must not stand in for single sign-on.
        $this->assertTrue(session('userdata.isExternalAuth'));
        $this->assertFalse(session('userdata.twoFAVerified'));
        $this->assertSame([], $this->reported);
    }

    public function test_single_sign_on_completes_the_sign_in(): void
    {
        $service = $this->service();
        $service->setUserSession($this->user(), false, true);
        $service->learnTrustedAppUrl($this->user());
        $service->dispatchLoginSucceeded($this->user(), 'oidc');

        $this->assertTrue(session('userdata.twoFAVerified'));
        $this->assertSame(['oidc'], $this->reported);
        $this->assertFalse(session()->has('auth.pendingLoginMethod'));
        $this->assertSame([50], $this->learnedRoles);
    }

    public function test_a_password_sign_in_after_single_sign_on_owes_the_code_again(): void
    {
        $service = $this->service();
        $service->setUserSession($this->user(), false, true);

        $service->login('ada@example.com', 'secret');

        $this->assertFalse(session('userdata.twoFAVerified'), 'the earlier sign-in must not carry over');
        $this->assertSame([], $this->reported);
    }

    public function test_single_sign_on_renews_a_session_that_was_waiting_for_the_code(): void
    {
        $service = $this->service();
        $service->login('ada@example.com', 'secret');
        $waiting = session()->getId();

        $service->setUserSession($this->user(), false, true);

        $this->assertNotSame($waiting, session()->getId());
        $this->assertTrue(session('userdata.twoFAVerified'));
    }

    public function test_refreshing_a_completed_session_keeps_its_id(): void
    {
        $service = $this->service();
        $service->setUserSession($this->user(), false, true);
        $completed = session()->getId();

        $service->setUserSession($this->user(), secondFactorSatisfied: true);

        $this->assertSame($completed, session()->getId());
    }

    /**
     * After the full import the same person has another id. Nothing of the old session may stay, and a
     * second factor that was still owed stays owed.
     *
     * @dataProvider secondFactor
     */
    public function test_going_on_as_the_new_account_keeps_only_the_second_factor(bool $passed): void
    {
        session(['userdata' => ['id' => 1, 'twoFAVerified' => $passed, 'isExternalAuth' => false], 'currentProject' => 3, 'lastTicketView' => 'kanban']);
        $service = $this->service();
        $oldSession = session()->getId();

        $this->assertTrue($service->continueAs(5));

        $this->assertSame([5, $passed], [(int) session('userdata.id'), (bool) session('userdata.twoFAVerified')]);
        $this->assertFalse(session()->has('currentProject') || session()->has('lastTicketView'));
        $this->assertNotSame($oldSession, session()->getId());
    }

    /** @return array<string, array{bool}> */
    public static function secondFactor(): array
    {
        return ['passed' => [true], 'still owed' => [false]];
    }

    public function test_going_on_as_nobody_signs_out(): void
    {
        session(['userdata' => ['id' => 1, 'twoFAVerified' => true]]);
        $service = $this->service();
        $service->userRepo = $this->make(UserRepository::class, ['getUser' => fn () => false]);

        $this->assertFalse($service->continueAs(5));
        $this->assertNull(session('userdata.id'));
    }
}
