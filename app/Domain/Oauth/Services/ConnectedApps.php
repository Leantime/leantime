<?php

namespace Leantime\Domain\Oauth\Services;

use Leantime\Core\Auth\OAuth\OAuthTokenStore;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Auth\RoleCeiling;
use Leantime\Core\Domains\BaseService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Domain\Users\Permissions\UsersPermissions;
use Leantime\Domain\Users\Repositories\Users as UserRepository;

/**
 * The apps (Claude, ChatGPT, …) a user connected to their Leantime account through OAuth.
 * Each user sees and disconnects their own; whoever may edit users also sees and disconnects the
 * apps of an account at or below their own role.
 */
class ConnectedApps extends BaseService
{
    public function __construct(
        private readonly OAuthTokenStore $tokenStore,
        private readonly UserRepository $userRepository,
        private readonly RoleCeiling $roleCeiling,
    ) {}

    /**
     * The signed-in user's connected apps: one entry per app that can still act for them.
     *
     * @return array<int, array{clientId: string, name: string, redirectHost: string, lastActiveAt: string}>
     *
     * @api
     */
    public function getConnectedApps(): array
    {
        $userId = (int) session('userdata.id');

        if ($userId === 0) {
            return [];
        }

        return $this->tokenStore->connectedApps($userId);
    }

    /**
     * Disconnect one of the signed-in user's apps: every token it holds for the user is revoked
     * at once, so it has to sign in again to reconnect.
     *
     * @param  string  $clientId  The app's client id (from getConnectedApps).
     * @return bool True when the app held tokens for the user and they were revoked.
     *
     * @api
     */
    public function disconnectApp(string $clientId): bool
    {
        $userId = (int) session('userdata.id');

        if ($userId === 0 || trim($clientId) === '') {
            return false;
        }

        return $this->disconnect($userId, $clientId);
    }

    /**
     * The apps connected to someone's account, for whoever may edit that account.
     *
     * @param  int  $userId  The person's user id.
     * @return array<int, array{clientId: string, name: string, redirectHost: string, lastActiveAt: string}>
     *
     * @throws AuthorizationException When the caller may not edit users, or not this one.
     */
    #[RequiresPermission(UsersPermissions::EDIT, global: true)]
    public function getConnectedAppsOfUser(int $userId): array
    {
        $this->authorizeForUser($userId);

        return $this->tokenStore->connectedApps($userId);
    }

    /**
     * Disconnect one app from someone's account. As with their own Disconnect button, the app
     * loses access to that account right away and the person has to sign in again to reconnect it.
     *
     * @param  int  $userId  The person's user id.
     * @param  string  $clientId  The app's client id (from getConnectedAppsOfUser).
     * @return bool True when the app held tokens for the person and they were revoked.
     *
     * @throws AuthorizationException When the caller may not edit users, or not this one.
     */
    #[RequiresPermission(UsersPermissions::EDIT, global: true)]
    public function disconnectAppOfUser(int $userId, string $clientId): bool
    {
        $this->authorizeForUser($userId);

        return trim($clientId) !== '' && $this->disconnect($userId, $clientId);
    }

    /**
     * Whether the caller may see and disconnect the apps of this account. The same rule as editing
     * it: users.edit, and no account with a higher role.
     */
    public function canManageAppsOfUser(int $userId): bool
    {
        if (! $this->can(UsersPermissions::EDIT, forceGlobal: true)) {
            return false;
        }

        $user = $this->userRepository->getUser($userId);

        return is_array($user) && $this->roleCeiling->canAssign($user['role'] ?? '');
    }

    /**
     * @throws AuthorizationException When the caller may not manage this account's apps.
     */
    private function authorizeForUser(int $userId): void
    {
        if (! $this->canManageAppsOfUser($userId)) {
            throw new AuthorizationException('You cannot manage the connected apps of this user.');
        }
    }

    /**
     * Revoke every token the app holds for the user.
     */
    private function disconnect(int $userId, string $clientId): bool
    {
        return $this->tokenStore->withClientLock(
            $clientId,
            fn (): int => $this->tokenStore->revokeForUserAndClient($userId, $clientId)
        ) > 0;
    }
}
