<?php

declare(strict_types=1);

namespace Leantime\Domain\Tickets\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Leantime\Domain\Tickets\Services\TodoExport;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Downloads to-dos, or the comments on them, as a CSV file (the Export menu of the to-do table).
 */
class Export extends Controller
{
    private TodoExport $export;

    /** @param  TodoExport  $export  Makes the files and checks what the person may see. */
    public function init(TodoExport $export): void
    {
        $this->export = $export;
    }

    /**
     * /tickets/export?content=todos|comments&projectId=5. Without a project: all the person can open.
     *
     * @param  array<string, mixed>  $params  The query.
     */
    #[RequiresPermission(TicketsPermissions::VIEW, entityScoped: true)]
    public function get(array $params): Response
    {
        $content = $params['content'] ?? 'todos';
        // An address with an empty or unreadable project is refused: it must not mean every project.
        $projectId = array_key_exists('projectId', $params)
            ? filter_var($params['projectId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : null;

        if ($projectId === false || ! in_array($content, ['todos', 'comments'], true)) {
            return new Response('Bad request', Response::HTTP_BAD_REQUEST, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $file = $content === 'comments' ? $this->export->comments($projectId) : $this->export->todos($projectId);

        $name = 'leantime-'.($content === 'comments' ? 'comments' : 'to-dos')
            .'-'.($projectId === null ? 'all-projects' : 'project-'.$projectId)
            .'-'.dtHelper()->userNow()->format('Y-m-d').'.csv';

        return new StreamedResponse(function () use ($file): void {
            fpassthru($file);
            fclose($file);
        }, Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
