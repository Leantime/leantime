<?php

namespace Leantime\Domain\Auth\Controllers;

use Illuminate\Contracts\Container\BindingResolutionException;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller as FrontcontrollerCore;
use Leantime\Domain\Auth\Services\Auth as AuthService;
use Symfony\Component\HttpFoundation\Response;

class ResetPw extends Controller
{
    private AuthService $authService;

    /**
     * init - initialize private variables
     */
    public function init(
        AuthService $authService
    ): void {
        $this->authService = $authService;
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
        if ((isset($params['id']) && $this->authService->validateResetLink($params['id']))) {
            return $this->tpl->display('auth.resetPw', 'entry');
        }

        // A link that no longer works (expired after an hour, or already used) lands on the
        // request form with a line saying why, not on an unexplained email field.
        if (isset($params['id']) && $params['id'] !== '') {
            $this->tpl->setNotification('notifications.reset_link_expired', 'info');
        }

        return $this->tpl->display('auth.requestPwLink', 'entry');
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
        if (! isset($_POST['resetPassword'])) {
            return FrontcontrollerCore::redirect(BASE_URL.'/auth/resetPw/');
        }

        // A field left empty is posted as null, so the keys say which form this is.
        if (array_key_exists('username', $_POST)) {
            if (trim((string) $_POST['username']) === '') {
                $this->tpl->setNotification($this->language->__('notification.enter_email'), 'error');

                return FrontcontrollerCore::redirect(BASE_URL.'/auth/resetPw/');
            }

            // Everyone gets the same answer, whether or not the address has an account and whether
            // or not the email could be sent. It goes out after the answer, so nobody waits for
            // the mail server.
            $this->authService->sendResetLinkAfterResponse((string) $_POST['username']);
            $this->tpl->setNotification(
                $this->language->__('notifications.reset_email_tried').self::dispatch_filter('problemHelp', '', ['problem' => 'email']),
                'info'
            );

            $response = FrontcontrollerCore::redirect(BASE_URL.'/auth/resetPw/');

            // Where PHP can't end the request early, these let the browser go on without waiting.
            $response->headers->set('Content-Length', (string) strlen((string) $response->getContent()));
            $response->headers->set('Connection', 'close');

            return $response;
        }

        $resetToken = (string) ($params['id'] ?? '');

        if (array_key_exists('password', $_POST) && array_key_exists('password2', $_POST)) {
            if ((string) $_POST['password'] === '') {
                $this->tpl->setNotification($this->language->__('notification.enter_password'), 'error');

                return FrontcontrollerCore::redirect(BASE_URL.'/auth/resetPw/'.$resetToken);
            }

            $result = $this->authService->resetPassword((string) $_POST['password'], (string) $_POST['password2'], $resetToken);

            if ($result === 'success') {
                $this->tpl->setNotification(
                    $this->language->__('notifications.passwords_changed_successfully'),
                    'success',
                    'password_changed'
                );

                return FrontcontrollerCore::redirect(BASE_URL.'/auth/login');
            }

            if ($result === 'mismatch') {
                $this->tpl->setNotification($this->language->__('notification.passwords_dont_match'), 'error');

                return FrontcontrollerCore::redirect(BASE_URL.'/auth/resetPw/'.$resetToken);
            }

            if ($result === 'weak') {
                $this->tpl->setNotification(
                    $this->language->__('notification.password_not_strong_enough'),
                    'error'
                );

                return FrontcontrollerCore::redirect(BASE_URL.'/auth/resetPw/'.$resetToken);
            }

            $this->tpl->setNotification(
                $this->language->__('notifications.problem_resetting_password'),
                'error'
            );

            return FrontcontrollerCore::redirect(BASE_URL.'/auth/resetPw/'.$resetToken);
        }

        $this->tpl->setNotification(
            $this->language->__('notifications.problem_resetting_password'),
            'error'
        );

        return FrontcontrollerCore::redirect(BASE_URL.'/auth/resetPw/'.$resetToken);
    }
}
