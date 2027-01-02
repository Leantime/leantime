<?php

declare(strict_types=1);

namespace Leantime\Domain\Connector\Controllers;

use Illuminate\Support\Facades\Log;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Files\FileManager;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Domain\Auth\Services\Auth as AuthService;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Services\FullImportRun;
use Leantime\Domain\Connector\Services\ImportStorage;
use Leantime\Domain\Connector\Support\WhenCutOff;
use Symfony\Component\HttpFoundation\Response;

/**
 * "From another Leantime" on the Import & export page: takes the file, shows what is in it, imports it, and shows what arrived.
 */
class FullImport extends Controller
{
    /** The uploaded file in the import storage, until it is imported or cancelled. The daily clean-up removes others. */
    private const SESSION_FILE = 'fullImport.file';

    /** What arrived, for the last step. It stays until the person signs out, so reloading shows it again. */
    private const SESSION_DONE = 'fullImport.done';

    private FullImportRun $import;

    private AuthService $authService;

    private ImportStorage $storage;

    public function init(FullImportRun $import, AuthService $authService, ImportStorage $storage): void
    {
        $this->storage = $storage;
        $this->import = $import;
        $this->authService = $authService;
    }

    /** The step the person is at: choose the file, check what is in it, or see what arrived. */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function get(): Response
    {
        if (! self::isOwner()) {
            return $this->tpl->display('errors.error403', responseCode: 403);
        }
        $key = $this->uploaded();
        if ($key === null) {
            return $this->withoutFile();
        }

        // A file that is too much for this server would stop this page again on every visit.
        $cutOff = new WhenCutOff(function () use ($key): void {
            $this->storage->disk()->delete($key);
        });
        try {
            $about = $this->storage->withLocalFile($key, $this->import->check(...));
        } catch (ValidationException $e) {
            return $this->refused($e);
        } finally {
            $cutOff->done();
        }

        $this->tpl->assign('step', 2);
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

    private function withoutFile(): Response
    {
        if (session()->has(self::SESSION_DONE)) {
            $this->tpl->assign('step', 3);
            $this->tpl->assign('done', session(self::SESSION_DONE));

            return $this->tpl->display('connector.fullImport');
        }
        // The page with the cards says why.
        if ($this->import->whyNot() !== null) {
            return self::back();
        }
        $this->tpl->assign('step', 1);
        $this->tpl->assign('importLimit', round(FileManager::getMaximumFileUploadSize() / 1024 / 1024).' MB');

        return $this->tpl->display('connector.fullImport');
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

        $this->forgetUpload();
        $key = $this->storage->key(bin2hex(random_bytes(16)).'.zip');
        $content = fopen($file->getPathname(), 'rb') ?: throw new \RuntimeException('Could not read the uploaded file.');
        $this->storage->write($key, $content);
        if (is_resource($content)) {
            fclose($content);
        }
        session([self::SESSION_FILE => $key]);

        return Frontcontroller::redirect(BASE_URL.'/connector/fullImport');
    }

    private function import(bool $confirmed): Response
    {
        $key = $this->uploaded();
        // The browser's Back button leads here again after an import that worked.
        if ($key === null && session()->has(self::SESSION_DONE)) {
            return Frontcontroller::redirect(BASE_URL.'/connector/fullImport');
        }
        if ($key === null) {
            return $this->refused(new ValidationException(['file' => ['notification.full_import_file_gone']]));
        }
        if (! $confirmed) {
            $this->tpl->setNotification('notification.full_import_confirm', 'error');

            return Frontcontroller::redirect(BASE_URL.'/connector/fullImport');
        }

        // A large file takes minutes, and must not stop halfway when the browser gives up.
        if (function_exists('set_time_limit')) {
            set_time_limit(0);
        }
        ignore_user_abort(true);

        try {
            $result = $this->storage->withLocalFile($key, fn (string $path): array => $this->import->run($path, BASE_URL));
        } catch (ValidationException $e) {
            return $this->refused($e);
        } catch (\Throwable $e) {
            // Without the message: a database error repeats the values, and they are private.
            Log::error('The full import failed.', ['type' => $e::class, 'code' => $e->getCode(), 'at' => basename($e->getFile()).':'.$e->getLine()]);

            return $this->refused(new ValidationException(['file' => ['notification.full_import_failed']]));
        }

        $this->forgetUpload();
        // The person who is signed in may have another id now.
        if (! $this->staySignedIn($result['owner'])) {
            $this->tpl->setNotification('notification.full_import_done', 'success');

            return Frontcontroller::redirect(BASE_URL.'/auth/login');
        }
        session([self::SESSION_DONE => ['counted' => $result['counted'], 'notes' => FullImportRun::notes($result)]]);

        return Frontcontroller::redirect(BASE_URL.'/connector/fullImport');
    }

    /** Everything is imported by now, so a problem here means signing in again and not an error page. */
    private function staySignedIn(int $owner): bool
    {
        try {
            return $this->authService->continueAs($owner);
        } catch (\Throwable $e) {
            Log::error('The full import is saved, but the session could not go on.', ['type' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine()]);
            session()->flush();

            return false;
        }
    }

    private function cancel(): Response
    {
        $this->forgetUpload();

        return self::back();
    }

    private function refused(ValidationException $e): Response
    {
        $why = $e->getErrorData()['file'][0] ?? 'notification.full_import_failed';
        // The import that is running still reads the file.
        if ($why !== 'notification.full_import_running') {
            $this->forgetUpload();
        }
        $this->tpl->setNotification($why, 'error');

        return Frontcontroller::redirect(BASE_URL.'/connector/fullImport');
    }

    private static function back(): Response
    {
        return Frontcontroller::redirect(BASE_URL.'/connector/show');
    }

    private static function isOwner(): bool
    {
        return AuthService::userIsAtLeast(Roles::$owner, true);
    }

    private function uploaded(): ?string
    {
        $key = (string) session(self::SESSION_FILE, '');

        return $key !== '' && $this->storage->disk()->exists($key) ? $key : null;
    }

    private function forgetUpload(): void
    {
        try {
            $key = $this->uploaded();
            if ($key !== null) {
                $this->storage->disk()->delete($key);
            }
        } catch (\Throwable $e) {
            // The daily clean-up gets it. After an import the person's session still has to change.
            Log::error('The file of the full import could not be removed.', ['type' => $e::class]);
        }
        session()->forget(self::SESSION_FILE);
    }
}
