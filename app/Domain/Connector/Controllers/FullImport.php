<?php

declare(strict_types=1);

namespace Leantime\Domain\Connector\Controllers;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Domain\Auth\Services\Auth as AuthService;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Services\FullImportRun;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Import everything" on the Integrations page: takes the file, shows what is in it, and imports it.
 */
class FullImport extends Controller
{
    /** The name of the uploaded file on this server, until it is imported or cancelled. */
    private const SESSION_FILE = 'fullImport.file';

    private FullImportRun $import;

    private AuthService $authService;

    public function init(FullImportRun $import, AuthService $authService): void
    {
        $this->import = $import;
        $this->authService = $authService;
    }

    /** Shows what is in the uploaded file and what the import replaces. */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function get(): Response
    {
        if (! self::isOwner()) {
            return $this->tpl->display('errors.error403', responseCode: 403);
        }
        $path = self::uploaded();
        if ($path === null) {
            return self::back();
        }

        try {
            $about = $this->import->check($path);
        } catch (ValidationException $e) {
            return $this->refused($e);
        }

        $this->tpl->assign('about', $about);
        $this->tpl->assign('replaced', $this->import->replaced());

        return $this->tpl->display('connector.fullImport');
    }

    /** @param  array<string, mixed>  $params  "step" says what to do: import, cancel, or else take a file. */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function post(array $params): Response
    {
        if (! self::isOwner()) {
            return $this->tpl->display('errors.error403', responseCode: 403);
        }

        return match ($params['step'] ?? '') {
            'import' => $this->import(($params['replace'] ?? '') === '1'),
            'cancel' => $this->cancel(),
            default => $this->upload(),
        };
    }

    private function upload(): Response
    {
        $why = $this->import->whyNot();
        if ($why !== null) {
            return $this->refused(new ValidationException(['file' => [$why]]));
        }

        // A file over the server's limit arrives as an error, or not at all.
        $file = $this->incomingRequest->file('file');
        if ($file === null || ! $file->isValid()) {
            return $this->refused(new ValidationException(['file' => ['notification.full_import_no_file']]));
        }

        self::forgetUploads();
        $name = bin2hex(random_bytes(16)).'.zip';
        File::ensureDirectoryExists(self::folder(), 0700);
        $file->move(self::folder(), $name);
        session([self::SESSION_FILE => $name]);

        return Frontcontroller::redirect(BASE_URL.'/connector/fullImport');
    }

    private function import(bool $confirmed): Response
    {
        $path = self::uploaded();
        if ($path === null) {
            return $this->refused(new ValidationException(['file' => ['notification.full_import_file_gone']]));
        }
        if (! $confirmed) {
            $this->tpl->setNotification('notification.full_import_confirm', 'error');

            return Frontcontroller::redirect(BASE_URL.'/connector/fullImport');
        }

        // A large file takes minutes, and must not stop halfway when the browser gives up.
        set_time_limit(0);
        ignore_user_abort(true);

        try {
            $result = $this->import->run($path);
        } catch (ValidationException $e) {
            return $this->refused($e);
        } catch (\Throwable $e) {
            Log::error($e);

            return $this->refused(new ValidationException(['file' => ['notification.full_import_failed']]));
        }

        self::forgetUploads();
        // The person who is signed in may have another id now.
        $this->authService->logout();
        $this->tpl->setNotification($result['uploadsLeftOut'] === []
            ? $this->language->__('notification.full_import_done')
            : sprintf($this->language->__('notification.full_import_done_without'), implode(', ', $result['uploadsLeftOut'])), 'success');

        return Frontcontroller::redirect(BASE_URL.'/auth/login');
    }

    private function cancel(): Response
    {
        self::forgetUploads();

        return self::back();
    }

    private function refused(ValidationException $e): Response
    {
        self::forgetUploads();
        $this->tpl->setNotification($e->getErrorData()['file'][0] ?? 'notification.full_import_failed', 'error');

        return self::back();
    }

    private static function back(): Response
    {
        return Frontcontroller::redirect(BASE_URL.'/connector/show');
    }

    private static function isOwner(): bool
    {
        return AuthService::userIsAtLeast(Roles::$owner, true);
    }

    private static function folder(): string
    {
        return storage_path('app/full-import');
    }

    private static function uploaded(): ?string
    {
        $path = self::folder().'/'.basename((string) session(self::SESSION_FILE, ''));

        return is_file($path) ? $path : null;
    }

    /** There is one owner and one import at a time, so files of earlier tries go as well. */
    private static function forgetUploads(): void
    {
        File::deleteDirectory(self::folder());
        session()->forget(self::SESSION_FILE);
    }
}
