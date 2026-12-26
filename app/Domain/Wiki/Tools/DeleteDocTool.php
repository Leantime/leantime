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
 * Deletes a doc for good. Wraps Wiki::deleteArticle().
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsOpenWorld(false)]
class DeleteDocTool extends Tool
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
                ->description('ID of the doc to delete.')
                ->required(),
            'confirm' => $schema->boolean()
                ->description('Whether the person has confirmed deleting this doc. Without true, nothing is deleted.'),
        ];
    }

    public function name(): string
    {
        return 'deleteDoc';
    }

    public function title(): string
    {
        return 'Delete Doc';
    }

    public function description(): string
    {
        return 'Deletes a doc for good; it can\'t be undone, and the project team loses it too. Nothing is deleted without confirm: true. A doc with sub-docs can\'t be deleted until they are moved or deleted.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $id = filter_var($request->get('id'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        if ($id === null) {
            return Response::error('Give id: the doc to delete. getDocs lists them.');
        }

        if ($request->get('confirm') !== true) {
            return Response::error('Nothing was deleted. Ask the person to confirm, then call deleteDoc again with confirm: true.');
        }

        try {
            $deleted = $this->wikiService->deleteArticle($id);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        return $deleted
            ? Response::text("Deleted doc {$id}.")
            : Response::error('There is no doc with that ID, or you can\'t delete it.');
    }
}
