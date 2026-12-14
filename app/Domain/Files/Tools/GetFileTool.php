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
use Leantime\Domain\Files\Services\Files;

/**
 * The text of a file attached in Leantime. Wraps Files::getFileForUser(), which checks the
 * caller may see the file.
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
        private Files $filesService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'fileKey' => $schema->string()
                ->description('The file key, as the file list shows it.')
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
        $fileKey = $request->get('fileKey');
        // The service matches the key exactly; this only keeps out what can't be a key.
        if (! is_string($fileKey) || $fileKey === '' || strlen($fileKey) > 255 || strpbrk($fileKey, "/\\\0") !== false) {
            return Response::error('Give fileKey: the file key from the file list.');
        }

        try {
            $file = $this->filesService->getFileForUser($fileKey, (int) session('userdata.id'));
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if ($file->getStatusCode() !== 200) {
            return Response::error('There is no file with that key, or you can\'t see it.');
        }

        $name = self::fileName((string) $file->headers->get('Content-Disposition'));
        $type = strtolower(trim(explode(';', (string) $file->headers->get('Content-Type'))[0]));
        $content = (string) $file->getContent();
        $size = strlen($content);

        $head = mb_strcut($content, 0, self::MAX_BYTES, 'UTF-8');
        $isText = (str_starts_with($type, 'text/') || in_array($type, self::TEXT_TYPES, true))
            && mb_check_encoding($head, 'UTF-8');
        if (! $isText) {
            return Response::text("{$name} · {$type} · ".format($size)->formatBytes().'. It can\'t be read as text.');
        }

        $text = Str::sanitizeForLLM($head);
        $header = $size > self::MAX_BYTES
            ? "{$name} · the first ".format(self::MAX_BYTES)->formatBytes().' of '.format($size)->formatBytes().':'
            : "{$name} · ".format($size)->formatBytes().':';

        return Response::text($header."\n\n".$text);
    }

    /**
     * The file's own name from its Content-Disposition header.
     */
    private static function fileName(string $disposition): string
    {
        if (preg_match("/filename\\*=UTF-8''([^;]+)/i", $disposition, $match) === 1) {
            return Str::sanitizeForLLM(rawurldecode($match[1]), true);
        }

        if (preg_match('/filename="?([^";]+)"?/i', $disposition, $match) === 1) {
            return Str::sanitizeForLLM($match[1], true);
        }

        return 'The file';
    }
}
