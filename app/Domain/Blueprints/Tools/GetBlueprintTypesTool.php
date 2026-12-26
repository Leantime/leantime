<?php

namespace Leantime\Domain\Blueprints\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Domain\Blueprints\Services\Blueprints;

/**
 * Lists the Blueprints board types of a project with their boxes, statuses and text fields.
 * Wraps Blueprints::getBlueprintTypes().
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetBlueprintTypesTool extends Tool
{
    public function __construct(
        private readonly Blueprints $blueprints,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'projectId' => $schema->integer()
                ->description('Project ID.')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'getBlueprintTypes';
    }

    public function title(): string
    {
        return 'Get Blueprint Types';
    }

    public function description(): string
    {
        return 'Lists the Blueprints board types of a project (SWOT Analysis, Lean Canvas, Simple Empathy Map, Risk Analysis, Retrospectives and others): '
            .'each type\'s key, name and purpose, its boxes, its statuses, its "relates to" labels and its text fields, each with the key the board data uses. '
            .'A project with Blueprints switched off has no types.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $projectId = filter_var($request->get('projectId'), FILTER_VALIDATE_INT);
        if (! is_int($projectId) || $projectId <= 0) {
            return Response::error('projectId must be a project ID.');
        }

        $types = $this->blueprints->getBlueprintTypes($projectId);

        if ($types === []) {
            return Response::error('Blueprints are switched off in this project.');
        }

        return Response::text("## Blueprint types\n".implode('', array_map(self::describe(...), $types)));
    }

    /**
     * One type as text. Keys stay exactly as stored, since they are what a board's data uses.
     *
     * @param  array{type: string, name: string, description: string, boxes: array<string, string>, statuses: array<string, string>, relates: array<string, string>, fields: array<string, string>}  $type
     */
    private static function describe(array $type): string
    {
        $list = static function (array $labels): string {
            if ($labels === []) {
                return 'none';
            }

            return implode(', ', array_map(
                static fn (string $key, string $title): string => Str::sanitizeForLLM($title, true).' ('.$key.')',
                array_keys($labels),
                $labels
            ));
        };

        return "\n### ".Str::sanitizeForLLM($type['name'], true).' (type '.$type['type'].")\n"
            .Str::sanitizeForLLM($type['description'], true)."\n"
            .'- Boxes: '.$list($type['boxes'])."\n"
            .'- Statuses: '.$list($type['statuses'])."\n"
            .'- Relates to: '.$list($type['relates'])."\n"
            .'- Text fields: '.$list($type['fields'])."\n";
    }
}
