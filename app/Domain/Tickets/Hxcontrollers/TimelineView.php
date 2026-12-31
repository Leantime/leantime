<?php

declare(strict_types=1);

namespace Leantime\Domain\Tickets\Hxcontrollers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\HtmxController;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Leantime\Domain\Tickets\Services\TimelineViewSettings;
use Symfony\Component\HttpFoundation\Response;

/**
 * Saves what a person sees on a project's Timeline. The chart is drawn from the page's data, so a
 * save asks HTMX to load the page again.
 */
class TimelineView extends HtmxController
{
    protected static string $view = 'tickets::partials.timelineViewMenu';

    private TimelineViewSettings $timelineViewSettings;

    public function init(TimelineViewSettings $timelineViewSettings): void
    {
        $this->timelineViewSettings = $timelineViewSettings;
    }

    /**
     * Stores the settings for the project the menu was shown for; the service checks the access to it.
     *
     * @return Response Empty response that loads the page again (or shows an error toast).
     */
    #[RequiresPermission(TicketsPermissions::VIEW, entityScoped: true)]
    public function save(): Response
    {
        if (! $this->incomingRequest->isMethod('POST')) {
            return $this->tpl->emptyResponse(405);
        }

        $projectId = (int) filter_var($this->incomingRequest->input('projectId'), FILTER_VALIDATE_INT);

        $saved = $projectId > 0 && $this->timelineViewSettings->saveForCurrentUser(
            $projectId,
            $this->incomingRequest->input('show'),
            (bool) $this->incomingRequest->input('finished', false),
            (bool) $this->incomingRequest->input('lines', false),
        );

        if (! $saved) {
            $this->tpl->setNotification($this->language->__('short_notifications.not_saved'), 'error');

            return $this->tpl->emptyResponse();
        }

        return new Response('', Response::HTTP_OK, $this->reloadHeaders());
    }

    /**
     * Loads the page again. An old link with showTasks shows everything whatever is chosen, so the page
     * then opens without it.
     *
     * @return array<string, string>
     */
    private function reloadHeaders(): array
    {
        parse_str((string) parse_url((string) $this->incomingRequest->headers->get('HX-Current-URL'), PHP_URL_QUERY), $query);
        if (! isset($query['showTasks'])) {
            return ['HX-Refresh' => 'true'];
        }

        unset($query['showTasks']);

        return ['HX-Redirect' => BASE_URL.'/tickets/roadmap'.($query === [] ? '' : '?'.http_build_query($query))];
    }
}
