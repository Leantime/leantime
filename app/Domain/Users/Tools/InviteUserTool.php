<?php

namespace Leantime\Domain\Users\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Language;
use Leantime\Domain\Users\Services\Users;

/**
 * Invites a new person to Leantime. Wraps Users::inviteUser(), which the invite screen uses too.
 * The first call only explains what inviting means (another user counts against paid plugins'
 * per-user licences); the invite goes out when the call is repeated with confirm: true.
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(true)]
class InviteUserTool extends Tool
{
    public function __construct(
        private readonly Users $usersService,
        private Language $language,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'email' => $schema->string()
                ->description('Their email address. The invitation goes there.')
                ->required(),
            'firstname' => $schema->string()
                ->description('First name.'),
            'lastname' => $schema->string()
                ->description('Last name.'),
            'role' => $schema->string()
                ->description('readonly, commenter, editor (default), manager, admin or owner. You can\'t give a role above your own.'),
            'projectIds' => $schema->array()->items($schema->integer())
                ->description('Projects to add them to.'),
            'confirm' => $schema->boolean()
                ->description('Leave it out first: the tool then says what inviting means. Set it to true only after the person has read that and said yes.'),
        ];
    }

    public function name(): string
    {
        return 'inviteUser';
    }

    public function title(): string
    {
        return 'Invite User';
    }

    public function description(): string
    {
        return 'Invites someone who isn\'t in Leantime yet (a partner, a contractor) and can add them to projects. '
            .'Call it without confirm first: it explains what inviting means, including licences for paid plugins. Tell the person, '
            .'and only if they say yes call it again with confirm: true. To add someone who already has an account to a project, use addUserToProject instead.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $email = trim((string) $request->get('email'));
        $role = strtolower(trim((string) ($request->get('role') ?: 'editor')));
        $name = trim(trim((string) $request->get('firstname')).' '.trim((string) $request->get('lastname')));
        $who = $name !== '' ? "{$name} ({$email})" : $email;

        if ($request->get('confirm') !== true) {
            $activeUsers = $this->usersService->activeUserCountForInvite();

            return Response::text(
                "Not invited yet. Tell the person this first:\n"
                ."- Inviting {$who} as {$role} adds a user to Leantime: once they accept, there will be ".($activeUsers + 1)." active users.\n"
                ."- Paid plugins are licensed per user. If this takes the site over a plugin's licence, that plugin turns off until more licences are added (its data is kept).\n"
                ."- Leantime emails {$email} an invitation to set a password.\n"
                .'If they want to go ahead, call inviteUser again with the same details and confirm: true.'
            );
        }

        $result = $this->usersService->inviteUser([
            'user' => $email,
            'firstname' => (string) $request->get('firstname'),
            'lastname' => (string) $request->get('lastname'),
            'role' => $role,
            // As given: the service accepts whole numbers only, so "12.9" is refused instead of
            // becoming project 12.
            'projects' => array_values((array) ($request->get('projectIds') ?? [])),
        ]);

        // The same messages as the invite screen.
        return $result === 'success'
            ? Response::text("Invitation sent to {$who}.")
            : Response::error((string) $this->language->__('notification.'.$result));
    }
}
