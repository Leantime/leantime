<?php

namespace Leantime\Domain\Auth\Controllers;

use Illuminate\Contracts\Container\BindingResolutionException;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller as FrontcontrollerCore;
use Leantime\Core\UI\Theme;
use Leantime\Domain\Auth\Services\Auth as AuthService;
use Leantime\Domain\Auth\Services\Onboarding as OnboardingService;
use Symfony\Component\HttpFoundation\Response;

class UserInvite extends Controller
{
    /**
     * The sign-up has three screens: account (1), "Make it yours" (3) and finish (5).
     * The numbers are kept from the old five-step flow so links and half-finished
     * sign-ups from before still land on a real screen.
     */
    public const STEP_PERSONALIZE = 3;

    public const STEP_FINISH = 5;

    public const MOBILE_APP_GUIDE = 'https://docs.leantime.io/using-leantime/mobile-app/';

    /**
     * Maps a requested step to the screen that shows it now: the old theme step (2)
     * goes to "Make it yours" and the old routine step (4) to the finish.
     */
    public static function currentStep(int $step): int
    {
        return match (true) {
            $step <= 1 => 1,
            $step <= self::STEP_PERSONALIZE => self::STEP_PERSONALIZE,
            default => self::STEP_FINISH,
        };
    }

    private AuthService $authService;

    private OnboardingService $onboardingService;

    private Theme $themeCore;

    /**
     * init - initializes the objects for the class
     *
     *
     * @param  AuthService  $authService  The AuthService object
     * @param  OnboardingService  $onboardingService  The Onboarding service object
     * @param  Theme  $theme  The Theme object
     *
     * @throws \Exception
     */
    public function init(
        AuthService $authService,
        OnboardingService $onboardingService,
        Theme $theme
    ): void {
        $this->authService = $authService;
        $this->onboardingService = $onboardingService;
        $this->themeCore = $theme;
    }

    /**
     * get - handle get requests
     *
     *
     *
     *
     * @throws \Exception
     */
    public function get(array $params): Response
    {
        if (isset($params['id']) === true) {

            $inviteId = htmlspecialchars($params['id']);
            $user = $this->authService->getUserByInviteLink($params['id']);

            if (! $user) {
                return FrontcontrollerCore::redirect(BASE_URL.'/auth/login');
            }

            $inviteSettings = $this->onboardingService->getInviteSettings($user);

            array_map([$this->tpl, 'assign'], array_keys($inviteSettings), array_values($inviteSettings));

            $this->tpl->assign('user', $user);
            $this->tpl->assign('themeCore', $this->themeCore);
            $this->tpl->assign('inviteId', $inviteId);

            if (isset($_GET['step']) && is_numeric($_GET['step'])) {
                $step = self::currentStep((int) $_GET['step']);
                if ($step !== (int) $_GET['step']) {
                    return FrontcontrollerCore::redirect(BASE_URL.'/auth/userInvite/'.$inviteId.'?step='.$step);
                }

                return $this->tpl->display($step === 1 ? 'auth.userInvite' : 'auth.userInvite'.$step, 'entry');
            }

            return $this->tpl->display('auth.userInvite', 'entry');
        }

        return FrontcontrollerCore::redirect(BASE_URL.'/errors/error404');
    }

    /**
     * post - handle post requests
     *
     *
     *
     *
     * @throws BindingResolutionException
     */
    public function post(array $params): Response
    {

        $invitationId = $params['id'] ?? '';

        $userInvite = $this->authService->getUserByInviteLink($invitationId);
        if (! $userInvite) {
            return FrontcontrollerCore::redirect(BASE_URL.'/auth/login');
        }

        // Step 1
        if (isset($_POST['saveAccount']) && isset($_POST['step'])) {

            $result = $this->onboardingService->saveAccount(
                $userInvite,
                $_POST['name'] ?? '',
                $_POST['jobTitle'] ?? '',
                $_POST['password'] ?? ''
            );

            if ($result === 'weak') {
                $this->tpl->setNotification(
                    $this->language->__('notification.password_not_strong_enough'),
                    'error'
                );

                return FrontcontrollerCore::redirect(BASE_URL.'/auth/userInvite/'.$invitationId);
            }

            if ($result === 'saved') {
                return FrontcontrollerCore::redirect(BASE_URL.'/auth/userInvite/'.$invitationId.'?step='.self::STEP_PERSONALIZE);
            } else {
                $this->tpl->setNotification(
                    $this->language->__('notifications.problem_updating_user'),
                    'error'
                );
            }
        }

        // Kept for a step-2 form that was open before the sign-up got shorter.
        if (isset($_POST['step']) && $_POST['step'] == 2) {

            $this->onboardingService->saveThemeChoice($userInvite, $_POST['theme'], $_POST['themeFont']);

            return FrontcontrollerCore::redirect(BASE_URL.'/auth/userInvite/'.$invitationId.'?step=3');
        }

        if (isset($_POST['step']) && $_POST['step'] == 3) {

            $this->onboardingService->saveColorChoice(
                $userInvite,
                $_POST['colormode'] ?? 'light',
                $_POST['colorscheme'] ?? 'themeDefault'
            );

            // The "Make it yours" step also holds the font; the theme stays as it is.
            if (isset($_POST['themeFont']) && is_string($_POST['themeFont'])) {
                $this->onboardingService->saveThemeChoice(
                    $userInvite,
                    $this->themeCore->getActive(),
                    $_POST['themeFont']
                );
            }

            return FrontcontrollerCore::redirect(BASE_URL.'/auth/userInvite/'.$invitationId.'?step='.self::STEP_FINISH);
        }

        // Kept for a step-4 form that was open before the sign-up got shorter.
        if (isset($_POST['step']) && $_POST['step'] == 4) {

            $this->onboardingService->saveSchedule(
                $userInvite,
                $_POST['daySchedule-workStart'] ?? '',
                $_POST['daySchedule-lunch'] ?? '',
                $_POST['daySchedule-workEnd'] ?? ''
            );

            return FrontcontrollerCore::redirect(BASE_URL.'/auth/userInvite/'.$invitationId.'?step=5');
        }

        if (isset($_POST['step']) && $_POST['step'] == 5) {

            // The password from step 1 isn't in this session (the steps were finished in another
            // browser session). Logging in with it resumes the onboarding (see Login::post()).
            if (! $this->onboardingService->canCompleteOnboarding($userInvite)) {
                $this->tpl->setNotification(
                    $this->language->__('notifications.log_in_to_finish_setup'),
                    'info'
                );

                return FrontcontrollerCore::redirect(BASE_URL.'/auth/login');
            }

            $this->tpl->setNotification(
                $this->language->__('notifications.you_are_active'),
                'success',
                'user_activated'
            );

            $loggedIn = $this->onboardingService->completeOnboarding($userInvite);

            // "Get the phone app" finishes the sign-up too, then opens the guide to the app.
            if ($loggedIn && ($_POST['next'] ?? '') === 'app') {
                return FrontcontrollerCore::redirect(self::MOBILE_APP_GUIDE);
            }

            if ($loggedIn) {
                return FrontcontrollerCore::redirect(BASE_URL.'/dashboard/home');
            } else {
                return FrontcontrollerCore::redirect(BASE_URL.'/auth/login');
            }
        }

        return FrontcontrollerCore::redirect(BASE_URL.'/auth/userInvite/'.$invitationId);
    }
}
