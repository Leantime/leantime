<?php

namespace Leantime\Domain\Wiki\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Domain\Wiki\Services\Wiki;

/**
 * Adds content to the end of a doc. Wraps Wiki::appendToArticle().
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class AppendToDocTool extends Tool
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
            'id' => $schema->integer()
                ->description('ID of the doc to add to.')
                ->required(),
            'content' => $schema->string()
                ->description('Content to add at the end, as HTML.')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'appendToDoc';
    }

    public function title(): string
    {
        return 'Append To Doc';
    }

    public function description(): string
    {
        return 'Adds content to the end of a doc, keeping what is there (e.g. another guest, another packing-list item). The change shows in the doc\'s history.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $content = (string) $request->get('content');
        if (trim($content) === '') {
            return Response::error('There is nothing to add.');
        }

        return $this->wikiService->appendToArticle((int) $request->get('id'), $content)
            ? Response::text('Added to the doc.')
            : Response::error('There is no doc with that ID, or you can\'t edit it.');
    }
}
