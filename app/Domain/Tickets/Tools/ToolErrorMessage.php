<?php

namespace Leantime\Domain\Tickets\Tools;

use Illuminate\Support\Str;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Tickets\Exceptions\AssigneeCannotSeeProjectException;

/**
 * The error text a task tool returns to the AI.
 *
 * Most errors are the client message as is. When the assignee or a collaborator isn't on the
 * project team, the AI also gets the way out: ask the user, add them to the team, try again.
 * That whole text goes through Str::sanitizeForLLM(): user and project names are in it.
 */
class ToolErrorMessage
{
    /** The tool that adds a user to a project team (core #4100); not on every server yet. */
    public const ADD_USER_TO_PROJECT_TOOL = 'Leantime\\Domain\\Projects\\Tools\\AddUserToProjectTool';

    /**
     * @param  bool|null  $canAddToTeam  Whether addUserToProject exists; null looks it up.
     */
    public static function for(LeantimeExceptionInterface $e, ?bool $canAddToTeam = null): string
    {
        return self::text($e->getClientMessage(), $e instanceof AssigneeCannotSeeProjectException ? $e->details() : null, $canAddToTeam);
    }

    /**
     * The text for a failure reported as data, e.g. one to-do of Tickets::bulkAddTickets().
     *
     * @param  string  $message  The client message.
     * @param  array{userId: int, userName: string, projectId: int, projectName: string}|null  $notOnTeam  Who isn't on which team (AssigneeCannotSeeProjectException::details()), or null.
     * @param  bool|null  $canAddToTeam  Whether addUserToProject exists; null looks it up.
     */
    public static function text(string $message, ?array $notOnTeam, ?bool $canAddToTeam = null): string
    {
        if ($notOnTeam === null) {
            return $message;
        }

        $who = "{$notOnTeam['userName']} (user {$notOnTeam['userId']})";
        $where = "{$notOnTeam['projectName']} (project {$notOnTeam['projectId']})";

        if ($canAddToTeam ?? class_exists(self::ADD_USER_TO_PROJECT_TOOL)) {
            $next = "Ask the user whether to add {$who} to the {$where} team. Don't add them without asking. "
                ."If the user says yes, call addUserToProject with userId {$notOnTeam['userId']} and projectId {$notOnTeam['projectId']}, then try this again. "
                .'If not, pick someone from getUsersAssignedToProject instead.';
        } else {
            $next = "Tell the user that {$who} needs to be added to the {$where} team in Leantime first (project settings, Team). "
                .'Or pick someone from getUsersAssignedToProject instead.';
        }

        return Str::sanitizeForLLM($message.' '.$next);
    }
}
