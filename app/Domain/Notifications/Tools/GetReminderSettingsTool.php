<?php

namespace Leantime\Domain\Notifications\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Notifications\Services\Reminders;

/**
 * The signed-in person's reminder settings.
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetReminderSettingsTool extends Tool
{
    use ToolErrors;

    public function __construct(
        private readonly Reminders $reminders,
    ) {}

    public function name(): string
    {
        return 'getReminderSettings';
    }

    public function title(): string
    {
        return 'Get Reminder Settings';
    }

    public function description(): string
    {
        return 'Gets the signed-in user\'s reminder settings: whether their morning summary is on (summary), its time as HH:MM in their timezone (summaryTime, timezone), how often to-dos remind them by default (taskPreset: default, more, less or off), their weekly summary (weekly on/off, weeklyDay 1 Monday to 7 Sunday, weeklyTime HH:MM, used only while the morning summary is off, since otherwise the weekly summary comes with the morning one at its time, weeklyLookBack), and whether an admin turned reminders off for the workspace (workspaceEnabled).';
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request): Response
    {
        try {
            return Response::json($this->reminders->getSettings());
        } catch (LeantimeExceptionInterface $e) {
            return self::errorResponse($e);
        }
    }
}
