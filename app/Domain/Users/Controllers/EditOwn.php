<?php

namespace Leantime\Domain\Users\Controllers;

use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller as FrontcontrollerCore;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Users\Exceptions\WebhookSettingNotSavedException;
use Leantime\Domain\Users\Services\Users as UserService;
use Symfony\Component\HttpFoundation\Response;

class EditOwn extends Controller
{
    private UserService $userService;

    private int $userId;

    /**
     * init - initialize private variables
     */
    public function init(UserService $userService): void
    {
        $this->userService = $userService;

        $this->userId = session('userdata.id');
    }

    /**
     * @throws \Exception
     */
    public function get(): Response
    {
        session(['formTokenName' => bin2hex(random_bytes(16))]);
        session(['formTokenValue' => bin2hex(random_bytes(16))]);

        $profileSettings = $this->userService->getOwnProfileSettings($this->userId);
        array_map([$this->tpl, 'assign'], array_keys($profileSettings), array_values($profileSettings));

        $notificationPreferences = $this->userService->getNotificationPreferences($this->userId);
        array_map([$this->tpl, 'assign'], array_keys($notificationPreferences), array_values($notificationPreferences));

        return $this->tpl->display('users.editOwn');
    }

    /**
     * Saves the submitted section of the own-profile form (profile, password,
     * theme, locale, notifications or webhook) and redirects back to its tab with a
     * success or error notification.
     *
     * @throws \Exception
     */
    public function post(): Response
    {
        // Save Profile Info
        $tab = '';

        if (isset($_POST[session('formTokenName')]) && session()->exists('formTokenName') && $_POST[session('formTokenName')] === session('formTokenValue')) {
            // profile Info
            if (isset($_POST['profileInfo'])) {
                $tab = '#myProfile';

                $result = $this->userService->saveOwnProfile($this->userId, $_POST);

                if ($result === 'success') {
                    $this->tpl->setNotification($this->language->__('notifications.profile_edited'), 'success', 'profile_edited');
                } elseif ($result === 'user_exists') {
                    $this->tpl->setNotification($this->language->__('notification.user_exists'), 'error');
                } elseif ($result === 'no_valid_email') {
                    $this->tpl->setNotification($this->language->__('notification.no_valid_email'), 'error');
                } else {
                    $this->tpl->setNotification($this->language->__('notification.enter_email'), 'error');
                }
            }

            // Save Password
            if (isset($_POST['savepw'])) {
                $tab = '#security';

                $result = $this->userService->changeOwnPassword(
                    $this->userId,
                    $_POST['currentPassword'],
                    $_POST['newPassword'],
                    $_POST['confirmPassword']
                );

                if ($result === 'success') {
                    $this->tpl->setNotification($this->language->__('notifications.password_changed'), 'success', 'password_edited');
                } elseif ($result === 'password_not_strong_enough') {
                    $this->tpl->setNotification($this->language->__('notification.password_not_strong_enough'), 'error');
                } elseif ($result === 'passwords_dont_match') {
                    $this->tpl->setNotification($this->language->__('notification.passwords_dont_match'), 'error');
                } else {
                    $this->tpl->setNotification($this->language->__('notification.previous_password_incorrect'), 'error');
                }
            }

            if (isset($_POST['saveTheme'])) {
                $tab = '#theme';

                $this->userService->saveOwnAppearanceSettings($this->userId, $_POST);

                $this->tpl->setNotification($this->language->__('notifications.changed_profile_settings_successfully'), 'success', 'themsettings_updated');
            }

            // Save Look & Feel
            if (isset($_POST['saveSettings'])) {
                $tab = '#settings';

                try {
                    $this->userService->saveOwnLocaleSettings($this->userId, $_POST);

                    $this->tpl->setNotification($this->language->__('notifications.changed_profile_settings_successfully'), 'success', 'profilesettings_updated');
                } catch (ValidationException $e) {
                    // The only validated fields are the work hours; nothing was saved.
                    $this->tpl->setNotification($this->language->__('notification.invalid_work_hours'), 'error');
                }
            }

            // Save Profile Image
            if (isset($_POST['profileImage'])) {
                $tab = '#myProfile';
            }

            // Save Notifications
            if (isset($_POST['savenotifications'])) {
                $tab = '#notifications';

                $this->userService->saveOwnNotificationPreferences($this->userId, $_POST);

                $this->tpl->setNotification($this->language->__('notifications.changed_profile_settings_successfully'), 'success', 'profilesettings_updated');
            }

            // Save personal webhook
            if (isset($_POST['savewebhooks'])) {
                $tab = '#webhooks';

                try {
                    $this->userService->saveOwnWebhookSettings($this->userId, $_POST);

                    $this->tpl->setNotification($this->language->__('notifications.changed_profile_settings_successfully'), 'success', 'profilesettings_updated');
                } catch (ValidationException $e) {
                    // The only validated field is the webhook URL; nothing was saved.
                    $this->tpl->setNotification($this->language->__('notification.invalid_webhook_url'), 'error');
                } catch (WebhookSettingNotSavedException $e) {
                    // Already logged without the URL; nothing was saved.
                    $this->tpl->setNotification($this->language->__('short_notifications.not_saved'), 'error');
                }
            }
        } else {
            $this->tpl->setNotification($this->language->__('notification.form_token_incorrect'), 'error');
        }

        // Redirect
        return FrontcontrollerCore::redirect(BASE_URL.'/users/editOwn'.$tab);
    }
}
