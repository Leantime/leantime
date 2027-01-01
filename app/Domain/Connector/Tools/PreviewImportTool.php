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
 * Checks a file to import, as the import page's check step does, without saving anything.
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class PreviewImportTool extends Tool
{
    use ImportToolSupport;

    /**
     * Get the tool name.
     */
    public function name(): string
    {
        return 'previewImport';
    }

    /**
     * Get the tool's display title.
     */
    public function title(): string
    {
        return 'Preview an import';
    }

    /**
     * Get the tool description.
     */
    public function description(): string
    {
        return 'Checks a CSV export from another tool (Jira, Trello, Asana, a spreadsheet …) before importing it into Leantime, and saves nothing. '
            .'Leantime recognises known tools, matches the columns, translates their values (Jira statuses, priorities, story points, estimates in seconds), and lists what needs a choice. '
            .'Show the person what will happen (recognised, columns, choicesApplied, choicesNeeded, importedBefore, structure, problems) in plain words, ask them about every choice and anything unclear, '
            .'then call importRows with the same file and their answers. Call previewImport again after changing match or choices to see the result. '
            .'Only administrators and owners can import.';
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

        return $this->answer(fn (): Response => Response::json($this->previewData($this->importReview->reviewRows(...$arguments))));
    }
}
