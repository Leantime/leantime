<?php

declare(strict_types=1);

namespace Leantime\Domain\Notifications\Hxcontrollers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\HxComponent;
use Leantime\Core\Events\Htmx\HtmxUiEvents;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Notifications\Services\QuickPlan as QuickPlanService;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Set a quick plan for tomorrow?": the question in the bell (fragment "bell", mounted in the head
 * menu) and the picks in the dialog it opens (fragment "body").
 *
 * Changes only accept POST: the Frontcontroller dispatches these actions on GET too, and a GET
 * skips the request-origin check. The services check each to-do's or project's own permissions.
 * Each request sends the day the page shows, so nothing is saved to another one after midnight.
 */
class QuickPlan extends HxComponent
{
    protected static string $view = 'notifications::partials.quickPlan';

    public static string $swap = 'innerHTML';

    private QuickPlanService $quickPlan;

    public function init(QuickPlanService $quickPlan): void
    {
        $this->quickPlan = $quickPlan;
    }

    public static function route(): string
    {
        return 'notifications/quickPlan';
    }

    #[RequiresPermission(TicketsPermissions::VIEW, entityScoped: true)]
    public function get(): string
    {
        $this->tpl->assign('ask', $this->quickPlan->shouldAsk());
        $this->tpl->assign('date', $this->quickPlan->tomorrow());

        return 'bell';
    }

    #[RequiresPermission(TicketsPermissions::EDIT, entityScoped: true)]
    public function add(): string|Response
    {
        return $this->change(fn () => $this->quickPlan->add($this->postedId('taskId')));
    }

    #[RequiresPermission(TicketsPermissions::EDIT, entityScoped: true)]
    public function remove(): string|Response
    {
        return $this->change(fn () => $this->quickPlan->remove($this->postedId('taskId')));
    }

    #[RequiresPermission(TicketsPermissions::CREATE, entityScoped: true)]
    public function addNew(): string|Response
    {
        $headline = (string) $this->incomingRequest->request->get('headline', '');
        $projectId = $this->postedId('projectId');
        // Shown again, in the open form, when it didn't save.
        $this->tpl->assign('typed', ['headline' => $headline, 'projectId' => $projectId]);

        return $this->change(fn () => $this->quickPlan->addNew($headline, $projectId));
    }

    /**
     * "Not today" and "That's my plan": the bell stops asking today, and the dialog closes.
     */
    #[RequiresPermission(TicketsPermissions::VIEW, entityScoped: true)]
    public function close(): string|Response
    {
        if (! $this->incomingRequest->isMethod('POST')) {
            return $this->tpl->emptyResponse(405);
        }

        if ($this->quickPlan->isTomorrow($this->postedDay())) {
            $this->quickPlan->closeForToday();
        }
        $this->tpl->assign('ask', false);
        $this->emit(HtmxUiEvents::ModalClose);

        return 'bell';
    }

    /**
     * Runs one change and shows the plan as it is afterwards, with a message when it didn't save.
     *
     * @param  \Closure(): void  $save
     */
    private function change(\Closure $save): string|Response
    {
        if (! $this->incomingRequest->isMethod('POST')) {
            return $this->tpl->emptyResponse(405);
        }

        $errorMessage = null;
        if ($this->quickPlan->isTomorrow($this->postedDay())) {
            try {
                $save();
            } catch (ValidationException|AuthorizationException) {
                $errorMessage = $this->language->__('quickplan.not_saved');
            }
        } else {
            $errorMessage = $this->language->__('quickplan.new_day');
        }

        $this->tpl->assign('errorMessage', $errorMessage);
        $this->tpl->assign('panel', $this->quickPlan->getPanel());
        $this->tpl->assign('redrawn', true);

        return 'body';
    }

    /** The day the page showed, as YYYY-MM-DD. */
    private function postedDay(): string
    {
        return (string) $this->incomingRequest->request->get('day', '');
    }

    /** A posted id, or 0 when it isn't a whole number. */
    private function postedId(string $name): int
    {
        return (int) filter_var($this->incomingRequest->request->get($name), FILTER_VALIDATE_INT);
    }
}
