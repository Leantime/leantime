<?php

namespace Leantime\Domain\Connector\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Imports a file the person has checked with previewImport, through the same review as the
 * import page: nothing is saved while anything needs a fix or a choice.
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsOpenWorld(true)]
class ImportRowsTool extends Tool
{
    use ImportToolSupport;

    /**
     * Get the tool name.
     */
    public function name(): string
    {
        return 'importRows';
    }

    /**
     * Get the tool's display title.
     */
    public function title(): string
    {
        return 'Import rows';
    }

    /**
     * Get the tool description.
     */
    public function description(): string
    {
        return 'Imports a CSV export (or rows) into Leantime, after previewImport and only once the person agreed to what it showed. '
            .'Pass the same file, entity, projectId and match as for previewImport, plus the person\'s answers in choices, importedBefore, epics, lists, newSprints and completed. '
            .'Rows with an Id, or rows imported before with importedBefore "update", change existing to-dos. '
            .'Nothing is imported while anything needs a fix or a choice: the answer then lists what is left, as previewImport does. '
            .'The project team gets one summary notification per project, not one per row. Only administrators and owners can import.';
    }

    /**
     * Define the tool input schema.
     *
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return $this->importSchema($schema);
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $this->importArguments($request->all());
        if (is_string($arguments)) {
            return Response::error($arguments);
        }

        return $this->answer(function () use ($arguments): Response {
            ['result' => $result, 'review' => $review] = $this->importReview->importRows(...$arguments);
            if ($result === null) {
                return Response::json(['imported' => 0, 'notImported' => 'Something still needs a fix or a choice. Nothing was imported.'] + $this->previewData($review));
            }

            return Response::json([
                'imported' => $result->imported,
                'updated' => $result->updated,
                'milestones' => $result->milestones,
                'milestonesUpdated' => $result->milestonesUpdated,
                'sprintsCreated' => $result->sprints,
                'statusesCreated' => $result->statuses,
                'failed' => $result->failures,
                // What plugins did with the import, e.g. where the custom field values went.
                'notes' => $result->notes,
                'projects' => array_values($review['table']['projects'] ?? []),
            ]);
        });
    }
}
