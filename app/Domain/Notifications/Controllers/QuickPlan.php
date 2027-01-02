<?php

declare(strict_types=1);

namespace Leantime\Domain\Notifications\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Domain\Notifications\Services\QuickPlan as QuickPlanService;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Symfony\Component\HttpFoundation\Response;

/**
 * The "Set a quick plan for tomorrow?" dialog (#/notifications/quickPlan), opened from the bell.
 * Picks save through {@see \Leantime\Domain\Notifications\Hxcontrollers\QuickPlan}.
 */
class QuickPlan extends Controller
{
    private QuickPlanService $quickPlan;

    public function init(QuickPlanService $quickPlan): void
    {
        $this->quickPlan = $quickPlan;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    #[RequiresPermission(TicketsPermissions::VIEW, entityScoped: true)]
    public function get($params): Response
    {
        $this->tpl->assign('panel', $this->quickPlan->getPanel());

        return $this->tpl->displayPartial('notifications.quickPlan');
    }
}
