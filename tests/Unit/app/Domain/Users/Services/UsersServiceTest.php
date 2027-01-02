<?php

namespace Unit\app\Domain\Users\Services;

use Illuminate\Support\Facades\Log;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Support\Avatarcreator;
use Leantime\Core\UI\Theme as ThemeCore;
use Leantime\Domain\Auth\Services\Auth as AuthService;
use Leantime\Domain\Clients\Permissions\ClientsPermissions;
use Leantime\Domain\Clients\Repositories\Clients as ClientRepository;
use Leantime\Domain\Files\Services\Files;
use Leantime\Domain\Projects\Repositories\Projects as ProjectRepository;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Setting\Services\Setting as SettingService;
use Leantime\Domain\Users\Exceptions\WebhookSettingNotSavedException;
use Leantime\Domain\Users\Repositories\Users as UserRepository;
use Leantime\Domain\Users\Services\Users as UserService;
use Unit\TestCase;

/**
 * Unit tests for the Users service helpers extracted during the
 * thin-controller refactor (saveModalDismissal).
 */
final class UsersServiceTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /**
     * Builds a real Users service with mocked dependencies, injecting the
     * provided (stubbed) repository so we can observe persistence calls.
     * Optional overrides let individual tests swap in stubbed collaborators.
     *
     * @param  array<string, mixed>  $overrides  Keyed by dependency short name.
     */
    private function makeService(UserRepository $userRepo, array $overrides = []): UserService
    {
        return new UserService(
            $userRepo,
            $overrides['language'] ?? $this->make(LanguageCore::class),
            $overrides['projectRepository'] ?? $this->make(ProjectRepository::class),
            $overrides['clientRepo'] ?? $this->make(ClientRepository::class),
            $overrides['authService'] ?? $this->make(AuthService::class),
            $overrides['fileService'] ?? $this->make(Files::class),
            $overrides['avatarcreator'] ?? $this->make(Avatarcreator::class),
            $overrides['settingsService'] ?? $this->make(SettingService::class),
            $overrides['themeCore'] ?? $this->make(ThemeCore::class),
            $overrides['projectService'] ?? $this->make(ProjectService::class),
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

        session(['userdata.id' => 1]);
        session()->forget('usersettings');
    }

    public function test_session_only_dismissal_records_session_without_persisting(): void
    {
        $persistCalls = 0;
        $repo = $this->make(UserRepository::class, [
            'patchUser' => function () use (&$persistCalls): bool {
                $persistCalls++;

                return true;
            },
        ]);

        $result = $this->makeService($repo)->saveModalDismissal('welcomeModal', false);

        $this->assertTrue($result);
        $this->assertSame(1, session('usersettings.modals.welcomeModal'));
        $this->assertSame(0, $persistCalls, 'A non-permanent dismissal must not touch the repository');
    }

    public function test_permanent_dismissal_persists_to_user_settings(): void
    {
        $persistCalls = 0;
        $repo = $this->make(UserRepository::class, [
            'patchUser' => function ($id, $params) use (&$persistCalls): bool {
                $persistCalls++;

                // The service must persist the serialized usersettings blob.
                $this->assertArrayHasKey('settings', $params);

                return true;
            },
        ]);

        $result = $this->makeService($repo)->saveModalDismissal('welcomeModal', true);

        $this->assertTrue($result);
        $this->assertSame('1', session('usersettings.modals.welcomeModal'));
        $this->assertSame(1, $persistCalls, 'A permanent dismissal must persist via the repository');
    }

    public function test_get_user_project_ids_flattens_relation_rows(): void
    {
        $repo = $this->make(UserRepository::class);
        $projectService = $this->make(ProjectService::class, [
            'getUserProjectRelation' => fn (): array => [
                ['projectId' => 5],
                ['projectId' => 9],
                ['projectId' => 12],
            ],
        ]);

        $ids = $this->makeService($repo, ['projectService' => $projectService])->getUserProjectIds(3);

        $this->assertSame([5, 9, 12], $ids);
    }

    public function test_validate_user_update_rejects_empty_username(): void
    {
        $repo = $this->make(UserRepository::class);
        $service = $this->makeService($repo);

        $result = $service->validateUserUpdate(
            ['user' => ''],
            ['username' => 'old@example.com'],
            7,
            []
        );

        $this->assertSame('passwords_dont_match', $result);
    }

    public function test_validate_user_update_rejects_invalid_email(): void
    {
        $repo = $this->make(UserRepository::class);
        $service = $this->makeService($repo);

        $result = $service->validateUserUpdate(
            ['user' => 'not-an-email'],
            ['username' => 'old@example.com'],
            7,
            []
        );

        $this->assertSame('no_valid_email', $result);
    }

    public function test_validate_user_update_rejects_taken_email_on_change(): void
    {
        $repo = $this->make(UserRepository::class, [
            'usernameExist' => fn (): bool => true,
        ]);
        $service = $this->makeService($repo);

        $result = $service->validateUserUpdate(
            ['user' => 'new@example.com'],
            ['username' => 'old@example.com'],
            7,
            []
        );

        $this->assertSame('user_exists', $result);
    }

    public function test_validate_user_update_passes_for_unchanged_valid_email(): void
    {
        $repo = $this->make(UserRepository::class, [
            'usernameExist' => fn (): bool => true,
        ]);
        $service = $this->makeService($repo);

        // Email unchanged, so usernameExist must NOT block it.
        $result = $service->validateUserUpdate(
            ['user' => 'same@example.com'],
            ['username' => 'same@example.com'],
            7,
            []
        );

        $this->assertSame('valid', $result);
    }

    public function test_invite_new_user_rejects_invalid_email(): void
    {
        $repo = $this->make(UserRepository::class, [
            'usernameExist' => fn (): bool => false,
        ]);
        $service = $this->makeService($repo);

        $result = $service->inviteNewUser(
            ['user' => 'nope'],
            sessionClientId: null,
            staysInOwnClient: false
        );

        $this->assertSame('no_valid_email', $result);
    }

    public function test_invite_new_user_rejects_existing_user(): void
    {
        $repo = $this->make(UserRepository::class, [
            'usernameExist' => fn (): bool => true,
        ]);
        $service = $this->makeService($repo);

        $result = $service->inviteNewUser(
            ['user' => 'taken@example.com'],
            sessionClientId: null,
            staysInOwnClient: false
        );

        $this->assertSame('user_exists', $result);
    }

    public function test_change_own_password_rejects_wrong_current_password(): void
    {
        $repo = $this->make(UserRepository::class, [
            'getUser' => fn (): array => [
                'id' => 1,
                'password' => password_hash('correct-horse', PASSWORD_DEFAULT),
                'firstname' => 'A',
                'lastname' => 'B',
                'username' => 'a@b.com',
                'phone' => '',
                'notifications' => 1,
                'twoFAEnabled' => 0,
            ],
        ]);
        $service = $this->makeService($repo);

        $result = $service->changeOwnPassword(1, 'wrong', 'NewPass1!', 'NewPass1!');

        $this->assertSame('previous_password_incorrect', $result);
    }

    public function test_change_own_password_rejects_mismatched_confirmation(): void
    {
        $repo = $this->make(UserRepository::class, [
            'getUser' => fn (): array => [
                'id' => 1,
                'password' => password_hash('correct-horse', PASSWORD_DEFAULT),
                'firstname' => 'A',
                'lastname' => 'B',
                'username' => 'a@b.com',
                'phone' => '',
                'notifications' => 1,
                'twoFAEnabled' => 0,
            ],
        ]);
        $service = $this->makeService($repo);

        $result = $service->changeOwnPassword(1, 'correct-horse', 'NewPass1!', 'Different1!');

        $this->assertSame('passwords_dont_match', $result);
    }

    public function test_change_own_password_persists_on_success(): void
    {
        $savedValues = null;
        $repo = $this->make(UserRepository::class, [
            'getUser' => fn (): array => [
                'id' => 1,
                'password' => password_hash('correct-horse', PASSWORD_DEFAULT),
                'firstname' => 'A',
                'lastname' => 'B',
                'username' => 'a@b.com',
                'phone' => '',
                'notifications' => 1,
                'twoFAEnabled' => 0,
            ],
            'editOwn' => function ($values) use (&$savedValues): bool {
                $savedValues = $values;

                return true;
            },
        ]);
        $service = $this->makeService($repo);

        $result = $service->changeOwnPassword(1, 'correct-horse', 'NewPass1!', 'NewPass1!');

        $this->assertSame('success', $result);
        $this->assertSame('NewPass1!', $savedValues['password']);
    }

    public function test_save_own_profile_clears_an_emptied_field_and_keeps_one_that_was_not_sent(): void
    {
        $saved = [];
        $repo = $this->make(UserRepository::class, [
            'getUser' => fn (): array => [
                'id' => 1,
                'firstname' => 'Ada',
                'lastname' => 'Lee',
                'username' => 'ada@example.com',
                'phone' => '555 0100',
                'notifications' => 1,
                'twoFAEnabled' => 0,
            ],
            'editOwn' => function ($values) use (&$saved): bool {
                $saved[] = $values;

                return true;
            },
        ]);
        $service = $this->makeService($repo, [
            'authService' => $this->make(AuthService::class, ['setUserSession' => fn () => null]),
        ]);

        // An emptied field arrives as null.
        $this->assertSame('success', $service->saveOwnProfile(1, ['firstname' => 'Ada', 'lastname' => null, 'user' => 'ada@example.com', 'phone' => null]));
        $this->assertSame(['', ''], [$saved[0]['lastname'], $saved[0]['phone']]);

        // Nothing sent, as for people who sign in elsewhere: their fields are disabled.
        $this->assertSame('success', $service->saveOwnProfile(1, []));
        $this->assertSame(['Ada', 'Lee', 'ada@example.com', '555 0100'], [$saved[1]['firstname'], $saved[1]['lastname'], $saved[1]['user'], $saved[1]['phone']]);

        $this->assertSame('enter_email', $service->saveOwnProfile(1, ['user' => null]));
        $this->assertCount(2, $saved);
    }

    public function test_save_own_profile_blocks_duplicate_email(): void
    {
        $editCalls = 0;
        $repo = $this->make(UserRepository::class, [
            'getUser' => fn (): array => [
                'id' => 1,
                'firstname' => 'A',
                'lastname' => 'B',
                'username' => 'old@example.com',
                'phone' => '',
                'notifications' => 1,
                'twoFAEnabled' => 0,
            ],
            'usernameExist' => fn (): bool => true,
            'editOwn' => function () use (&$editCalls): bool {
                $editCalls++;

                return true;
            },
        ]);
        $service = $this->makeService($repo);

        $result = $service->saveOwnProfile(1, ['user' => 'taken@example.com']);

        $this->assertSame('user_exists', $result);
        $this->assertSame(0, $editCalls, 'A duplicate email must not be persisted');
    }

    // ---------------------------------------------------------------------
    // searchProjectUsers() — JSON-RPC entry for the @mention autocomplete.
    // ---------------------------------------------------------------------

    public function test_search_project_users_filters_by_query(): void
    {
        session(['userdata' => ['id' => 1], 'currentProject' => 5]);

        $projectRepository = $this->make(ProjectRepository::class, [
            'isUserAssignedToProject' => fn (): bool => true,
            'getProject' => fn (): array => ['psettings' => 'restricted', 'clientId' => 0],
            'getUsersAssignedToProject' => fn (): array => [
                ['id' => 1, 'firstname' => 'Alice'],
                ['id' => 2, 'firstname' => 'Bob'],
            ],
        ]);

        $users = $this->makeService($this->make(UserRepository::class), ['projectRepository' => $projectRepository])
            ->searchProjectUsers(5, 'alice');

        $this->assertCount(1, $users);
        $this->assertSame('Alice', $users[0]['firstname']);
    }

    public function test_search_project_users_returns_empty_without_project_access(): void
    {
        session(['userdata' => ['id' => 1], 'currentProject' => 5]);

        $projectRepository = $this->make(ProjectRepository::class, [
            'isUserAssignedToProject' => fn (): bool => false,
        ]);

        $users = $this->makeService($this->make(UserRepository::class), ['projectRepository' => $projectRepository])
            ->searchProjectUsers(5);

        $this->assertSame([], $users);
    }

    // ---------------------------------------------------------------------
    // Authorization. The company-wide manage-others methods
    // (editUser/updateUser/addUser/getAll/…) gate via the dispatch-time
    // #[RequiresPermission(global: true)] attribute (covered by PermissionEnforcerTest).
    // These two methods authorize in their own body, so they gate on direct calls too.
    // ---------------------------------------------------------------------

    private function denyingPermissions(): PermissionService
    {
        return $this->make(PermissionService::class, [
            'currentUserCan' => fn (): bool => false,
            'authorize' => function (): never {
                throw new AuthorizationException;
            },
        ]);
    }

    private function allowingPermissions(): PermissionService
    {
        return $this->make(PermissionService::class, [
            'currentUserCan' => fn (): bool => true,
            'authorize' => fn (): null => null,
        ]);
    }

    public function test_callers_without_clients_view_only_see_and_invite_within_their_own_client(): void
    {
        session(['userdata.clientId' => 7]);
        $requestedClientIds = [];
        $userRepo = $this->make(UserRepository::class, [
            'getAll' => [['id' => 1], ['id' => 2]],
            'getAllClientUsers' => function ($clientId) use (&$requestedClientIds): array {
                $requestedClientIds[] = $clientId;

                return [['id' => 2]];
            },
        ]);

        $withinClient = $this->makeService($userRepo);
        $withinClient->setPermissionService($this->permissionsGranting([]));
        $this->assertTrue($withinClient->invitesStayInOwnClient());
        $this->assertSame([['id' => 2]], $withinClient->getAllVisibleToUser());
        $this->assertSame([7], $requestedClientIds);

        $acrossClients = $this->makeService($userRepo);
        $acrossClients->setPermissionService($this->permissionsGranting([ClientsPermissions::VIEW]));
        $this->assertFalse($acrossClients->invitesStayInOwnClient());
        $this->assertSame([['id' => 1], ['id' => 2]], $acrossClients->getAllVisibleToUser());
    }

    /**
     * @param  array<int, string>  $grantedKeys
     */
    private function permissionsGranting(array $grantedKeys): PermissionService
    {
        return $this->make(PermissionService::class, [
            'currentUserCan' => fn (string $permissionKey): bool => in_array($permissionKey, $grantedKeys, true),
        ]);
    }

    public function test_delete_user_throws_without_delete_permission(): void
    {
        $service = $this->makeService($this->make(UserRepository::class));
        $service->setPermissionService($this->denyingPermissions());

        $this->expectException(AuthorizationException::class);

        $service->deleteUser(5);
    }

    public function test_patch_user_allows_self_with_limited_fields_without_edit_permission(): void
    {
        session(['userdata' => ['id' => 7]]);

        $patched = [];
        $service = $this->makeService($this->make(UserRepository::class, [
            'patchUser' => function ($id, $fields) use (&$patched): bool {
                $patched = ['id' => $id, 'fields' => $fields];

                return true;
            },
        ]));
        $service->setPermissionService($this->denyingPermissions()); // no users.edit

        // Editing OWN account (id === session user) is allowed even without users.edit...
        $result = $service->patchUser(7, ['firstname' => 'Bob', 'role' => '50']);

        $this->assertTrue($result);
        $this->assertSame(7, $patched['id']);
        $this->assertArrayHasKey('firstname', $patched['fields']);
        // ...but the privileged 'role' field is stripped — no self privilege-escalation.
        $this->assertArrayNotHasKey('role', $patched['fields']);
    }

    public function test_patch_user_denies_other_account_without_edit_permission(): void
    {
        session(['userdata' => ['id' => 7]]);

        $service = $this->makeService($this->make(UserRepository::class, [
            'patchUser' => fn (): bool => true,
        ]));
        $service->setPermissionService($this->denyingPermissions());

        // Patching ANOTHER account without users.edit must fail (closes the RPC escalation hole).
        $this->assertFalse($service->patchUser(99, ['role' => '50']));
    }

    public function test_patch_user_allows_other_account_with_edit_permission(): void
    {
        session(['userdata' => ['id' => 7, 'role' => 'admin']]);

        $patched = [];
        $service = $this->makeService($this->make(UserRepository::class, [
            'getUser' => fn (): array => ['id' => 99, 'role' => 20],
            'patchUser' => function ($id, $fields) use (&$patched): bool {
                $patched = ['id' => $id, 'fields' => $fields];

                return true;
            },
        ]));
        $service->setPermissionService($this->allowingPermissions()); // has users.edit

        $result = $service->patchUser(99, ['role' => '20']);

        $this->assertTrue($result);
        $this->assertSame(99, $patched['id']);
        // A users.edit holder may set privileged fields on another account.
        $this->assertArrayHasKey('role', $patched['fields']);
    }

    public function test_self_service_methods_ignore_caller_supplied_id_and_pin_to_session(): void
    {
        // Self-service methods (editOwn/saveOwn*/getOwn*/changeOwnPassword) must operate on the
        // authenticated user only — over JSON-RPC a caller controls the $userId argument, so a
        // foreign id must NOT be honored (otherwise it is a cross-account IDOR). Representative
        // check via changeOwnPassword: the credential lookup must hit the SESSION user (7), not
        // the attacker-supplied id (99).
        session(['userdata' => ['id' => 7]]);

        $seenId = null;
        $repo = $this->make(UserRepository::class, [
            'getUser' => function ($id) use (&$seenId): array {
                $seenId = $id;

                return [
                    'id' => $id,
                    'password' => password_hash('correct-horse', PASSWORD_DEFAULT),
                    'firstname' => 'A', 'lastname' => 'B', 'username' => 'a@b.com',
                    'phone' => '', 'notifications' => 1, 'twoFAEnabled' => 0,
                ];
            },
        ]);

        $this->makeService($repo)->changeOwnPassword(99, 'wrong', 'NewPass1!', 'NewPass1!');

        $this->assertSame(7, $seenId, 'self-service must pin to the session user, not the caller-supplied id');
    }

    /**
     * Saving the profile rebuilds the session: it must neither ask for the two-factor code again
     * nor let a session past it that hasn't been.
     *
     * @dataProvider secondFactorStates
     */
    public function test_saving_the_profile_keeps_the_second_factor_state(bool $verified): void
    {
        session(['userdata' => ['id' => 7, 'twoFAEnabled' => 1, 'twoFAVerified' => $verified]]);
        $passedOn = null;
        $auth = $this->make(\Leantime\Domain\Auth\Services\Auth::class, [
            'setUserSession' => function ($user, bool $isExternalAuth = false, bool $secondFactorSatisfied = false) use (&$passedOn): void {
                $passedOn = $secondFactorSatisfied;
            },
        ]);

        $this->makeService($this->profileRepo(), ['authService' => $auth])->editOwn(['firstname' => 'A'], 7);

        $this->assertSame($verified, $passedOn);
    }

    public static function secondFactorStates(): array
    {
        return ['passed' => [true], 'not passed' => [false]];
    }

    // ---------------------------------------------------------------------
    // Personal notification webhook (saveOwnWebhookSettings /
    // getNotificationPreferences).
    // ---------------------------------------------------------------------

    /**
     * A user repository that serves a plain profile row and counts editOwn writes.
     */
    private function profileRepo(int &$editOwnCalls = 0): UserRepository
    {
        return $this->make(UserRepository::class, [
            'getUser' => fn ($id): array => [
                'id' => $id, 'firstname' => 'A', 'lastname' => 'B', 'username' => 'a@b.com',
                'phone' => '', 'notifications' => 1, 'twoFAEnabled' => 0,
                'role' => '20', 'jobTitle' => '', 'jobLevel' => '', 'department' => '',
            ],
            'getProfilePicture' => [],
            'editOwn' => function () use (&$editOwnCalls): bool {
                $editOwnCalls++;

                return true;
            },
        ]);
    }

    /**
     * A settings service backed by an in-memory map, recording every write.
     *
     * @param  array<string, mixed>  $stored  Initial setting values; a write that reports success replaces what reads return.
     * @param  array<string, mixed>  $saved  Receives key => value for each saveSetting call.
     * @param  \Closure|null  $saveResult  fn ($key, $value): bool — the write's result (may throw); default true.
     */
    private function settingsStore(array $stored, array &$saved = [], ?\Closure $saveResult = null): SettingService
    {
        return $this->make(SettingService::class, [
            'getSetting' => function ($key, $default = false) use (&$stored) {
                return $stored[$key] ?? $default;
            },
            'saveSetting' => function ($key, $value) use (&$stored, &$saved, $saveResult) {
                $saved[$key] = $value;
                $writeSucceeded = $saveResult ? $saveResult($key, $value) : true;
                if ($writeSucceeded) {
                    $stored[$key] = $value;
                }

                return $writeSucceeded;
            },
        ]);
    }

    /**
     * The stored personal webhook: one JSON value holding URL and opt-in.
     */
    private function webhookSetting(string $url, bool $enabled): string
    {
        return json_encode(['url' => $url, 'enabled' => $enabled]);
    }

    public function test_save_webhook_settings_stores_the_webhook_for_the_session_user_only(): void
    {
        session(['userdata' => ['id' => 7]]);
        $saved = [];

        $this->makeService($this->profileRepo(), ['settingsService' => $this->settingsStore([], $saved)])
            ->saveOwnWebhookSettings(99, [
                'webhookUrl' => '  https://hooks.example.com/services/abc?token=xyz  ',
                'webhookEnabled' => 'on',
            ]);

        $this->assertSame(['usersettings.7.webhook'], array_keys($saved), 'Only the session user\'s webhook is written');
        $this->assertSame(
            ['url' => 'https://hooks.example.com/services/abc?token=xyz', 'enabled' => true],
            json_decode($saved['usersettings.7.webhook'], true)
        );
    }

    public function test_unchecking_the_webhook_keeps_the_url_but_disables_delivery(): void
    {
        $saved = [];

        $this->makeService($this->profileRepo(), ['settingsService' => $this->settingsStore([], $saved)])
            ->saveOwnWebhookSettings(1, ['webhookUrl' => 'https://hooks.example.com/abc']);

        $this->assertSame(['url' => 'https://hooks.example.com/abc', 'enabled' => false], json_decode($saved['usersettings.1.webhook'], true));
    }

    public function test_an_empty_webhook_url_disables_delivery_even_when_checked(): void
    {
        $saved = [];

        $this->makeService($this->profileRepo(), ['settingsService' => $this->settingsStore([], $saved)])
            ->saveOwnWebhookSettings(1, ['webhookUrl' => '', 'webhookEnabled' => '1']);

        $this->assertSame(['url' => '', 'enabled' => false], json_decode($saved['usersettings.1.webhook'], true));
    }

    public function test_a_cleared_webhook_url_arriving_as_null_disables_delivery(): void
    {
        // ConvertEmptyStringsToNull turns the cleared form field into null.
        $saved = [];

        $this->makeService($this->profileRepo(), ['settingsService' => $this->settingsStore([], $saved)])
            ->saveOwnWebhookSettings(1, ['webhookUrl' => null]);

        $this->assertSame(['url' => '', 'enabled' => false], json_decode($saved['usersettings.1.webhook'], true));
    }

    public function test_notification_preferences_never_touch_the_webhook(): void
    {
        // The webhook has its own tab and save; webhook fields sent along with the
        // notification preferences are ignored.
        $storedWebhook = $this->webhookSetting('https://hooks.example.com/abc', true);
        $saved = [];
        $editOwnCalls = 0;
        $settings = $this->settingsStore(['usersettings.1.webhook' => $storedWebhook], $saved);

        $this->makeService($this->profileRepo($editOwnCalls), ['settingsService' => $settings])
            ->saveOwnNotificationPreferences(1, [
                'notifications' => '1',
                'messagesfrequency' => '60',
                'enabledEventTypes' => ['tasks'],
                'webhookUrl' => '',
                'webhookEnabled' => '0',
            ]);

        $this->assertSame($storedWebhook, $settings->getSetting('usersettings.1.webhook'), 'The stored webhook must be left exactly as it was');
        $this->assertArrayNotHasKey('usersettings.1.webhook', $saved, 'Nothing may be written to the webhook setting');
        $this->assertSame(1, $editOwnCalls, 'The notifications flag is still saved');
        $this->assertSame(60, $saved['usersettings.1.messageFrequency']);
        $this->assertSame(json_encode(['tasks']), $saved['usersettings.1.notificationEventTypes']);
    }

    // ---------------------------------------------------------------------
    // Mobile push switch (pushNotifications / pushEnabled). Its own channel
    // setting, separate from the email checkbox.
    // ---------------------------------------------------------------------

    /**
     * @dataProvider pushSwitchValuesProvider
     */
    public function test_the_push_switch_is_saved_from_any_boolean_value(mixed $posted, string $stored): void
    {
        $saved = [];
        $settings = $this->settingsStore([], $saved);

        $this->makeService($this->profileRepo(), ['settingsService' => $settings])
            ->saveOwnNotificationPreferences(1, ['notifications' => '1', 'pushNotifications' => $posted]);

        $this->assertSame($stored, $saved['usersettings.1.pushNotifications']);
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function pushSwitchValuesProvider(): array
    {
        return [
            'checkbox on' => ['1', '1'],
            'hidden field under an unchecked box' => ['0', '0'],
            'json true' => [true, '1'],
            'json false' => [false, '0'],
            'word' => ['off', '0'],
        ];
    }

    /**
     * Unlike the email checkbox (missing means off), a client that doesn't know the push switch
     * must not turn it off just by saving the other preferences.
     */
    public function test_a_save_without_the_push_key_leaves_the_switch_as_it_was(): void
    {
        $saved = [];
        $settings = $this->settingsStore(['usersettings.1.pushNotifications' => '0'], $saved);

        $this->makeService($this->profileRepo(), ['settingsService' => $settings])
            ->saveOwnNotificationPreferences(1, ['notifications' => '1', 'messagesfrequency' => '60']);

        $this->assertArrayNotHasKey('usersettings.1.pushNotifications', $saved);
        $this->assertSame('0', $settings->getSetting('usersettings.1.pushNotifications'));
    }

    /**
     * @dataProvider storedPushSwitchProvider
     */
    public function test_push_enabled_reads_on_unless_switched_off(array $stored, bool $expected): void
    {
        $projectService = $this->make(ProjectService::class, [
            'getProjectHierarchyAvailableToUser' => fn (): array => ['allAvailableProjects' => []],
        ]);

        $prefs = $this->makeService($this->profileRepo(), [
            'settingsService' => $this->settingsStore($stored),
            'projectService' => $projectService,
        ])->getNotificationPreferences(1);

        $this->assertSame($expected, $prefs['pushEnabled']);
    }

    /**
     * @return array<string, array{array<string, string>, bool}>
     */
    public static function storedPushSwitchProvider(): array
    {
        return [
            'never set' => [[], true],
            'on' => [['usersettings.1.pushNotifications' => '1'], true],
            'off' => [['usersettings.1.pushNotifications' => '0'], false],
        ];
    }

    public function test_a_failed_webhook_disable_is_not_reported_as_saved(): void
    {
        // The user unchecks the box, but the write reports false and the store still holds
        // the enabled webhook — delivery would keep going, so this must not look saved.
        $saved = [];
        $logged = [];
        Log::shouldReceive('error')->andReturnUsing(function ($message, $context = []) use (&$logged): void {
            $logged[] = $message.' '.json_encode($context);
        });
        $settings = $this->settingsStore(
            ['usersettings.1.webhook' => $this->webhookSetting('https://hooks.example.com/secret-token', true)],
            $saved,
            fn (): bool => false,
        );

        try {
            $this->makeService($this->profileRepo(), ['settingsService' => $settings])
                ->saveOwnWebhookSettings(1, ['webhookUrl' => 'https://hooks.example.com/secret-token']);
            $this->fail('A webhook setting that did not persist must throw');
        } catch (WebhookSettingNotSavedException $e) {
            $this->assertStringNotContainsString('secret-token', $e->getMessage());
        }

        $this->assertCount(1, $logged);
        $this->assertStringNotContainsString('secret-token', $logged[0], 'The webhook URL must never reach the logs');
    }

    public function test_a_webhook_write_that_throws_is_reported_without_the_url(): void
    {
        $saved = [];
        $logged = [];
        Log::shouldReceive('error')->andReturnUsing(function ($message, $context = []) use (&$logged): void {
            $logged[] = $message.' '.json_encode($context);
        });
        // DB exceptions embed the bound values — here the webhook URL with its secret.
        $settings = $this->settingsStore([], $saved, function ($key, $value): never {
            throw new \RuntimeException('SQLSTATE[HY000]: General error (SQL: update zp_settings set value = '.$value.')');
        });

        try {
            $this->makeService($this->profileRepo(), ['settingsService' => $settings])
                ->saveOwnWebhookSettings(1, ['webhookUrl' => 'https://hooks.example.com/secret-token', 'webhookEnabled' => '1']);
            $this->fail('A webhook setting that could not be written must throw');
        } catch (WebhookSettingNotSavedException $e) {
            $this->assertNull($e->getPrevious(), 'The DB exception (and the URL in its message) must not be chained');
            $this->assertStringNotContainsString('secret-token', $e->getMessage());
        }

        $this->assertCount(1, $logged);
        $this->assertStringContainsString('RuntimeException', $logged[0]);
        $this->assertStringNotContainsString('secret-token', $logged[0], 'The webhook URL must never reach the logs');
    }

    public function test_an_unchanged_webhook_counts_as_saved_when_the_write_reports_no_change(): void
    {
        // updateOrInsert returns false when the row already holds the identical value.
        $saved = [];
        $settings = $this->settingsStore(
            ['usersettings.1.webhook' => $this->webhookSetting('https://hooks.example.com/abc', true)],
            $saved,
            fn (): bool => false,
        );

        $this->makeService($this->profileRepo(), ['settingsService' => $settings])
            ->saveOwnWebhookSettings(1, ['webhookUrl' => 'https://hooks.example.com/abc', 'webhookEnabled' => '1']);

        $this->assertSame(['usersettings.1.webhook'], array_keys($saved), 'No exception: the unchanged webhook counts as saved');
    }

    /**
     * @dataProvider invalidWebhookUrlProvider
     */
    public function test_an_invalid_webhook_url_is_rejected_before_anything_is_saved(mixed $webhookUrl): void
    {
        $saved = [];
        $service = $this->makeService($this->profileRepo(), ['settingsService' => $this->settingsStore([], $saved)]);

        try {
            $service->saveOwnWebhookSettings(1, [
                'webhookUrl' => $webhookUrl,
                'webhookEnabled' => '1',
            ]);
            $this->fail('An invalid webhook URL must throw');
        } catch (ValidationException $e) {
            $this->assertSame(['webhookUrl' => ['notification.invalid_webhook_url']], $e->getErrorData());
        }

        $this->assertSame([], $saved, 'Nothing may be written when the webhook URL is rejected');
    }

    public static function invalidWebhookUrlProvider(): array
    {
        return [
            'plain http' => ['http://hooks.example.com/abc'],
            'embedded credentials' => ['https://user:secret@hooks.example.com/abc'],
            'single-label host' => ['https://localhost/abc'],
            'private ip literal' => ['https://192.168.1.10/abc'],
            'not a url' => ['hooks.example.com/abc'],
            'too long' => ['https://hooks.example.com/'.str_repeat('a', 2048)],
            'array instead of string' => [['https://hooks.example.com/abc']],
        ];
    }

    public function test_get_notification_preferences_returns_the_session_users_webhook_only(): void
    {
        session(['userdata' => ['id' => 7]]);
        $settings = $this->settingsStore([
            'usersettings.7.webhook' => $this->webhookSetting('https://hooks.example.com/mine', true),
            'usersettings.99.webhook' => $this->webhookSetting('https://hooks.example.com/someone-else', true),
        ]);
        $projectService = $this->make(ProjectService::class, [
            'getProjectHierarchyAvailableToUser' => fn (): array => ['allAvailableProjects' => []],
        ]);

        $preferences = $this->makeService($this->profileRepo(), ['settingsService' => $settings, 'projectService' => $projectService])
            ->getNotificationPreferences(99);

        $this->assertSame('https://hooks.example.com/mine', $preferences['webhookUrl']);
        $this->assertTrue($preferences['webhookEnabled']);
    }

    public function test_get_notification_preferences_defaults_the_webhook_to_off(): void
    {
        $projectService = $this->make(ProjectService::class, [
            'getProjectHierarchyAvailableToUser' => fn (): array => ['allAvailableProjects' => []],
        ]);

        $preferences = $this->makeService($this->profileRepo(), ['settingsService' => $this->settingsStore([]), 'projectService' => $projectService])
            ->getNotificationPreferences(1);

        $this->assertSame('', $preferences['webhookUrl']);
        $this->assertFalse($preferences['webhookEnabled']);
    }

    /**
     * Regression for #3556: getUser is @api and intentionally ungated, so any
     * authenticated client can request an arbitrary id. It must never return
     * credentials — password hash, plaintext 2FA seed, session token, or the
     * password-reset token/metadata — while keeping the safe profile fields
     * the view composers rely on.
     */
    public function test_get_user_strips_sensitive_fields_from_api_response(): void
    {
        $fullRow = [
            'id' => 5,
            'firstname' => 'Ada',
            'lastname' => 'Lovelace',
            'username' => 'ada@example.com',
            'role' => '20',
            'password' => '$2y$10$abcdefghijklmnopqrstuv',
            'twoFASecret' => 'SECRET2FASEED',
            'session' => 'sess-token-xyz',
            'sessiontime' => '1700000000',
            'pwReset' => 'reset-token',
            'pwResetExpiration' => '2026-01-01 00:00:00',
            'pwResetCount' => 2,
        ];

        $repo = $this->make(UserRepository::class, [
            'getUser' => fn () => $fullRow,
        ]);

        $user = $this->makeService($repo)->getUser(5);

        $this->assertIsArray($user);
        // Safe profile fields survive so composers/avatars keep working.
        $this->assertSame('Ada', $user['firstname']);
        $this->assertSame('ada@example.com', $user['username']);

        // Every credential/session/reset field is stripped.
        foreach (['password', 'twoFASecret', 'session', 'sessiontime', 'pwReset', 'pwResetExpiration', 'pwResetCount'] as $secret) {
            $this->assertArrayNotHasKey($secret, $user, "getUser must not leak {$secret} over the API");
        }
    }

    /**
     * @param  array<string, mixed>|null  $daySchedule  The stored schedule, null for none.
     * @param  array<string, string>  $settings  Other stored settings.
     */
    private function localeService(?array $daySchedule, array &$saved, array $settings = []): UserService
    {
        $stored = $daySchedule === null ? $settings : $settings + ['usersettings.1.daySchedule' => serialize($daySchedule)];

        return $this->makeService($this->profileRepo(), [
            'settingsService' => $this->settingsStore($stored, $saved),
            'language' => $this->make(LanguageCore::class, [
                '__' => fn ($key) => $key,
                'getCurrentLanguage' => 'en-US',
                'getLanguageList' => [],
                'setLanguage' => true,
            ]),
            'themeCore' => $this->make(ThemeCore::class, [
                'getAvailableColorSchemes' => [],
                'getAvailableFonts' => [],
                'getAll' => [],
            ]),
        ]);
    }

    public function test_work_hours_are_saved_in_the_sign_up_format_for_the_session_user_only(): void
    {
        $saved = [];
        $service = $this->localeService(['wakeup' => '', 'workStart' => '8', 'lunch' => '12', 'workEnd' => '16', 'bed' => ''], $saved);

        $service->saveOwnLocaleSettings(99, ['language' => 'en-US', 'workStart' => '9', 'workEnd' => '17']);

        $this->assertArrayNotHasKey('usersettings.99.daySchedule', $saved);
        $this->assertEquals(
            ['wakeup' => '', 'workStart' => '9', 'lunch' => '12', 'workEnd' => '17', 'bed' => ''],
            unserialize($saved['usersettings.1.daySchedule'])
        );
        $schedule = $service->getMyDaySchedule();
        $this->assertSame(['9', '12', '17'], [$schedule['workStart'], $schedule['lunch'], $schedule['workEnd']]);
    }

    public function test_work_hours_past_midnight_are_saved(): void
    {
        $saved = [];
        $this->localeService(null, $saved)->saveOwnLocaleSettings(1, ['workStart' => '22', 'workEnd' => '6']);

        $schedule = unserialize($saved['usersettings.1.daySchedule']);
        $this->assertSame(['22', '6'], [$schedule['workStart'], $schedule['workEnd']]);
    }

    public function test_invalid_work_hours_are_rejected_and_nothing_is_saved(): void
    {
        foreach ([
            ['workStart' => '24', 'workEnd' => '16'],
            ['workStart' => '-1', 'workEnd' => '16'],
            ['workStart' => '8.5', 'workEnd' => '16'],
            ['workStart' => 'abc', 'workEnd' => '16'],
            ['workStart' => ['8'], 'workEnd' => '16'],
            ['workStart' => null, 'workEnd' => '16'],
            ['workStart' => '8'],
            ['workStart' => '9', 'workEnd' => '9'],
            ['workStart' => true, 'workEnd' => '17'],
            ['workStart' => '8', 'workEnd' => true],
        ] as $hours) {
            $saved = [];
            try {
                $this->localeService(null, $saved)->saveOwnLocaleSettings(1, ['language' => 'de-DE'] + $hours);
                $this->fail('Accepted: '.json_encode($hours));
            } catch (ValidationException) {
                $this->assertSame([], $saved, json_encode($hours));
            }
        }
    }

    public function test_locale_settings_without_work_hours_keep_the_stored_hours(): void
    {
        $saved = [];
        $this->localeService(['workStart' => '10', 'workEnd' => '18'], $saved)
            ->saveOwnLocaleSettings(1, ['language' => 'en-US', 'timezone' => 'UTC']);

        $this->assertSame('UTC', $saved['usersettings.1.timezone']);
        $this->assertArrayNotHasKey('usersettings.1.daySchedule', $saved);
    }

    public function test_my_work_hours_are_the_checked_profile_hours_or_null(): void
    {
        $saved = [];
        foreach ([
            [['workStart' => '10', 'workEnd' => '18'], ['workStart' => 10, 'workEnd' => 18]],
            [['workStart' => '22', 'workEnd' => '6'], ['workStart' => 22, 'workEnd' => 6]],
            [null, null],
            // What the old sign-up stored when nothing was picked.
            [['wakeup' => '', 'workStart' => '0', 'lunch' => '0', 'workEnd' => '0', 'bed' => ''], null],
            [['workStart' => '8', 'workEnd' => '24'], null],
            [['workStart' => true, 'workEnd' => '17'], null],
        ] as [$stored, $expected]) {
            $this->assertSame($expected, $this->localeService($stored, $saved)->getMyWorkHours(), json_encode($stored));
        }

        session(['userdata.id' => 0]);
        $this->assertNull($this->localeService(['workStart' => '10', 'workEnd' => '18'], $saved)->getMyWorkHours(), 'no user, no hours');
    }

    public function test_the_profile_shows_the_stored_work_hours_or_the_sign_up_defaults(): void
    {
        $saved = [];
        foreach ([
            [['workStart' => '10', 'workEnd' => '18'], [10, 18]],
            [null, [8, 16]],
            // What the old sign-up stored when nothing was picked.
            [['wakeup' => '', 'workStart' => '0', 'lunch' => '0', 'workEnd' => '0', 'bed' => ''], [8, 16]],
        ] as [$stored, $expected]) {
            $settings = $this->localeService($stored, $saved)->getOwnProfileSettings(1);

            $this->assertSame($expected, [$settings['workStart'], $settings['workEnd']]);
        }
    }

    /**
     * @dataProvider emailFrequencies
     */
    public function test_the_profile_shows_the_email_frequency_that_is_used(?string $own, ?string $company, int $chosen, int $companyWait, int $firstChoice): void
    {
        $saved = [];
        $settings = array_filter([
            'usersettings.1.messageFrequency' => $own,
            'companysettings.messageFrequency' => $company,
        ], fn (?string $value): bool => $value !== null);

        $frequency = $this->localeService(null, $saved, $settings)->getOwnProfileSettings(1)['emailFrequency'];

        $this->assertSame([$chosen, $companyWait], [$frequency['chosen'], $frequency['company']]);
        $this->assertSame($firstChoice, array_key_first($frequency['choices']));
    }

    /** @return array<string, array{own: string|null, company: string|null, chosen: int, companyWait: int, firstChoice: int}> */
    public static function emailFrequencies(): array
    {
        return [
            'nothing chosen anywhere' => ['own' => null, 'company' => null, 'chosen' => 0, 'companyWait' => 900, 'firstChoice' => 60],
            'only the company chose' => ['own' => '0', 'company' => '3600', 'chosen' => 0, 'companyWait' => 3600, 'firstChoice' => 3600],
            'own choice' => ['own' => '86400', 'company' => '3600', 'chosen' => 86400, 'companyWait' => 3600, 'firstChoice' => 3600],
            'own choice shorter than the company, so without effect' => ['own' => '300', 'company' => '3600', 'chosen' => 0, 'companyWait' => 3600, 'firstChoice' => 3600],
            '6 hours with the old number' => ['own' => '36000', 'company' => '36000', 'chosen' => 21600, 'companyWait' => 21600, 'firstChoice' => 21600],
        ];
    }

    public function test_the_company_setting_and_six_hours_are_saved_as_picked(): void
    {
        // The request middleware turns the empty choice into null.
        foreach ([['', 0], [null, 0], ['21600', 21600], ['36000', 21600]] as [$sent, $stored]) {
            $saved = [];
            $this->makeService($this->profileRepo(), ['settingsService' => $this->settingsStore([], $saved)])
                ->saveOwnNotificationPreferences(1, ['messagesfrequency' => $sent]);

            $this->assertSame($stored, $saved['usersettings.1.messageFrequency']);
        }
    }
}
