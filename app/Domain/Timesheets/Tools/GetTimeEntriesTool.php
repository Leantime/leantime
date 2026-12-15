<?php

namespace Leantime\Domain\Timesheets\Tools;

use Carbon\Exceptions\InvalidArgumentException as UnreadableDate;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Timesheets\Services\Timesheets;

/**
 * Time entries one by one, with their ids and whether each is invoiced or paid.
 * Wraps Timesheets::getAll().
 */
#[IsReadOnly]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetTimeEntriesTool extends Tool
{
    private const STATUS = ['any', 'yes', 'no'];

    public function __construct(
        private Timesheets $timesheetsService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'dateFrom' => $schema->string()
                ->description('First day, YYYY-MM-DD.')
                ->required(),
            'dateTo' => $schema->string()
                ->description('Last day, YYYY-MM-DD.')
                ->required(),
            'projectId' => $schema->integer()
                ->description('Only entries in this project.'),
            'everyone' => $schema->boolean()
                ->description('true for everyone\'s entries (needs the right to manage timesheets); otherwise only your own.'),
            'invoiced' => $schema->string()
                ->enum(self::STATUS)
                ->description('yes for invoiced entries only, no for entries not invoiced yet, any for both (default).'),
            'paid' => $schema->string()
                ->enum(['any', 'yes'])
                ->description('yes for paid entries only, any for all (default).'),
        ];
    }

    public function name(): string
    {
        return 'getTimeEntries';
    }

    public function title(): string
    {
        return 'Get Time Entries';
    }

    public function description(): string
    {
        return 'Lists time entries one by one: entry ID, day, person, to-do, project, hours, type of work, description, and whether it is invoiced or paid, with total hours and hours not invoiced yet. Entry IDs are what changing, deleting or marking entries as invoiced takes.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $dateFrom = $request->get('dateFrom');
        $dateTo = $request->get('dateTo');
        try {
            if (! is_string($dateFrom) || ! is_string($dateTo) || dtHelper()->isImpossibleDay($dateFrom) || dtHelper()->isImpossibleDay($dateTo)) {
                throw new InvalidFormatException('Not a date');
            }
            // The user's whole days, as UTC: entries are stored in UTC.
            $from = dtHelper()->parseUserDateTime($dateFrom)->startOfDay()->setToDbTimezone();
            $to = dtHelper()->parseUserDateTime($dateTo)->endOfDay()->setToDbTimezone();
        } catch (UnreadableDate) {
            return Response::error('Give dateFrom and dateTo as YYYY-MM-DD.');
        }

        $projectId = $request->get('projectId') === null ? -1 : filter_var($request->get('projectId'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        if ($projectId === null) {
            return Response::error('projectId must be a project ID.');
        }

        $invoiced = $request->get('invoiced') ?? 'any';
        $paid = $request->get('paid') ?? 'any';
        if (! in_array($invoiced, self::STATUS, true) || ! in_array($paid, ['any', 'yes'], true)) {
            return Response::error('invoiced is any, yes or no; paid is any or yes.');
        }

        try {
            $entries = $this->timesheetsService->getAll(
                dateFrom: $from,
                dateTo: $to,
                projectId: $projectId,
                userId: $request->get('everyone') === true ? null : (int) session('userdata.id'),
                invEmpl: ['any' => '-1', 'yes' => '1', 'no' => '0'][$invoiced],
                paid: $paid === 'yes' ? '1' : '-1',
            );
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if (empty($entries)) {
            return Response::text('No time entries match.');
        }

        $total = 0.0;
        $notInvoiced = 0.0;
        $lines = [];
        foreach ($entries as $entry) {
            $hours = (float) $entry['hours'];
            $total += $hours;
            $isInvoiced = (int) ($entry['invoicedEmpl'] ?? 0) === 1;
            if (! $isInvoiced) {
                $notInvoiced += $hours;
            }

            $status = $isInvoiced ? 'invoiced' : 'not invoiced';
            if ((int) ($entry['paid'] ?? 0) === 1) {
                $status .= ', paid';
            }

            $line = '- #'.$entry['id'].' · '.dtHelper()->parseDbDateTime($entry['workDate'])->setToUserTimezone()->format('Y-m-d')
                .' · '.Str::sanitizeForLLM(trim($entry['firstname'].' '.$entry['lastname']), true)
                .' · to-do #'.(int) $entry['ticketId'].' '.Str::sanitizeForLLM((string) ($entry['headline'] ?? ''), true)
                .' ('.Str::sanitizeForLLM((string) $entry['name'], true).')'
                .' · '.$hours.' h · '.Str::sanitizeForLLM((string) $entry['kind'], true).' · '.$status;

            $description = Str::sanitizeForLLM((string) ($entry['description'] ?? ''), true);
            if (trim($description) !== '') {
                $line .= ' · '.$description;
            }
            $lines[] = $line;
        }

        return Response::text(count($entries).' entries, '.$total.' hours ('.$notInvoiced." not invoiced yet):\n".implode("\n", $lines));
    }
}
