<?php

namespace Leantime\Domain\Files\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Domain\Files\Services\Files;

/**
 * Attaches a file (a photo, a quote, a receipt) to a to-do or a project, from its contents or from
 * a link. Wraps Files::attachFileContent() / attachFileFromUrl(). Docs aren't offered: a file
 * uploaded for a doc is stored on the doc's project and the doc itself stays unchanged.
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(true)]
class AttachFileTool extends Tool
{
    /** What the tool calls a target => the Files module. */
    private const TARGETS = ['task' => 'ticket', 'project' => 'project'];

    public function __construct(
        private readonly Files $filesService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'attachTo' => $schema->string()
                ->description('What to attach it to: task (a to-do) or project.')
                ->required(),
            'id' => $schema->integer()
                ->description('The to-do or project ID.')
                ->required(),
            'fileName' => $schema->string()
                ->description('The file name to show, with its extension, e.g. "quote.pdf". Needed with content; with a url it defaults to the link\'s file name.'),
            'content' => $schema->string()
                ->description('The file itself, base64-encoded. Use this or url.'),
            'url' => $schema->string()
                ->description('A public http(s) link Leantime downloads the file from. Use this or content.'),
        ];
    }

    public function name(): string
    {
        return 'attachFile';
    }

    public function title(): string
    {
        return 'Attach File';
    }

    public function description(): string
    {
        return 'Attaches a file, such as a photo, a quote or a receipt, to a to-do or a project. '
            .'Send the file itself (content, base64) or a public link (url). The site\'s upload size limit and blocked file types apply.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $module = self::TARGETS[strtolower((string) $request->get('attachTo'))] ?? null;
        if ($module === null) {
            return Response::error('attachTo must be task or project.');
        }

        $id = (int) $request->get('id');
        $content = (string) ($request->get('content') ?? '');
        $url = trim((string) ($request->get('url') ?? ''));
        $fileName = trim((string) ($request->get('fileName') ?? ''));

        if ($content === '' && $url === '') {
            return Response::error('Send the file as content (base64) with a fileName, or a public link as url.');
        }

        if ($content !== '' && $url !== '') {
            return Response::error('Send either content or url, not both.');
        }

        if ($content !== '') {
            if ($fileName === '') {
                return Response::error('With content, give a fileName with its extension, e.g. "quote.pdf".');
            }
            $result = $this->filesService->attachFileContent($module, $id, $fileName, $content);
        } else {
            $result = $this->filesService->attachFileFromUrl($module, $id, $url, $fileName !== '' ? $fileName : null);
        }

        if (is_array($result)) {
            return Response::text('Attached '.($result['realName'] ?? 'the file').'. File ID: '.($result['fileId'] ?? ''));
        }

        return Response::error(is_string($result) ? $result : 'The file could not be attached.');
    }
}
