<?php

namespace Leantime\Domain\Timesheets\Tools;

use Carbon\Exceptions\InvalidArgumentException as UnreadableDate;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Timesheets\Services\Timesheets;

/**
 * Log time for a specific ticket.
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsOpenWorld(false)]
class LogTimeTool extends Tool
{
    public function __construct(
        private readonly Timesheets $timesheetsService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'ticketId' => $schema->integer()
                ->description('ID of the ticket to log time for.')
                ->required(),
            'hours' => $schema->number()
                ->description('The hours worked, as a number above 0 and at most 24, for example 1.5 for an hour and a half.')
                ->required(),
            'date' => $schema->string()
                ->description('The day the time was worked, YYYY-MM-DD or in your date format, or an ISO 8601 datetime.')
                ->required(),
            'kind' => $schema->string()
                ->enum(array_keys($this->timesheetsService->getLoggableHourTypes()))
                ->description('Type of work. Ask the person when it isn\'t clear which one, and whether the work is billable.')
                ->required(),
            'description' => $schema->string()
                ->description('Description of the work performed.'),
        ];
    }

    public function name(): string
    {
        return 'logTime';
    }

    public function title(): string
    {
        return 'Log Time';
    }

    public function description(): string
    {
        return 'Logs time for a specific ticket.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        // The same limits as editTimeEntry. Text like "1:30" or "1h 30m" would otherwise be
        // stored as 1 without a word. Missing hours go on to the service, which names them.
        $hours = $arguments['hours'] ?? null;
        if ($hours !== null) {
            $hours = self::readHours($hours);
            if ($hours === null) {
                return Response::error('Give hours as a number above 0 and at most 24, for example 1.5 for an hour and a half.');
            }
        }

        try {
            $ticketId = (int) ($arguments['ticketId'] ?? 0);
            $params = [
                'date' => ($arguments['date'] ?? null),
                'hours' => $hours,
                'kind' => ($arguments['kind'] ?? null),
                'description' => ($arguments['description'] ?? ''),
            ];

            $result = $this->timesheetsService->logTime($ticketId, $params);

            if ($result) {
                return Response::text("Time entry successfully logged: {$hours} hours on ticket #{$ticketId}.");
            }

            return Response::error('Failed to log time entry. Please check the provided information.');
        } catch (LeantimeExceptionInterface $e) {
            // Missing date, hours or kind, no access to the to-do, time tracking off for its
            // project: the service's own message says which.
            return Response::error($e->getClientMessage());
        } catch (UnreadableDate) {
            // Carbon's InvalidFormatException and InvalidDateException both implement this.
            return Response::error('The date could not be read. Use YYYY-MM-DD, or a date and time like 2026-12-10T09:00:00.');
        } catch (\Exception $e) {
            Log::error('Error logging time: '.$e->getMessage());

            return Response::error('Failed to log time entry. Please try again.');
        }
    }

    /**
     * The hours as a number above 0 and at most 24, or null when they are anything else (text,
     * a list, true or false, zero, negative, more than a day).
     */
    private static function readHours(mixed $hours): ?float
    {
        if (is_bool($hours) || is_array($hours)) {
            return null;
        }

        $number = filter_var($hours, FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE);

        return $number !== null && is_finite($number) && $number > 0 && $number <= 24 ? $number : null;
    }
}
