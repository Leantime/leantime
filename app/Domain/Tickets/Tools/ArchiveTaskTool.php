<?php

namespace Leantime\Domain\Tickets\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Tickets\Services\Tickets;

/**
 * Archives a to-do: it leaves the boards and lists but is kept, with its time and comments.
 * Wraps Tickets::archiveTicket().
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsIdempotent]
#[IsOpenWorld(true)]
class ArchiveTaskTool extends Tool
{
    /** The most to-dos one call archives. */
    public const MAX_IDS = 100;

    public function __construct(
        private readonly Tickets $ticketsService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()
                ->description('ID of the to-do to archive. Give id or ids.'),
            'ids' => $schema->array()->items($schema->integer())
                ->description('IDs of several to-dos to archive in one call, up to '.self::MAX_IDS.'. Give id or ids.'),
        ];
    }

    public function name(): string
    {
        return 'archiveTask';
    }

    public function title(): string
    {
        return 'Archive Task';
    }

    public function description(): string
    {
        return 'Archives a to-do: it gets the Archived status, which takes it off boards and to-do lists, and keeps its time entries and comments. '
            .'An archived to-do can be restored with the status it had before. '
            .'ids archives several to-dos in one call; each one is archived or refused on its own.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        if ($request->get('ids') !== null) {
            return $this->archiveMany($request->get('ids'), $request->get('id') !== null);
        }

        $id = filter_var($request->get('id'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        if (is_bool($request->get('id')) || $id === null || $id <= 0) {
            return Response::error('Give id (one to-do) or ids (several).');
        }

        try {
            $headline = $this->ticketsService->archiveTicket($id);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error(ToolErrorMessage::for($e));
        }

        return $headline === false
            ? Response::error('The to-do could not be archived.')
            : Response::text(TaskArchiveText::archived($id, $headline));
    }

    /**
     * Archives each to-do on its own through Tickets::archiveTicket(), so each one is checked
     * against the caller's rights in its project; one refusal doesn't stop the rest.
     */
    private function archiveMany(mixed $ids, bool $alsoGotId): Response
    {
        if ($alsoGotId) {
            return Response::error('Give id or ids, not both.');
        }

        if (! is_array($ids) || $ids === [] || ! array_is_list($ids)) {
            return Response::error('ids must be a list of to-do IDs.');
        }

        $valid = [];
        foreach ($ids as $id) {
            $int = is_bool($id) ? null : filter_var($id, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
            if ($int === null || $int <= 0) {
                return Response::error('ids must be a list of to-do IDs.');
            }
            $valid[$int] = true;
        }

        if (count($valid) > self::MAX_IDS) {
            return Response::error('Archive at most '.self::MAX_IDS.' to-dos in one call.');
        }

        $archived = [];
        $failed = [];
        foreach (array_keys($valid) as $id) {
            try {
                $headline = $this->ticketsService->archiveTicket($id);
            } catch (LeantimeExceptionInterface $e) {
                $failed[$id] = ToolErrorMessage::for($e);

                continue;
            } catch (\Throwable $e) {
                // Keep going, so the reply still says which to-dos were archived before this one.
                Log::error($e);
                $failed[$id] = 'The to-do could not be archived.';

                continue;
            }

            if ($headline === false) {
                $failed[$id] = 'The to-do could not be archived.';
            } else {
                $archived[$id] = $headline;
            }
        }

        $text = TaskArchiveText::archivedMany($archived, $failed);

        return $archived === [] ? Response::error($text) : Response::text($text);
    }
}
