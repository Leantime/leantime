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
use Leantime\Core\Support\PeopleText;
use Leantime\Domain\Wiki\Services\Wiki;

/**
 * Reads one doc. Wraps Wiki::getArticle().
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetDocTool extends Tool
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
            'id' => $schema->integer()
                ->description('ID of the doc to read.')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'getDoc';
    }

    public function title(): string
    {
        return 'Get Doc';
    }

    public function description(): string
    {
        return 'Reads a doc: title, content (HTML), status (published or draft), tags and when it was last changed.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $id = (int) $request->get('id');
        $doc = $this->wikiService->getArticle($id, (int) $request->get('projectId'));

        // getArticle() falls back to the project's featured doc when the id isn't found.
        if (! $doc || (int) $doc->id !== $id) {
            return Response::error('There is no doc with that ID in this project, or you can\'t see it.');
        }

        return Response::text(Str::toMarkdown([
            'id' => (int) $doc->id,
            'title' => (string) $doc->title,
            'status' => (string) $doc->status,
            'tags' => (string) ($doc->tags ?? ''),
            'modified' => format($doc->modified ?? '')->isoDateTimeWithOffset(),
            'content' => PeopleText::wrap($doc->description ?? ''),
        ]));
    }
}
