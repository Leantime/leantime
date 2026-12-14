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
use Leantime\Core\Files\FileManager;
use Leantime\Domain\Files\Services\Files;

/**
 * The files attached to a to-do or a project. Wraps Files::getFilesByModule().
 */
#[IsReadOnly]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetFilesTool extends Tool
{
    /** What files can be listed for, and the module each is stored under. */
    private const TARGETS = ['task' => 'ticket', 'project' => 'project'];

    public function __construct(
        private Files $filesService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'attachedTo' => $schema->string()
                ->enum(array_keys(self::TARGETS))
                ->description('task (a to-do) or project.')
                ->required(),
            'id' => $schema->integer()
                ->description('The to-do or project ID.')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'getFiles';
    }

    public function title(): string
    {
        return 'Get Files';
    }

    public function description(): string
    {
        return 'Lists the files attached to a to-do or a project: file ID, name, who added it and when, and its file key, which reading a file takes.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $attachedTo = $request->get('attachedTo');
        if (! is_string($attachedTo) || ! isset(self::TARGETS[$attachedTo])) {
            return Response::error('attachedTo is task or project.');
        }

        $id = filter_var($request->get('id'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        if ($id === null || $id <= 0) {
            return Response::error('Give id: the to-do or project.');
        }

        try {
            $files = $this->filesService->getFilesByModule(self::TARGETS[$attachedTo], $id);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        $what = $attachedTo === 'task' ? "to-do #{$id}" : "project #{$id}";
        if (empty($files)) {
            return Response::text("No files on {$what}, or you can't see them.");
        }

        $lines = [];
        foreach ($files as $file) {
            $name = Str::sanitizeForLLM(FileManager::displayName((string) $file['realName'], (string) $file['extension']), true);
            $who = Str::sanitizeForLLM(trim(($file['firstname'] ?? '').' '.($file['lastname'] ?? '')), true);
            $added = dtHelper()->isValidDateString((string) ($file['rawDate'] ?? ''))
                ? dtHelper()->parseDbDateTime((string) $file['rawDate'])->setToUserTimezone()->format('Y-m-d')
                : '?';
            $lines[] = '- file #'.(int) $file['id'].' '.$name.' · added '.$added.($who !== '' ? ' by '.$who : '').' · file key '.$file['encName'];
        }

        return Response::text('Files on '.$what.":\n".implode("\n", $lines));
    }
}
