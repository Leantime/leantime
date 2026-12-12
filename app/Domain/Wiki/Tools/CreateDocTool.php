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
use Leantime\Domain\Wiki\Models\Article;
use Leantime\Domain\Wiki\Services\Wiki;

/**
 * Creates a doc in a project's notebook. Wraps Wiki::createArticle().
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class CreateDocTool extends Tool
{
    public function __construct(
        private Wiki $wikiService,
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
            'title' => $schema->string()
                ->description('Doc title, e.g. "Guest list".')
                ->required(),
            'content' => $schema->string()
                ->description('Doc content as HTML.'),
            'notebookId' => $schema->integer()
                ->description('Notebook ID (see getDocs). Defaults to the project\'s first notebook.'),
            'parentId' => $schema->integer()
                ->description('Put the doc under this doc (see getDocs).'),
            'draft' => $schema->boolean()
                ->description('Keep it as a draft only you can see. Defaults to published (the project team can see it).'),
        ];
    }

    public function name(): string
    {
        return 'createDoc';
    }

    public function title(): string
    {
        return 'Create Doc';
    }

    public function description(): string
    {
        return 'Creates a doc in a project (for recipes, packing lists, guest lists, notes) and returns its id. Published by default, so the project team can see it.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $title = trim((string) $request->get('title'));
        if ($title === '') {
            return Response::error('The doc needs a title.');
        }

        $projectId = (int) $request->get('projectId');
        $notebookId = (int) ($request->get('notebookId') ?? 0);
        if ($notebookId <= 0) {
            // As the docs screen does: the project's first notebook (created if there is none).
            $notebooks = $this->wikiService->getAllProjectWikis($projectId) ?: [];
            $notebookId = (int) ($notebooks[0]->id ?? 0);
        } elseif ((int) ($this->wikiService->getWiki($notebookId)->projectId ?? 0) !== $projectId) {
            // The doc goes to the notebook's project: it has to be the project asked for.
            return Response::error('That notebook isn\'t in this project. Pick one from getDocs.');
        }

        $doc = app()->make(Article::class);
        $doc->canvasId = $notebookId;
        $doc->title = $title;
        $doc->description = (string) ($request->get('content') ?? '');
        $doc->author = session('userdata.id');
        $doc->status = $request->get('draft') ? 'draft' : 'published';
        $doc->parent = (int) ($request->get('parentId') ?? 0);
        $doc->data = 'far fa-file-alt';
        $doc->tags = '';

        try {
            $id = $this->wikiService->createArticle($doc);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if (! $id) {
            return Response::error('There is no notebook with that ID in this project, or you can\'t add docs to it.');
        }

        return Response::text("Doc created. ID: {$id}");
    }
}
