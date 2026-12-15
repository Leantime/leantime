<?php

namespace Leantime\Domain\Timesheets\Tools;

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
 * Get timesheet entries for an entire project.
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetProjectTimesheetsTool extends Tool
{
    public function __construct(
        private Timesheets $timesheetsService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'projectId' => $schema->integer()
                ->description('Project ID to get timesheets for.')
                ->required(),
            'dateFrom' => $schema->string()
                ->description('Start date in ISO8601 format.')
                ->required(),
            'dateTo' => $schema->string()
                ->description('End date in ISO8601 format.')
                ->required(),
            'userId' => $schema->integer()
                ->description('Only this person\'s entries. Without it, everyone\'s.'),
        ];
    }

    public function name(): string
    {
        return 'getProjectTimesheets';
    }

    public function title(): string
    {
        return 'Get Project Timesheets';
    }

    public function description(): string
    {
        return 'Gets timesheet entries for an entire project. Everyone\'s time needs the permission to see others\' timesheets (company managers and up by default); with userId set to your own ID, only your own entries, which needs only the permission to see your own time.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $projectId = (int) ($arguments['projectId'] ?? 0);

        $fromDate = dtHelper()->parseUserDateTime($arguments['dateFrom']);
        $toDate = dtHelper()->parseUserDateTime($arguments['dateTo']);
        $userId = ($arguments['userId'] ?? null);

        // The service checks it: timesheets.manage for everyone's or someone else's time,
        // timesheets.view for your own. So custom roles apply.
        try {
            $timesheets = $this->timesheetsService->getAll(
                dateFrom: $fromDate,
                dateTo: $toDate,
                projectId: $projectId,
                userId: $userId
            );
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if (empty($timesheets)) {
            return Response::text('No timesheet entries found for this project in the specified date range.');
        }

        // The project's name comes with the entries the service allowed: reading your own time
        // there needs no separate right to open the project.
        $projectName = Str::sanitizeForLLM((string) ($timesheets[0]['name'] ?? ''), true);
        $response = '## Project Timesheet Summary: '.($projectName !== '' ? $projectName : 'Project #'.$projectId)."\n";
        $response .= 'From: '.$fromDate->formatDateForUser().' to '.$toDate->formatDateForUser()."\n\n";

        $totalHours = 0;
        $userTotals = [];
        $ticketTotals = [];
        $kindTotals = [];

        foreach ($timesheets as $entry) {
            $hours = (float) $entry['hours'];
            $userName = $entry['firstname'].' '.$entry['lastname'];
            $entryUserId = $entry['userId'];
            $ticketId = $entry['ticketId'];
            $ticketTitle = $entry['headline'] ?? 'No ticket';
            $kind = $entry['kind'];

            $totalHours += $hours;

            if (! isset($userTotals[$entryUserId])) {
                $userTotals[$entryUserId] = [
                    'name' => $userName,
                    'hours' => 0,
                ];
            }
            $userTotals[$entryUserId]['hours'] += $hours;

            if (! isset($ticketTotals[$ticketId])) {
                $ticketTotals[$ticketId] = [
                    'title' => $ticketTitle,
                    'hours' => 0,
                ];
            }
            $ticketTotals[$ticketId]['hours'] += $hours;

            if (! isset($kindTotals[$kind])) {
                $kindTotals[$kind] = 0;
            }
            $kindTotals[$kind] += $hours;
        }

        $response .= '### Total Hours: '.number_format($totalHours, 2)."\n\n";

        $response .= "### Hours by Team Member\n";
        foreach ($userTotals as $user) {
            $response .= '- **'.$user['name'].'**: '.number_format($user['hours'], 2)." hours\n";
        }

        $response .= "\n### Hours by Task\n";
        foreach ($ticketTotals as $ticketId => $ticket) {
            $response .= '- **'.$ticket['title'].'**: '.number_format($ticket['hours'], 2)." hours\n";
        }

        $response .= "\n### Hours by Type\n";
        foreach ($kindTotals as $kindKey => $hours) {
            $kindLabel = $this->timesheetsService->getLoggableHourTypes()[$kindKey] ?? $kindKey;
            $response .= '- **'.__($kindLabel).'**: '.number_format($hours, 2)." hours\n";
        }

        return Response::text($response);
    }
}
