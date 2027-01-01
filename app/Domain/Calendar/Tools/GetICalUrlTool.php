<?php

namespace Leantime\Domain\Calendar\Tools;

use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Domain\Calendar\Services\Calendar;

/**
 * Get the iCal URL for the user calendar.
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetICalUrlTool extends Tool
{
    public function __construct(
        private readonly Calendar $calendarService,
    ) {}

    public function name(): string
    {
        return 'getICalUrl';
    }

    public function title(): string
    {
        return 'Get iCal URL';
    }

    public function description(): string
    {
        return 'Gets the iCal URL for the user calendar.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(): Response
    {
        try {
            $url = $this->calendarService->getICalUrl();

            return Response::text($url);
        } catch (\Exception) {
            return Response::error('You have no iCal URL yet. Make one in Leantime: open My Calendar, select Export, then Generate iCal URL.');
        }
    }
}
