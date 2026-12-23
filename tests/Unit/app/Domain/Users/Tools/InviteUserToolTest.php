<?php

namespace Unit\app\Domain\Users\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Language;
use Leantime\Domain\Users\Services\Users;
use Leantime\Domain\Users\Tools\InviteUserTool;
use Unit\TestCase;

/**
 * inviteUser first tells the person what inviting means (another user counts against paid
 * plugins' per-user licences) and invites nobody; only a repeat call with confirm: true invites.
 */
final class InviteUserToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var list<array<string, mixed>> */
    private array $invited = [];

    public function test_without_confirm_nobody_is_invited_and_the_licence_note_is_returned(): void
    {
        $text = (string) $this->tool('success')->handle(new Request(['email' => 'sam@example.test', 'firstname' => 'Sam', 'role' => 'Editor']))->content();

        $this->assertSame([], $this->invited);
        $this->assertStringContainsString('Not invited yet', $text);
        $this->assertStringContainsString('Sam (sam@example.test) as editor', $text);
        $this->assertStringContainsString('once they accept, there will be 14 active users', $text);
        $this->assertStringContainsString('licensed per user', $text);
        $this->assertStringContainsString('confirm: true', $text);
    }

    public function test_with_confirm_the_invite_goes_through_the_service(): void
    {
        $response = $this->tool('success')->handle(new Request(['email' => 'sam@example.test', 'role' => 'manager', 'projectIds' => [12], 'confirm' => true]));

        $this->assertFalse($response->isError());
        $this->assertSame([['user' => 'sam@example.test', 'firstname' => '', 'lastname' => '', 'role' => 'manager', 'projects' => [12]]], $this->invited);
    }

    /**
     * Project ids go to the service as given, so its whole-number check sees "12.9" instead of
     * the 12 an (int) cast would make of it.
     */
    public function test_project_ids_are_passed_as_given(): void
    {
        $this->tool('invite_project_not_found')->handle(new Request(['email' => 'sam@example.test', 'role' => 'manager', 'projectIds' => ['12.9', 7], 'confirm' => true]));

        $this->assertSame(['12.9', 7], $this->invited[0]['projects']);
    }

    public function test_a_refusal_uses_the_invite_screens_message(): void
    {
        $response = $this->tool('role_not_allowed')->handle(new Request(['email' => 'sam@example.test', 'role' => 'owner', 'confirm' => true]));

        $this->assertTrue($response->isError());
        $this->assertSame('You cannot assign a role higher than your own.', (string) $response->content());
    }

    private function tool(string $result): InviteUserTool
    {
        $users = $this->make(Users::class, [
            'activeUserCountForInvite' => fn (): int => 13,
            'inviteUser' => function (array $values) use ($result): string {
                $this->invited[] = $values;

                return $result;
            },
        ]);
        $language = $this->make(Language::class, ['__' => fn (string $key): string => $key === 'notification.role_not_allowed' ? 'You cannot assign a role higher than your own.' : $key]);

        return new InviteUserTool($users, $language);
    }
}
