<?php

namespace Leantime\Domain\Notifications\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Notifications\Services\Reminders;

/**
 * Changes the signed-in person's reminder settings.
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class UpdateReminderSettingsTool extends Tool
{
    use ToolErrors;

    public function __construct(
        private readonly Reminders $reminders,
    ) {}

    public function name(): string
    {
        return 'updateReminderSettings';
    }

    public function title(): string
    {
        return 'Update Reminder Settings';
    }

    public function description(): string
    {
        return 'Changes the signed-in user\'s own reminder settings. Leave a value out to keep it. summary turns their morning summary on or off; summaryTime is HH:MM in their timezone (for example 08:00); taskPreset is how often to-dos remind them by default: "default" (the day before and the morning it is due), "more", "less" or "off". weekly turns their weekly summary on or off; weeklyDay is its day, 1 (Monday) to 7 (Sunday); weeklyTime is HH:MM in their timezone and only counts while the morning summary is off (while it is on, the weekly summary comes with it, at its time); weeklyLookBack is whether it includes what they finished last week. Returns the settings after the change.';
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'summary' => $schema->boolean()
                ->description('Morning summary on (true) or off (false).'),
            'summaryTime' => $schema->string()
                ->description('Time of the morning summary, HH:MM in the user\'s timezone.'),
            'taskPreset' => $schema->string()
                ->enum(['default', 'more', 'less', 'off'])
                ->description('How often to-dos remind the user by default.'),
            'weekly' => $schema->boolean()
                ->description('Weekly summary on (true) or off (false).'),
            'weeklyDay' => $schema->integer()
                ->min(1)
                ->max(7)
                ->description('Day of the weekly summary: 1 (Monday) to 7 (Sunday).'),
            'weeklyTime' => $schema->string()
                ->description('Time of the weekly summary, HH:MM in the user\'s timezone. Only used while the morning summary is off; otherwise it comes with the morning summary, at its time.'),
            'weeklyLookBack' => $schema->boolean()
                ->description('Whether the weekly summary includes the to-dos they finished last week.'),
        ];
    }

    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        try {
            $settings = $this->reminders->saveSettings(
                array_key_exists('summary', $arguments) ? (bool) $arguments['summary'] : null,
                array_key_exists('summaryTime', $arguments) ? (string) $arguments['summaryTime'] : null,
                array_key_exists('taskPreset', $arguments) ? (string) $arguments['taskPreset'] : null,
                array_key_exists('weekly', $arguments) ? (bool) $arguments['weekly'] : null,
                array_key_exists('weeklyDay', $arguments) ? (int) $arguments['weeklyDay'] : null,
                array_key_exists('weeklyTime', $arguments) ? (string) $arguments['weeklyTime'] : null,
                array_key_exists('weeklyLookBack', $arguments) ? (bool) $arguments['weeklyLookBack'] : null,
            );
        } catch (LeantimeExceptionInterface $e) {
            return self::errorResponse($e);
        }

        return Response::json($settings);
    }
}
