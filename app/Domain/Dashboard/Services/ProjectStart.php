<?php

namespace Leantime\Domain\Dashboard\Services;

/**
 * The three things to do on a project's overview: add a to-do, post a status update and invite
 * someone. Each one ticks itself once the project has it; the list goes away when all three are done.
 */
class ProjectStart
{
    /**
     * @return list<array{key: string, label: string, done: bool, href: string, onclick: string}>|null
     *                                                                                                 null when all three are done.
     */
    public static function steps(int $projectId, int $todos, int $updates, int $members): ?array
    {
        $steps = [
            [
                'key' => 'todo',
                'label' => 'dashboard.start.todo',
                'done' => $todos > 0,
                'href' => '#/tickets/newTicket',
                'onclick' => '',
            ],
            [
                'key' => 'update',
                'label' => 'dashboard.start.update',
                'done' => $updates > 0,
                'href' => 'javascript:void(0);',
                // Opens the same form as Update Status on this page.
                'onclick' => "document.getElementById('mainToggler')?.click();document.getElementById('comments')?.scrollIntoView({behavior: 'smooth', block: 'center'});",
            ],
            [
                'key' => 'invite',
                'label' => 'dashboard.start.invite',
                'done' => $members > 1,
                'href' => '#/users/newUser?preSelectProjectId='.$projectId,
                'onclick' => '',
            ],
        ];

        foreach ($steps as $step) {
            if (! $step['done']) {
                return $steps;
            }
        }

        return null;
    }

    /**
     * The first step not done yet, or null.
     *
     * @param  list<array{key: string, done: bool}>|null  $steps
     */
    public static function next(?array $steps): ?string
    {
        foreach ($steps ?? [] as $step) {
            if (! $step['done']) {
                return $step['key'];
            }
        }

        return null;
    }
}
