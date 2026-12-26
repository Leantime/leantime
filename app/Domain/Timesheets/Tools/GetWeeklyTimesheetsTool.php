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
 * Get a weekly view of timesheet entries.
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetWeeklyTimesheetsTool extends Tool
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
            'weekStart' => $schema->string()
                ->description('A day in the week, YYYY-MM-DD or in your date format. The week runs Monday to Sunday, as on My Timesheets.')
                ->required(),
            'projectId' => $schema->integer()
                ->description('Project ID to filter by (optional).'),
            'userId' => $schema->integer()
                ->description('Whose time. Without it (or with 0), your own. Someone else\'s time needs the permission to see others\' timesheets (company managers and up by default).'),
        ];
    }

    public function name(): string
    {
        return 'getWeeklyTimesheets';
    }

    public function title(): string
    {
        return 'Get Weekly Timesheets';
    }

    public function description(): string
    {
        return 'Gets a weekly view of timesheet entries.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $currentUserId = (int) session('userdata.id');

        // User ID 0 (or omitted) means the current user per server instructions. Someone else's
        // time needs timesheets.manage: the service checks it, so custom roles apply.
        $userId = (int) ($arguments['userId'] ?? 0) ?: $currentUserId;

        // Monday to Sunday, as My Timesheets shows the week (not the language's first day).
        $fromDate = TimesheetDateRange::weekOf($arguments['weekStart'] ?? null);
        if ($fromDate === null) {
            return Response::error('Give weekStart as a day in the week, YYYY-MM-DD or in the person\'s date format.');
        }
        $projectId = ($arguments['projectId'] ?? null);
        $targetUserId = $userId;

        try {
            $timesheetGroups = $this->timesheetsService->getWeeklyTimesheets(
                projectId: $projectId ?? -1,
                fromDate: $fromDate,
                userId: $targetUserId
            );
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if ($timesheetGroups === []) {
            return Response::text('No timesheet entries found for the specified week.');
        }

        $weekEnd = $fromDate->addDays(6);
        $response = "## Weekly Timesheet\n";
        $response .= 'Week of '.$fromDate->formatDateForUser().' to '.$weekEnd->formatDateForUser()."\n\n";

        // The headings come from the week's own dates, so each column says which day it is.
        $headings = [];
        for ($i = 0; $i < 7; $i++) {
            $day = $fromDate->addDays($i);
            $headings[] = $day->format('D').' '.$day->formatDateForUser();
        }
        $response .= '| Task | Type | '.implode(' | ', $headings)." | Total |\n";
        $response .= '|------|------|'.str_repeat('-----|', 7)."-------|\n";

        $dailyTotals = [0, 0, 0, 0, 0, 0, 0];
        $grandTotal = 0;

        foreach ($timesheetGroups as $group) {
            $row = '| '.($group['headline'] ?? 'No task').' | '.$group['kind'].' |';

            for ($i = 1; $i <= 7; $i++) {
                $hours = $group["day{$i}"]['hours'] ?? 0;
                $row .= ' '.($hours > 0 ? number_format($hours, 1) : '-').' |';
                $dailyTotals[$i - 1] += $hours;
            }

            $row .= ' '.number_format($group['rowSum'], 1).' |';
            $grandTotal += $group['rowSum'];

            $response .= $row."\n";
        }

        $response .= '| **Daily Totals** | | ';
        foreach ($dailyTotals as $total) {
            $response .= '**'.number_format($total, 1).'** | ';
        }
        $response .= '**'.number_format($grandTotal, 1)."** |\n\n";

        return Response::text($response);
    }
}
