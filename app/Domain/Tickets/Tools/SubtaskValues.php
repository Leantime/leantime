<?php

namespace Leantime\Domain\Tickets\Tools;

/**
 * The subtask fields an MCP tool passes to Tickets::addSubtask(): the arguments it was given,
 * with "effort" as the service's storypoints. Nothing is made up for fields left out.
 */
final class SubtaskValues
{
    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public static function from(array $arguments): array
    {
        $values = array_intersect_key($arguments, array_flip([
            'headline', 'description', 'status', 'editorId', 'dateToFinish', 'editFrom', 'editTo', 'priority', 'planHours',
        ]));

        if (isset($arguments['effort'])) {
            $values['storypoints'] = $arguments['effort'];
        }

        $values['origin'] = 'mcp';

        return $values;
    }
}
