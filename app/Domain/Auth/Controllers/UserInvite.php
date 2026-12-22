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
     * The sign-up has five screens: the account (1), then four set-up questions, one per
     * screen: light or dark (2), how much on screen (3), text (4) and background (5). The last
     * one, or "Skip to My Work" on any of them, finishes the sign-up. Old step numbers from
     * links and half-finished sign-ups still land on a real screen.
     */
    public const STEP_ACCOUNT = 1;

    public const STEP_FIRST_SETUP = 2;

    public const STEP_LAST = 5;

    /**
     * The set-up screens: step number => the setting it saves and its language-key prefix.
     *
     * @var array<int, array{choice: string, key: string}>
     */
    public const SETUP_STEPS = [
        2 => ['choice' => 'colorMode', 'key' => 'mode'],
        3 => ['choice' => 'theme', 'key' => 'look'],
        4 => ['choice' => 'themeFont', 'key' => 'text'],
        5 => ['choice' => 'colorScheme', 'key' => 'background'],
    ];

    /**
     * The backgrounds offered in the sign-up; the rest are in the profile. Company colours
     * are added in front when the workspace has set them.
     */
    public const SETUP_BACKGROUNDS = ['themeDefault', 'ocean', 'morning'];

    /**
     * Maps a requested step to a screen that exists.
     */
    public static function currentStep(int $step): int
    {
        return max(self::STEP_ACCOUNT, min(self::STEP_LAST, $step));
    }

    /**
     * The backgrounds to offer, in order, from the workspace's available colour schemes. Company
     * colours come from an admin or the .env file, so spaces around them are dropped, and a scheme
     * whose colours aren't plain hex is left out: they go into the page's styles.
     *
     * @param  array<string, mixed>  $available  Theme::getAvailableColorSchemes()
     * @return array<string, mixed>
     */
    public static function setupBackgrounds(array $available): array
    {
        $backgrounds = [];
        foreach (array_merge(['companyColors'], self::SETUP_BACKGROUNDS) as $key) {
            $colors = [];
            foreach (['primaryColor', 'secondaryColor'] as $name) {
                $colors[$name] = trim((string) ($available[$key][$name] ?? ''));
            }

            if (count(preg_grep('/^#[0-9a-fA-F]{3,8}$/', $colors)) === 2) {
                $backgrounds[$key] = $colors + $available[$key];
            }
        }

        return $backgrounds;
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

            $this->tpl->assign('setupBackgrounds', self::setupBackgrounds($inviteSettings['availableColorSchemes'] ?? []));
            $this->tpl->assign('hasColorModeChoice', $this->onboardingService->hasSetupChoice($user, 'colorMode'));

            if (isset($_GET['step']) && is_numeric($_GET['step'])) {
                $step = self::currentStep((int) $_GET['step']);
                if ($step !== (int) $_GET['step']) {
                    return FrontcontrollerCore::redirect(BASE_URL.'/auth/userInvite/'.$inviteId.'?step='.$step);
                }

                if ($step === self::STEP_ACCOUNT) {
                    return $this->tpl->display('auth.userInvite', 'entry');
                }

                $this->tpl->assign('setupStep', $step);
                $this->tpl->assign('setup', self::SETUP_STEPS[$step]);

                return $this->tpl->display('auth.userInviteSetup', 'entry');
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
                return FrontcontrollerCore::redirect(BASE_URL.'/auth/userInvite/'.$invitationId.'?step='.self::STEP_FIRST_SETUP);
            } else {
                $this->tpl->setNotification(
                    $this->language->__('notifications.problem_updating_user'),
                    'error'
                );
            }
        }

        // Set-up screens: one answer each. "Skip to My Work" saves nothing and finishes.
        if (isset($_POST['setupStep']) && is_numeric($_POST['setupStep'])) {
            $setupStep = self::currentStep((int) $_POST['setupStep']);

            if (! isset($_POST['skip']) && isset(self::SETUP_STEPS[$setupStep])) {
                $choice = self::SETUP_STEPS[$setupStep]['choice'];
                if (isset($_POST[$choice]) && is_string($_POST[$choice])
                    && ! $this->onboardingService->saveSetupChoice($userInvite, $choice, $_POST[$choice])) {
                    $this->tpl->setNotification($this->language->__('notifications.problem_updating_user'), 'error');

                    return FrontcontrollerCore::redirect(BASE_URL.'/auth/userInvite/'.$invitationId.'?step='.$setupStep);
                }
            }

            if (isset($_POST['skip']) || $setupStep >= self::STEP_LAST) {
                return $this->finish($userInvite);
            }

            return FrontcontrollerCore::redirect(BASE_URL.'/auth/userInvite/'.$invitationId.'?step='.($setupStep + 1));
        }

        // Old forms (open in a tab from before the sign-up changed) still post a numbered step.
        // Each value is checked against what Leantime offers (saveSetupChoice). A field the old form
        // didn't send is skipped; a value that's refused or can't be saved goes back to that screen.
        $saveOld = function (array $fields) use ($userInvite, $invitationId): ?Response {
            foreach ($fields as $choice => $name) {
                if (! isset($_POST[$name]) || ! is_string($_POST[$name]) || $_POST[$name] === '') {
                    continue;
                }
                if (! $this->onboardingService->saveSetupChoice($userInvite, $choice, $_POST[$name])) {
                    $this->tpl->setNotification($this->language->__('notifications.problem_updating_user'), 'error');
                    $screen = array_search($choice, array_column(self::SETUP_STEPS, 'choice', null), true);
                    $step = is_int($screen) ? array_keys(self::SETUP_STEPS)[$screen] : self::STEP_FIRST_SETUP;

                    return FrontcontrollerCore::redirect(BASE_URL.'/auth/userInvite/'.$invitationId.'?step='.$step);
                }
            }

            return null;
        };

        if (isset($_POST['step']) && $_POST['step'] == 2) {
            return $saveOld(['theme' => 'theme', 'themeFont' => 'themeFont'])
                ?? FrontcontrollerCore::redirect(BASE_URL.'/auth/userInvite/'.$invitationId.'?step=3');
        }

        if (isset($_POST['step']) && $_POST['step'] == 3) {
            // The "Make it yours" step also held the font; the theme stays as it is.
            return $saveOld(['colorMode' => 'colormode', 'colorScheme' => 'colorscheme', 'themeFont' => 'themeFont'])
                ?? FrontcontrollerCore::redirect(BASE_URL.'/auth/userInvite/'.$invitationId.'?step='.self::STEP_LAST);
        }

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
            return $this->finish($userInvite);
        }

        return FrontcontrollerCore::redirect(BASE_URL.'/auth/userInvite/'.$invitationId);
    }

    /**
     * Finishes the sign-up: activates the account, logs the person in and goes to My Work.
     *
     * @param  array  $userInvite  the invited user record
     *
     * @throws BindingResolutionException
     */
    private function finish(array $userInvite): Response
    {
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
            $this->language->__('notifications.account_ready'),
            'success',
            'user_activated'
        );

        if ($this->onboardingService->completeOnboarding($userInvite)) {
            return FrontcontrollerCore::redirect(BASE_URL.'/dashboard/home');
        }

        return FrontcontrollerCore::redirect(BASE_URL.'/auth/login');
    }
}
