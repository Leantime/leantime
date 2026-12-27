<?php

namespace Leantime\Domain\Wiki\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Wiki\Services\Wiki;

/**
 * Changes some of a doc's fields and keeps the rest. Wraps Wiki::editArticle().
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsOpenWorld(false)]
class EditDocTool extends Tool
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
                ->description('ID of the doc to change.')
                ->required(),
            'title' => $schema->string()
                ->description('The new title.'),
            'content' => $schema->string()
                ->description('The new content, as HTML. It replaces all of the current content.'),
            'tags' => $schema->string()
                ->description('The new tags, separated by commas. Replaces the old ones; an empty string removes them.'),
            'status' => $schema->string()
                ->enum(Wiki::ARTICLE_STATUSES)
                ->description('draft (only its author sees it) or published (everyone in the project sees it).'),
            'parentId' => $schema->integer()
                ->description('ID of a doc in the same notebook to move this doc under, or 0 for the top level.'),
        ];
    }

    public function name(): string
    {
        return 'editDoc';
    }

    public function title(): string
    {
        return 'Edit Doc';
    }

    public function description(): string
    {
        return 'Changes a doc in a project: its title, content, tags, draft or published, or where it sits in its notebook. Fields left out stay as they are. Docs are shared with the project team, and each change is kept in the doc\'s history.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $id = filter_var($request->get('id'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        if ($id === null) {
            return Response::error('Give id: the doc to change. getDocs lists them.');
        }

        $changes = [];
        foreach (['title' => 'title', 'content' => 'description', 'tags' => 'tags', 'status' => 'status'] as $argument => $field) {
            $value = $request->get($argument);
            if ($value === null) {
                continue;
            }
            if (! is_string($value)) {
                return Response::error("{$argument} must be text.");
            }
            $changes[$field] = $value;
        }

        if ($request->get('parentId') !== null) {
            $parentId = filter_var($request->get('parentId'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
            if ($parentId === null || $parentId < 0) {
                return Response::error('parentId must be a doc ID, or 0 for the top level.');
            }
            $changes['parent'] = $parentId;
        }

        if ($changes === []) {
            return Response::error('Give at least one of title, content, tags, status or parentId.');
        }

        try {
            $saved = $this->wikiService->editArticle($id, $changes);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        return $saved
            ? Response::text("Saved doc {$id}.")
            : Response::error('There is no doc with that ID, or you can\'t edit it.');
    }
}
