<?php

namespace Leantime\Domain\Install\Controllers;

use Illuminate\Contracts\Container\BindingResolutionException;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller as FrontcontrollerCore;
use Leantime\Domain\Install\Services\Install as InstallService;
use Leantime\Domain\Install\Services\UnfinishedInstall;
use Symfony\Component\HttpFoundation\Response;

class Update extends Controller
{
    private InstallService $installService;

    /**
     * init - initialize private variables
     */
    public function init(InstallService $installService)
    {
        $this->installService = $installService;
    }

    /**
     * get - handle get requests
     *
     * @params parameters or body of the request
     */
    public function get($params)
    {
        // An install that stopped partway has no version either, but there is nothing to update yet.
        if (app()->make(UnfinishedInstall::class)->state() !== null) {
            return FrontcontrollerCore::redirect(BASE_URL.'/install');
        }

        if (! $this->installService->needsUpdate()) {
            return FrontcontrollerCore::redirect(BASE_URL.'/auth/login');
        }

        $updatePage = self::dispatch_filter('customUpdatePage', 'install.update');

        return $this->tpl->display($updatePage, 'entry');
    }

    /**
     * @throws BindingResolutionException
     */
    public function post($params): Response
    {
        // The update page may still be open from before.
        if (app()->make(UnfinishedInstall::class)->state() !== null) {
            return FrontcontrollerCore::redirect(BASE_URL.'/install');
        }

        if (isset($_POST['updateDB'])) {
            $success = $this->installService->runUpdate();

            if (is_array($success) === true) {
                // Anyone can open this page, so the reasons in $success only go to the log.
                $failedStep = $this->installService->failedUpdateStep();
                $message = $failedStep === null
                    ? $this->language->__('notification.update_database_problem')
                    : sprintf($this->language->__('notification.update_stopped_at_step'), $failedStep['version'], $failedStep['finished']);

                $this->tpl->setNotification($message.self::dispatch_filter('problemHelp', '', ['problem' => 'database-update']), 'error');

                return FrontcontrollerCore::redirect(BASE_URL.'/install/update');
            }

            if ($success === true) {
                return FrontcontrollerCore::redirect(BASE_URL);
            }
        }

        $this->tpl->setNotification($this->language->__('notification.update_problem_contact_support'), 'error');

        return FrontcontrollerCore::redirect(BASE_URL.'/install/update');
    }
}
