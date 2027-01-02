<?php

namespace Leantime\Domain\Files\Services;

use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Domains\BaseService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Files\Exceptions\FileValidationException;
use Leantime\Core\Files\FileManager;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Support\BoundedSink;
use Leantime\Core\Support\OutboundHttpClient;
use Leantime\Domain\Clients\Permissions\ClientsPermissions;
use Leantime\Domain\Files\Events\FileUploaded;
use Leantime\Domain\Files\Permissions\FilesPermissions;
use Leantime\Domain\Files\Repositories\Files as FileRepository;
use Symfony\Component\Filesystem\Exception\FileNotFoundException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * @api
 */
class Files extends BaseService
{
    /**
     * Image file extensions treated as previewable images across the file UI.
     *
     * @var array<int, string>
     */
    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'psd', 'bmp', 'tif', 'thm', 'yuv', 'webp'];

    /**
     * Module types whose files are restricted to the uploading user.
     *
     * @var array<int, string>
     */
    private const OWNER_RESTRICTED_MODULES = ['private', 'user', 'lead', 'export'];

    /**
     * Owner-restricted modules whose moduleId is the owning user's id; uploads there are only
     * allowed into the current user's own id.
     *
     * @var array<int, string>
     */
    private const USER_OWNED_UPLOAD_MODULES = ['user', 'private'];

    /**
     * Module types whose files belong to a project (resolved by getProjectIdForFile). For these,
     * an unresolvable project id — an invalid or deleted entity — must FAIL CLOSED rather than
     * fall through to the non-project "allow upload" / "serve file" path.
     *
     * @var array<int, string>
     */
    private const PROJECT_SCOPED_MODULES = ['project', 'ticket', 'wiki'];

    /**
     * Module the editor uses for images pasted into a wiki article. zp_file.module is an enum
     * without it on MySQL, so wiki uploads are stored against the article's project instead
     * (see resolveUploadTarget()).
     */
    private const WIKI_MODULE = 'wiki';

    /**
     * Module whose files belong to a client (company account). Clients are a company-wide
     * resource, so access is gated by the GLOBAL clients.* permissions: clients.view to list or
     * download, clients.edit to upload or delete.
     */
    private const CLIENT_MODULE = 'client';

    public function __construct(
        protected FileRepository $fileRepository,
        protected FileManager $fileManager,
        protected LanguageCore $language,
    ) {}

    /**
     * Lists files for a module/entity, fail-closed against the entity's owning project.
     *
     * We resolve the target's real project and require files.view in it (readonly+);
     * owner-restricted listings (private/user/lead/export) are limited to the owner; client
     * listings need clients.view and a specific client id; an empty/unknown module returns []
     * rather than dumping the whole table. The module name is normalized (lowercased) first so a
     * differently-cased name can't side-step the checks.
     *
     * @api
     */
    public function getFilesByModule(string $module = '', $entityId = null, $userId = null): false|array
    {
        $module = self::normalizeModule($module);

        if (! $this->canListModule($module, $entityId)) {
            return [];
        }

        return $this->fileRepository->getFilesByModule($module, $entityId, $userId);
    }

    /**
     * Normalizes a module name: trimmed, lowercased and with the legacy plural aliases folded
     * into their singular form. Every entry point (upload, list, download, delete) runs module
     * names through this so the authorization checks always see the canonical spelling.
     *
     * @param  string|null  $module  The raw module name.
     * @return string The canonical module name ('' when empty).
     */
    public static function normalizeModule(?string $module): string
    {
        $module = strtolower(trim((string) $module));

        return match ($module) {
            'projects' => 'project',
            'tickets' => 'ticket',
            'clients' => 'client',
            default => $module,
        };
    }

    /**
     * The module/moduleId an upload is actually stored against.
     *
     * Normalizes the module name. A wiki upload (the editor sends module=wiki with the article id)
     * is retargeted to its project: the article id is resolved through its wiki board to the real
     * project — an id that isn't a wiki article resolves to 0 and fails closed. Only when no
     * article id is given does it fall back to the session project, the editor's own fallback.
     *
     * @param  string  $module  The requested module.
     * @param  int  $moduleId  The requested entity id.
     * @return array{0: string, 1: int} The normalized [module, moduleId] to authorize and store.
     */
    private function resolveUploadTarget(string $module, int $moduleId): array
    {
        $module = self::normalizeModule($module);

        if ($module !== self::WIKI_MODULE) {
            return [$module, $moduleId];
        }

        $projectId = $moduleId > 0
            ? $this->fileRepository->getProjectIdForWikiArticle($moduleId)
            : (int) session('currentProject');

        return ['project', (int) $projectId];
    }

    /**
     * Whether the current user may list the files of a module/entity.
     *
     * @param  string  $module  The normalized module name.
     * @param  mixed  $entityId  The entity id within the module.
     */
    private function canListModule(string $module, mixed $entityId): bool
    {
        if (in_array($module, self::PROJECT_SCOPED_MODULES, true)) {
            $projectId = $this->resolveProjectId(['module' => $module, 'moduleId' => $entityId]);

            return $projectId !== null && $this->can(FilesPermissions::VIEW, $projectId);
        }

        if (in_array($module, self::OWNER_RESTRICTED_MODULES, true)) {
            // Owner-restricted listing: only the owner may enumerate their own files.
            return (int) $entityId === $this->currentUserId();
        }

        if ($module === self::CLIENT_MODULE) {
            // A specific client id is required so the call can't dump every client's files.
            return (int) $entityId > 0 && $this->can(ClientsPermissions::VIEW);
        }

        // Empty or unknown module: refuse rather than dump rows.
        return false;
    }

    /**
     * Stores an uploaded file against a module/moduleId after authorizing the target via
     * userCanUploadToModule() (empty or unknown modules are denied).
     *
     * @throws BindingResolutionException
     * @throws AuthorizationException When the current user may not upload to the target.
     *
     * @api
     */
    public function upload($file, $module, $moduleId, $entity = null, $disk = 'default'): array|string|false
    {
        // Normalize module names (case + legacy plurals) and retarget wiki uploads onto the
        // article's project, so the checks below see the canonical target and the stored row
        // matches it.
        [$module, $moduleId] = $this->resolveUploadTarget((string) $module, (int) $moduleId);

        try {
            // Validate input parameters
            if (empty($module) || empty($moduleId)) {
                Log::warning('Upload attempted with missing module or moduleId', [
                    'module' => $module,
                    'moduleId' => $moduleId,
                ]);
                throw new FileValidationException('Missing module or moduleId', FileValidationException::VALIDATION_ERROR);
            }

            if (! isset($file['file']) || ! is_array($file['file'])) {
                throw new FileNotFoundException('File not included in request or has invalid format');
            }
        } catch (FileValidationException $e) {
            Log::warning('File validation failed: '.$e->getMessage());

            return $e->getUserMessage();
        }

        // Authorize against the target before writing anything. This guards the JSON-RPC path,
        // which reaches the @api upload() directly, without the Upload controller's
        // userCanUploadToModule pre-check.
        if (! $this->userCanUploadToModule($module, (int) $moduleId)) {
            throw new AuthorizationException;
        }

        try {
            // Validate file type with the enhanced validator
            $symfonyFile = new UploadedFile(
                $file['file']['tmp_name'],
                $file['file']['name'],
                $file['file']['type'],
                $file['file']['error'],
                true
            );

            // Validate file size before processing
            if ($file['file']['size'] > FileManager::getMaximumFileUploadSize()) {
                throw new FileValidationException('File exceeds maximum allowed size', FileValidationException::FILE_TOO_LARGE);
            }
        } catch (FileValidationException $e) {
            Log::warning('File validation failed: '.$e->getMessage());

            return $e->getUserMessage();
        }

        try {
            // upload() only takes a file that arrived as an HTTP upload, whatever the environment.
            // Files Leantime has in hand (sent as content, downloaded) go through attachBytes().
            $symfonyFile = new UploadedFile(
                $file['file']['tmp_name'],
                $file['file']['name'],
                $file['file']['type'],
                $file['file']['error'],
                false
            );
        } catch (\Exception $e) {
            return 'Error uploading file: '.$e->getMessage();
        }

        return $this->storeFile($symfonyFile, (string) $module, (int) $moduleId, (string) $disk, (int) ($file['file']['size'] ?? 0));
    }

    /**
     * Attaches a file whose contents the caller sends (base64), e.g. a photo or a PDF from an AI
     * assistant, to a to-do (module "ticket"), a project ("project") or a doc ("wiki"). The same
     * checks as upload(): upload rights on the target, size limit, blocked file types.
     *
     * @param  string  $module  ticket, project or wiki (other upload modules work as in upload()).
     * @param  int  $moduleId  The to-do, project or doc id.
     * @param  string  $fileName  The name to show, with its extension (e.g. "quote.pdf").
     * @param  string  $base64Content  The file's contents, base64-encoded.
     * @return array<string, mixed>|string|false The stored file (with fileId), a message saying why not, or false.
     *
     * @throws AuthorizationException When the current user may not upload to the target.
     *
     * @api
     */
    #[RequiresPermission(FilesPermissions::UPLOAD, entityScoped: true)]
    public function attachFileContent(string $module, int $moduleId, string $fileName, string $base64Content): array|string|false
    {
        $this->assertCanAttach($module, $moduleId);

        $bytes = base64_decode($base64Content, true);
        if ($bytes === false || $bytes === '') {
            return 'The file content is empty or not valid base64.';
        }

        return $this->attachBytes($module, $moduleId, $fileName, $bytes);
    }

    /**
     * Downloads a file from a link and attaches it, like attachFileContent(). The download goes
     * through OutboundHttpClient, which refuses internal and private addresses (every redirect is
     * re-checked), so a link can't make the server fetch something only it can reach. Upload
     * rights are checked before anything is downloaded.
     *
     * @param  string  $module  ticket, project or wiki.
     * @param  int  $moduleId  The to-do, project or doc id.
     * @param  string  $url  An http(s) link to the file.
     * @param  string|null  $fileName  The name to show; defaults to the link's file name.
     * @return array<string, mixed>|string|false The stored file (with fileId), a message saying why not, or false.
     *
     * @throws AuthorizationException When the current user may not upload to the target.
     *
     * @api
     */
    #[RequiresPermission(FilesPermissions::UPLOAD, entityScoped: true)]
    public function attachFileFromUrl(string $module, int $moduleId, string $url, ?string $fileName = null): array|string|false
    {
        $this->assertCanAttach($module, $moduleId);

        $maxSize = FileManager::getMaximumFileUploadSize();
        $tooLarge = 'The file is too large (the limit is '.format($maxSize)->formatBytes().').';

        // The download stops as soon as it passes the upload limit (BoundedSink), and each
        // response (after a redirect) starts the file over. HTTP errors come back as responses.
        $sink = new BoundedSink($maxSize);

        try {
            $response = app(OutboundHttpClient::class)->get($url, [
                'timeout' => 30,
                'http_errors' => false,
                'sink' => $sink,
                'on_headers' => fn () => $sink->reset(),
            ]);
        } catch (\InvalidArgumentException) {
            return 'That link can\'t be used: it has to be a public http or https address.';
        } catch (\Throwable $e) {
            if ($sink->exceeded()) {
                return $tooLarge;
            }

            // Not the message: transport errors include the URL, and a signed link's token with it.
            Log::warning('Attaching a file from a link failed', ['exception' => $e::class, 'code' => $e->getCode()]);

            return 'The file couldn\'t be downloaded from that link.';
        }

        if ($sink->exceeded()) {
            return $tooLarge;
        }

        if ($response->getStatusCode() !== 200) {
            return 'The file couldn\'t be downloaded from that link (HTTP '.$response->getStatusCode().').';
        }

        $bytes = $sink->contents();
        if ($bytes === '') {
            return 'The link returned an empty file.';
        }

        $name = trim((string) $fileName) !== '' ? (string) $fileName : basename((string) parse_url($url, PHP_URL_PATH));

        return $this->attachBytes($module, $moduleId, $name !== '' ? $name : 'download', $bytes);
    }

    /**
     * Refuses before any work when the current user may not upload to the target.
     *
     * @throws AuthorizationException
     */
    private function assertCanAttach(string $module, int $moduleId): void
    {
        // An explicit target: no falling back to the session's project for an id of 0.
        if ($moduleId <= 0 || ! $this->userCanUploadToModule($module, $moduleId)) {
            throw new AuthorizationException;
        }
    }

    /**
     * Stores bytes Leantime has in hand (sent or downloaded) as an attachment. They never came
     * through a browser upload, so the file is marked as such for the upload checks; it's still
     * checked for size and blocked file types, and goes to the same storage as an upload.
     *
     * @return array<string, mixed>|string|false
     */
    private function attachBytes(string $module, int $moduleId, string $fileName, string $bytes): array|string|false
    {
        if (strlen($bytes) > FileManager::getMaximumFileUploadSize()) {
            return 'The file is too large (the limit is '.format(FileManager::getMaximumFileUploadSize())->formatBytes().').';
        }

        $tmp = tempnam(sys_get_temp_dir(), 'lt-attach-');
        if ($tmp === false) {
            return false;
        }

        try {
            if (file_put_contents($tmp, $bytes) === false) {
                return false;
            }

            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: 'application/octet-stream';
            $file = new UploadedFile($tmp, basename(str_replace('\\', '/', $fileName)), $mime, UPLOAD_ERR_OK, true);
            $normalized = self::normalizeModule($module);
            [$target, $targetId] = $this->resolveUploadTarget($normalized, $moduleId);

            return $this->storeFile($file, $target, $targetId, 'default', strlen($bytes));
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Stores a checked file and records it against the (already authorized) target.
     *
     * @return array<string, mixed>|string|false The stored file (with fileId), a message, or false.
     */
    private function storeFile(UploadedFile $symfonyFile, string $module, int $moduleId, string $disk, int $size): array|string|false
    {
        try {
            $leantimeFile = $this->fileManager->upload($symfonyFile, $disk);
        } catch (\Exception $e) {
            return 'Error uploading file: '.$e->getMessage();
        }

        if ($leantimeFile) {
            $leantimeFile['module'] = $module;
            $leantimeFile['moduleId'] = $moduleId;

            $fileAddResults = $this->fileRepository->addFile($leantimeFile, $module);

            if ($fileAddResults) {
                $leantimeFile['fileId'] = $fileAddResults;

                FileUploaded::dispatch(
                    fileId: (int) $fileAddResults,
                    module: $module,
                    moduleId: $moduleId > 0 ? $moduleId : null,
                    extension: (string) ($leantimeFile['extension'] ?? ''),
                    size: $size,
                );

                return $leantimeFile;
            }
        }

        return false;
    }

    /**
     * The file modules the current user can pick from. Client and lead files are a company
     * resource, so those modules are listed only for callers who can see clients.
     *
     * @param  mixed  $id  Unused; kept for existing callers.
     * @return array<string, string> Module key => label
     */
    public function getModules($id): array
    {
        if ($this->can(ClientsPermissions::VIEW)) {
            return $this->fileRepository->adminModules;
        }

        return $this->fileRepository->userModules;
    }

    /**
     * Delete a file. The uploader may always delete their own file; otherwise the caller needs
     * files.delete (editor+) IN THE FILE'S OWN PROJECT.
     *
     * The old check allowed any manager+ to delete ANY file globally (no project scope) — an IDOR
     * across projects. We now resolve the file's real project and require files.delete there
     * (admin/owner still bypass project membership). Owner-restricted/no-project files (private,
     * user avatar, ...) can only be deleted by their uploader. Denials soft-deny (return false) to
     * preserve the prior contract and keep handleFileAction's success flag meaningful.
     *
     * @api
     */
    public function deleteFile($fileId): bool
    {
        $file = $this->fileRepository->getFile((int) $fileId);

        if (! $file) {
            return false;
        }

        $module = self::normalizeModule($file['module'] ?? '');

        // Client files are a company resource: deleting one needs clients.edit, even for the
        // uploader (who may since have lost access to client management).
        if ($module === self::CLIENT_MODULE) {
            if (! $this->can(ClientsPermissions::EDIT)) {
                return false;
            }

            return $this->fileRepository->deleteFile((int) $fileId);
        }

        // The uploader may always delete their own file, regardless of role.
        if ((int) $file['userId'] === $this->currentUserId()) {
            return $this->fileRepository->deleteFile((int) $fileId);
        }

        $projectId = in_array($module, self::PROJECT_SCOPED_MODULES, true)
            ? $this->resolveProjectId(['module' => $module, 'moduleId' => $file['moduleId'] ?? null])
            : null;

        // Non-owner delete of a project-scoped file requires files.delete in THAT project.
        if ($projectId !== null) {
            if (! $this->can(FilesPermissions::DELETE, $projectId)) {
                return false;
            }

            return $this->fileRepository->deleteFile((int) $fileId);
        }

        // Owner-restricted / no-project / unknown-module file and the caller is not the uploader: deny.
        return false;
    }

    public function getFilePathById($fileId): false|string
    {
        $dbReference = $this->fileRepository->getFile($fileId);
        if ($dbReference) {
            return $this->fileManager->getFileUrl($dbReference['encName'].'.'.$dbReference['extension']);
        }

        return false;
    }

    public function getFileById($fileId): false|Response
    {
        $dbReference = $this->fileRepository->getFile($fileId);
        if ($dbReference) {
            return $this->fileManager->getFile($dbReference['encName'].'.'.$dbReference['extension'], $dbReference['realName']);
        }

        return false;
    }

    /**
     * Returns the list of image file extensions treated as previewable images.
     *
     * @return array<int, string> The whitelisted image extensions.
     *
     * @api
     */
    public function getImageExtensions(): array
    {
        return self::IMAGE_EXTENSIONS;
    }

    /**
     * Determines whether a file's module type restricts access to the file owner.
     *
     * Files in 'private', 'user', 'lead' and 'export' modules are only accessible
     * to the user who uploaded them (unless the caller is admin/owner).
     *
     * @param  array  $fileRecord  The file record from the database.
     * @return bool True if the module restricts access to the file owner.
     */
    public function isOwnerRestrictedModule(array $fileRecord): bool
    {
        return in_array(self::normalizeModule($fileRecord['module'] ?? ''), self::OWNER_RESTRICTED_MODULES, true);
    }

    /**
     * Resolves the owning project id for a file record based on its module type.
     *
     * For 'project' module files the moduleId is the project id directly.
     * For 'ticket' module files the owning ticket is looked up to find its project.
     * All other module types return null (handled by the owner-restriction check).
     *
     * @param  array  $fileRecord  The file record from the database.
     * @return int|null The owning project id, or null when no project context applies.
     */
    public function resolveProjectId(array $fileRecord): ?int
    {
        return $this->fileRepository->getProjectIdForFile($fileRecord);
    }

    /**
     * Authorizes the current user to upload a file against a target module/moduleId.
     *
     * The /files/upload (alias /api/files) endpoint takes module + moduleId straight from the
     * request, so every target is checked here and upload() enforces the same verdict in-body:
     *  - project-scoped targets (project/ticket) need files.upload in the owning project
     *    (admin/owner bypass membership); an unresolvable id fails closed
     *  - wiki targets resolve to the article's project (see resolveUploadTarget()) and need
     *    files.upload there
     *  - client targets need the global clients.edit permission
     *  - user/private targets are keyed by a user id and only accept the current user's own id
     *    (ProfileImage passes the session user's id)
     *  - lead/export (no upload flow, ids are not user ids) and empty/unknown modules are denied
     *
     * Not @api: internal authorization helper for the upload controller, not a JSON-RPC method.
     *
     * @param  string  $module  The target module (e.g. project, ticket, client); normalized here
     * @param  int  $moduleId  The target entity id within that module
     * @return bool True if the current user may upload to the target
     */
    public function userCanUploadToModule(string $module, int $moduleId): bool
    {
        [$module, $moduleId] = $this->resolveUploadTarget($module, $moduleId);

        if (in_array($module, self::PROJECT_SCOPED_MODULES, true)) {
            $projectId = $this->resolveProjectId(['module' => $module, 'moduleId' => $moduleId]);

            return $projectId !== null && $this->can(FilesPermissions::UPLOAD, $projectId);
        }

        if ($module === self::CLIENT_MODULE) {
            return $moduleId > 0 && $this->can(ClientsPermissions::EDIT);
        }

        // user/private files are keyed by their owner's user id: only the owner may upload there.
        if (in_array($module, self::USER_OWNED_UPLOAD_MODULES, true)) {
            $currentUserId = $this->currentUserId();

            return $currentUserId !== null && $moduleId === $currentUserId;
        }

        // lead/export (no in-app upload flow; their ids are not user ids), empty or unknown: deny.
        return false;
    }

    /**
     * Resolves a file by its encoded name, authorizes the CURRENT (session) user, and returns
     * the file response.
     *
     * Project-scoped files require files.view in the owning project (readonly+; admin/owner bypass
     * project membership — equivalent to the prior admin-bypass + isUserAssignedToProject check).
     * Owner-restricted modules require the caller to be the uploader. Authorization always uses the
     * session user, never the $userId argument: this @api method previously trusted the passed id,
     * so a JSON-RPC caller could read any owner-restricted file by claiming to be its uploader.
     *
     * @param  string  $encName  The encoded (hashed) filename without extension.
     * @param  int  $userId  Retained for signature/RPC compatibility; not used for authorization.
     * @return Response The file content response, 403 if unauthorized, or 404 if not found.
     *
     * @throws \Exception
     *
     * @api
     */
    public function getFileForUser(string $encName, int $userId): Response
    {
        $fileRecord = $this->fileRepository->getFileByEncName($encName);

        if ($fileRecord === false) {
            return new Response('File not found', Response::HTTP_NOT_FOUND);
        }

        // Use DB values instead of user-supplied params to prevent parameter tampering
        $ext = $fileRecord['extension'];
        $realName = FileManager::displayName((string) $fileRecord['realName'], (string) $ext);

        $currentUserId = $this->currentUserId();
        $module = self::normalizeModule($fileRecord['module'] ?? '');

        if (! $this->canViewFile($module, $fileRecord, $currentUserId)) {
            Log::warning('Unauthorized file access attempt', [
                'userId' => $currentUserId,
                'fileId' => $fileRecord['id'],
                'module' => $module,
            ]);

            return new Response('', Response::HTTP_FORBIDDEN);
        }

        // Construct the file name from trusted DB values
        $fileName = $encName.'.'.$ext;

        $response = $this->fileManager->getFile($fileName, $realName);

        if ($response === false) {
            return new Response('File not found', Response::HTTP_NOT_FOUND);
        }

        return $response;
    }

    /**
     * The start of a file the current user may open, by its id: its name, content type, full size
     * and, when it's UTF-8 text, at most $maxBytes bytes of it from the beginning (cut at a whole
     * character). The same access check as downloading it (getFileForUser), and the rest of the
     * file is never read. Content is null for anything that isn't UTF-8 text, so the result is
     * always safe to send as JSON.
     *
     * @return array{name: string, type: string, size: int, content: ?string}|false False when
     *                                                                              there's no such file, or the current user can't open it.
     *
     * @api
     */
    public function getFileStart(int $fileId, int $maxBytes): array|false
    {
        $fileRecord = $this->fileRepository->getFile($fileId);
        if ($fileRecord === false || $maxBytes < 1) {
            return false;
        }

        if (! $this->canViewFile(self::normalizeModule($fileRecord['module'] ?? ''), $fileRecord, $this->currentUserId())) {
            return false;
        }

        $start = $this->fileManager->readStart($fileRecord['encName'].'.'.$fileRecord['extension'], $maxBytes);
        if ($start === false) {
            return false;
        }

        return [
            'name' => FileManager::displayName((string) $fileRecord['realName'], (string) $fileRecord['extension']),
            'type' => $start['mimeType'],
            'size' => $start['size'],
            'content' => self::textStart($start['content'], $maxBytes, $start['size'] > strlen($start['content'])),
        ];
    }

    /**
     * The bytes as text, or null when they aren't UTF-8 text. When the read stopped before the end
     * of the file ($cut), a character split by the cut is dropped; nothing else is.
     */
    private static function textStart(string $bytes, int $maxBytes, bool $cut): ?string
    {
        $text = substr($bytes, 0, $maxBytes);

        // Only a cut read can end inside a character: drop that start of a character (a lead byte
        // and fewer continuation bytes than it needs), never other bytes.
        if ($cut && preg_match('/(?:[\xC2-\xDF]|[\xE0-\xEF][\x80-\xBF]?|[\xF0-\xF4][\x80-\xBF]{0,2})$/', $text, $tail) === 1) {
            $text = substr($text, 0, -strlen($tail[0]));
        }

        return mb_check_encoding($text, 'UTF-8') && ! str_contains($text, "\0") ? $text : null;
    }

    /**
     * Whether the current user may view/download a stored file.
     *
     *  - project-scoped files need files.view in the owning project; an unresolvable project
     *    (e.g. a deleted ticket) is denied
     *  - client files need the global clients.view permission
     *  - owner-restricted files are limited to their uploader
     *  - legacy files with an empty module stay readable by any authenticated user
     *  - files with any other unknown module are limited to their uploader (fail closed)
     *
     * @param  string  $module  The normalized module of the file.
     * @param  array  $fileRecord  The file record from the database.
     * @param  int|null  $currentUserId  The session user id.
     */
    private function canViewFile(string $module, array $fileRecord, ?int $currentUserId): bool
    {
        if (in_array($module, self::PROJECT_SCOPED_MODULES, true)) {
            $projectId = $this->resolveProjectId(['module' => $module, 'moduleId' => $fileRecord['moduleId'] ?? null]);

            return $projectId !== null && $this->can(FilesPermissions::VIEW, $projectId);
        }

        if ($module === self::CLIENT_MODULE) {
            return $this->can(ClientsPermissions::VIEW);
        }

        // Legacy rows with an empty module: MySQL stored '' for module values outside the column's
        // enum (earlier editor uploads to wiki articles). They carry no context to authorize
        // against and are embedded in content other users read, so downloads keep their prior
        // behaviour: any authenticated user. Listing, uploading and deleting stay strict.
        if ($module === '') {
            return $currentUserId !== null;
        }

        // Owner-restricted and unknown modules: only the uploader.
        return $currentUserId !== null && (int) ($fileRecord['userId'] ?? 0) === $currentUserId;
    }

    /**
     * Handles the upload/delete POST action for the file browser controllers.
     *
     * Dispatches based on the submitted POST/FILES payload and returns a structured
     * result describing the action taken and its outcome so the controller can render
     * the appropriate notification (and redirect after a successful delete).
     *
     * @param  array  $post  The POST payload (expects 'delFile' and/or 'upload').
     * @param  array  $files  The FILES payload (expects 'file').
     * @param  string  $module  The module the upload belongs to (e.g. 'project').
     * @param  int|string|null  $moduleId  The module entity id the upload belongs to.
     * @return array{action: string|null, success: bool} The action ('delete'|'upload'|null) and whether it succeeded.
     *
     * @throws BindingResolutionException
     *
     * Not @api: an internal controller helper shaped around $_POST/$_FILES, called in-process by the
     * Browse/ShowAll controllers. It is deliberately NOT JSON-RPC reachable — its delegates
     * (deleteFile/upload) self-authorize, but the request-array signature is not an API surface.
     */
    public function handleFileAction(array $post, array $files, string $module, int|string|null $moduleId): array
    {
        if (isset($post['delFile'])) {
            return [
                'action' => 'delete',
                'success' => $this->deleteFile($post['delFile']),
            ];
        }

        if (isset($post['upload']) || isset($files['file'])) {
            if (isset($files['file'])) {
                try {
                    $result = $this->upload($files, $module, $moduleId);
                } catch (AuthorizationException) {
                    // A denied upload becomes a clean "upload failed" notification, not a 403 page.
                    return ['action' => 'upload', 'success' => false];
                }

                // upload() returns the file metadata array on success, or a string/false on failure.
                return ['action' => 'upload', 'success' => is_array($result)];
            }

            return ['action' => 'upload', 'success' => false];
        }

        return ['action' => null, 'success' => false];
    }
}
