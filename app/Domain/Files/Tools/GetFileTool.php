<?php

namespace Leantime\Domain\Files\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Core\Support\PeopleText;
use Leantime\Domain\Files\Services\Files;

/**
 * The start of a text file in Leantime. Wraps Files::getFileStart(), which checks the caller may
 * open the file and reads only the first 200 KB.
 */
#[IsReadOnly]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetFileTool extends Tool
{
    /** The most text returned, in bytes (200 KB). */
    public const MAX_BYTES = 200 * 1024;

    /** Content types read as text. */
    private const TEXT_TYPES = ['application/json', 'application/csv', 'application/xml'];

    public function __construct(
        private readonly Files $filesService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'fileId' => $schema->integer()
                ->description('ID of the file, as the file list shows it.')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'getFile';
    }

    public function title(): string
    {
        return 'Get File';
    }

    public function description(): string
    {
        return 'Reads a text file in Leantime (plain text, Markdown, CSV, JSON), up to the first 200 KB: any file the person can open, such as a to-do\'s or project\'s files, files in docs, or their own uploads. Other files, such as images, PDFs and Office documents, come back as their name, type and size only.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $fileId = filter_var($request->get('fileId'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        if (is_bool($request->get('fileId')) || $fileId === null || $fileId <= 0) {
            return Response::error('Give fileId: the file ID from the file list.');
        }

        try {
            // Only the first 200 KB is read, whatever the file's size.
            $file = $this->filesService->getFileStart($fileId, self::MAX_BYTES);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if ($file === false) {
            return Response::error('There is no file with that ID, or you can\'t see it.');
        }

        $name = Str::sanitizeForLLM($file['name'], true);
        $type = strtolower(trim(explode(';', $file['type'])[0]));
        $head = $file['content'];

        $isText = $head !== null && (str_starts_with($type, 'text/') || in_array($type, self::TEXT_TYPES, true));
        if (! $isText) {
            return Response::text("{$name} · {$type} · ".format($file['size'])->formatBytes().'. It can\'t be read as text.');
        }

        $header = $file['size'] > self::MAX_BYTES
            ? "{$name} · the first ".format(self::MAX_BYTES)->formatBytes().' of '.format($file['size'])->formatBytes().':'
            : "{$name} · ".format($file['size'])->formatBytes().':';

        // What someone wrote in the file: in a marked block, as the other tools return descriptions,
        // comments and docs.
        $written = PeopleText::wrap($head);
        if ($written === '') {
            // Cleaning can leave nothing of a file that isn't empty, e.g. one with only {{name}}.
            $written = trim($head) === '' ? 'The file is empty.' : 'None of its text can be shown.';
        }

        return Response::text($header."\n\n".$written);
    }
}
