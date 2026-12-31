<?php

namespace Leantime\Domain\Timesheets\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Timesheets\Services\Timesheets;

/**
 * Marks time entries as invoiced, and optionally as paid. Wraps Timesheets::markInvoiced().
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsOpenWorld(false)]
class MarkTimeInvoicedTool extends Tool
{
    private const MAX_ENTRIES = 500;

    public function __construct(
        private readonly Timesheets $timesheetsService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'entryIds' => $schema->array()
                ->items($schema->integer())
                ->description('IDs of the time entries, up to 500.')
                ->required(),
            'paid' => $schema->boolean()
                ->description('true to mark them as paid as well.'),
        ];
    }

    public function name(): string
    {
        return 'markTimeInvoiced';
    }

    public function title(): string
    {
        return 'Mark Time Invoiced';
    }

    public function description(): string
    {
        return 'Marks time entries as invoiced, and as paid when paid is true, with today\'s date, as the Invoiced and Paid columns on the timesheets screen show. Entries already invoiced keep their invoice date. Invoiced or paid entries can\'t be changed or deleted from an assistant afterwards. Needs the right to manage timesheets (managers and up) and access to each entry\'s project.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $raw = $request->get('entryIds');
        if (! is_array($raw) || $raw === [] || count($raw) > self::MAX_ENTRIES) {
            return Response::error('Give entryIds: 1 to '.self::MAX_ENTRIES.' time entry IDs. getTimeEntries lists them.');
        }

        $paid = $request->get('paid') === true;

        try {
            $result = $this->timesheetsService->markInvoiced($raw, $paid);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        $lines = ['Marked '.$result['invoiced'].' time '.($result['invoiced'] === 1 ? 'entry' : 'entries').' as invoiced'.($paid ? ' and '.$result['paid'].' as paid' : '').'.'];
        if ($result['alreadyInvoiced'] > 0) {
            $lines[] = $result['alreadyInvoiced'].' were already invoiced and keep their invoice date.';
        }
        // General work: the entries exist, so they aren't unknown.
        if ($result['withoutTodo'] !== []) {
            $one = count($result['withoutTodo']) === 1;
            $lines[] = 'Not marked, because '.($one ? 'it isn\'t' : 'they aren\'t').' on a to-do: time '.($one ? 'entry ' : 'entries ').implode(', ', $result['withoutTodo']).'. '.($one ? 'It' : 'They').' can be marked in All Timesheets.';
        }
        if ($result['unknown'] !== []) {
            $lines[] = 'No time entry with ID '.implode(', ', $result['unknown']).'.';
        }

        return Response::text(implode(' ', $lines));
    }
}
