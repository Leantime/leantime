<?php

namespace Leantime\Domain\Wiki\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Domain\Wiki\Services\Wiki;

/**
 * Lists a project's docs: each notebook with its docs. Wraps Wiki::getAllProjectWikis() and
 * Wiki::getAllWikiHeadlines().
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetDocsTool extends Tool
{
    public function __construct(
        private readonly Wiki $wikiService,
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
        return 'getDocs';
    }

    public function title(): string
    {
        return 'Get Docs';
    }

    public function description(): string
    {
        return 'Lists the docs of a project, grouped by notebook (id, title, parent doc). Read one with getDoc, add one with createDoc, add to one with appendToDoc.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $notebooks = $this->wikiService->getAllProjectWikis((int) $request->get('projectId')) ?: [];

        $response = "## Docs\n";
        foreach ($notebooks as $notebook) {
            $docs = $this->wikiService->getAllWikiHeadlines($notebook->id, (int) session('userdata.id')) ?: [];

            $response .= "\n### Notebook: ".Str::sanitizeForLLM((string) $notebook->title, true).' (notebookId '.(int) $notebook->id.")\n";
            if ($docs === []) {
                $response .= "No docs yet.\n";
            }
            foreach ($docs as $doc) {
                $parent = (int) ($doc->parent ?? 0);
                $response .= '- '.Str::sanitizeForLLM((string) $doc->title, true).' (id '.(int) $doc->id
                    .($parent > 0 ? ', under doc '.$parent : '')
                    .(($doc->status ?? '') === 'draft' ? ', draft' : '').")\n";
            }
        }

        return Response::text($response);
    }
}
