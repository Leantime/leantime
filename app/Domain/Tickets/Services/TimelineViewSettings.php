<?php

declare(strict_types=1);

namespace Leantime\Domain\Tickets\Services;

use Leantime\Core\Domains\BaseService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Setting\Services\Setting as SettingService;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;

/**
 * What a person sees on a project's Timeline: only milestones or their to-dos too, finished work, and
 * the lines between items. Set behind the gear in the page header.
 *
 * Stored like the board's settings (KanbanViewSettings): JSON in zp_settings under
 * `usersettings.{userId}.timelineView.{projectId}`, plus `usersettings.{userId}.timelineView` for the
 * latest choice, which projects without one of their own start with.
 */
class TimelineViewSettings extends BaseService
{
    public const MILESTONES = 'milestones';

    public const TODOS = 'todos';

    public const SUBTASKS = 'subtasks';

    /** In the order of the menu. */
    public const SHOW_OPTIONS = [self::MILESTONES, self::TODOS, self::SUBTASKS];

    public function __construct(
        private readonly SettingService $settingService,
    ) {}

    /**
     * Turns a stored value into complete, valid settings. Without one it is the Timeline as it always was.
     *
     * @param  mixed  $stored  JSON string, or false/null/garbage when nothing usable is stored.
     * @return array{show: string, finished: bool, lines: bool}
     */
    public static function resolve(mixed $stored): array
    {
        $settings = is_string($stored) ? json_decode($stored, true) : null;
        $settings = is_array($settings) ? $settings : [];
        $show = $settings['show'] ?? null;

        return [
            'show' => in_array($show, self::SHOW_OPTIONS, true) ? $show : self::MILESTONES,
            'finished' => (bool) ($settings['finished'] ?? true),
            'lines' => (bool) ($settings['lines'] ?? true),
        ];
    }

    /**
     * The current person's settings for a project's Timeline.
     *
     * @param  int  $projectId  The project whose Timeline is shown.
     * @return array{show: string, finished: bool, lines: bool, chosen: bool} `chosen` is false until there are settings for this project.
     */
    public function getForCurrentUser(int $projectId): array
    {
        $userId = (int) session('userdata.id');
        $stored = $userId > 0 ? $this->settingService->getSetting($this->key($userId, $projectId)) : false;
        $chosen = is_string($stored) && $stored !== '';

        if ($userId > 0 && ! $chosen) {
            $stored = $this->settingService->getSetting($this->key($userId));
        }

        return self::resolve($stored) + ['chosen' => $chosen];
    }

    /**
     * Saves the current person's settings for a project, and as the start for their other projects.
     *
     * @param  int  $projectId  The project the menu was shown for (posted, since another tab may have switched the session).
     * @param  mixed  $show  One of SHOW_OPTIONS; anything else means milestones only.
     * @param  bool  $everywhere  False keeps it to this project.
     * @return bool False when nobody is signed in.
     *
     * @throws ValidationException When the project id is not a positive number.
     * @throws AuthorizationException When the person may not see that project's to-dos.
     */
    public function saveForCurrentUser(int $projectId, mixed $show, bool $finished, bool $lines, bool $everywhere = true): bool
    {
        $userId = (int) session('userdata.id');
        if ($userId <= 0) {
            return false;
        }

        if ($projectId <= 0) {
            throw new ValidationException(['projectId' => ['A valid project is required.']]);
        }

        $this->authorize(TicketsPermissions::VIEW, $projectId);

        $settings = (string) json_encode(self::resolve((string) json_encode([
            'show' => $show,
            'finished' => $finished,
            'lines' => $lines,
        ])));

        // saveSetting() says false when the value was already the same: not a failure.
        $this->settingService->saveSetting($this->key($userId, $projectId), $settings);
        if ($everywhere) {
            $this->settingService->saveSetting($this->key($userId), $settings);
        }

        return true;
    }

    /**
     * Leaves out the rows the settings hide.
     *
     * @param  array<int, object>  $rows  Milestones, to-dos and subtasks.
     * @param  array{show: string, finished: bool, lines: bool}  $settings
     * @param  array<int|string, array<string, mixed>>  $statusLabels  The project's status labels, by status.
     * @return array<int, object>
     */
    public static function visibleRows(array $rows, array $settings, array $statusLabels): array
    {
        return array_values(array_filter($rows, static function (object $row) use ($settings, $statusLabels): bool {
            if ($settings['show'] === self::TODOS && strtolower((string) $row->type) === 'subtask') {
                return false;
            }

            return $settings['finished'] || ($statusLabels[$row->status]['statusType'] ?? '') !== 'DONE';
        }));
    }

    private function key(int $userId, ?int $projectId = null): string
    {
        return 'usersettings.'.$userId.'.timelineView'.($projectId === null ? '' : '.'.$projectId);
    }
}
