<?php

declare(strict_types=1);

namespace Leantime\Domain\Blueprints\Services;

use DOMDocument;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Domains\BaseService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\NotFoundException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Modules\ProjectModules;
use Leantime\Domain\Blueprints\Events\CanvasCreated;
use Leantime\Domain\Blueprints\Events\CanvasItemCreated;
use Leantime\Domain\Blueprints\Events\CanvasItemUpdated;
use Leantime\Domain\Blueprints\Models\CanvasTemplate;
use Leantime\Domain\Blueprints\Permissions\BlueprintsPermissions;
use Leantime\Domain\Blueprints\Repositories\Blueprints as BlueprintsRepository;
use Leantime\Domain\ContentTemplates\Services\ContentTemplateRegistry;
use Leantime\Domain\Projects\Repositories\Projects as ProjectRepository;
use Leantime\Domain\Users\Repositories\Users as UserRepository;

/**
 * Blueprints service - business logic for unified canvas boards.
 *
 * Replaces the old Canvas\Services\Canvas by using the Blueprints repo
 * and TemplateRegistry directly instead of dynamically resolving variant repos.
 *
 * Authorization: canvas boards and items are PROJECT-scoped (each board belongs to one
 * project; items belong to a board). Every by-id board/item operation routes through this
 * service, which resolves the entity's REAL project via the repository's fail-closed
 * resolvers and authorizes the matching {@see BlueprintsPermissions} verb against it. A
 * resolver returning null (missing id, or an id whose board is a different canvas type — the
 * shared `zp_canvas`/`zp_canvas_items` tables hold every variant under one id sequence) is
 * treated as DENY, never as "fall back to the session project". Controllers therefore call
 * these methods instead of the repository directly.
 *
 * @api
 */
class Blueprints extends BaseService
{
    /** Most items addBlueprintItems() takes in one call. */
    public const MAX_ITEMS_PER_CALL = 50;

    private readonly BlueprintsRepository $blueprintsRepo;

    private readonly TemplateRegistry $templateRegistry;

    private LanguageCore $language;

    private readonly ContentTemplateRegistry $contentTemplates;

    /**
     * @param  BlueprintsRepository  $blueprintsRepo  Blueprints repository
     * @param  TemplateRegistry  $templateRegistry  Canvas template registry
     * @param  LanguageCore  $language  Language service for translations
     * @param  ContentTemplateRegistry  $contentTemplates  Content templates registry — used to auto-apply a blueprint's optional startContent on board creation
     * @param  ProjectModules  $projectModules  Per-project module switches (Blueprints can be off in a project)
     */
    public function __construct(
        BlueprintsRepository $blueprintsRepo,
        TemplateRegistry $templateRegistry,
        LanguageCore $language,
        ContentTemplateRegistry $contentTemplates,
        private ProjectModules $projectModules,
    ) {
        $this->blueprintsRepo = $blueprintsRepo;
        $this->templateRegistry = $templateRegistry;
        $this->language = $language;
        $this->contentTemplates = $contentTemplates;
    }

    // ---------------------------------------------------------------------------------------
    // Secured by-id board/item CRUD chokepoint.
    //
    // Controllers call these instead of the repository so authorization happens against the
    // entity's REAL project. Reads soft-deny (return the same neutral value as "missing") so
    // they never become a cross-project existence oracle; writes fail closed with an
    // AuthorizationException. These are intentionally NOT @api — they are the canvas
    // controllers' write surface, not part of the JSON-RPC API.
    // ---------------------------------------------------------------------------------------

    /**
     * Fetch a single canvas item by id, authorized for VIEW against the item's real project.
     *
     * @param  int  $id  Canvas item id
     * @param  string  $canvasType  Board type the item must belong to (e.g. "swotcanvas")
     * @return array<string, mixed>|false The item with its real `projectId`, or false when
     *                                    missing/foreign/unauthorized
     */
    public function getCanvasItem(int $id, string $canvasType): array|false
    {
        $projectId = $this->blueprintsRepo->getCanvasItemProjectId($id, $canvasType);
        if ($projectId === null || ! $this->can(BlueprintsPermissions::VIEW, $projectId)) {
            return false;
        }

        $canvasItem = $this->blueprintsRepo->getSingleCanvasItem($id);
        if (! is_array($canvasItem)) {
            return false;
        }

        // The dialog checks edit/comment rights against the item's own project, not the session's.
        $canvasItem['projectId'] = $projectId;

        return $canvasItem;
    }

    /**
     * Fetch a single canvas board by id, authorized for VIEW against the board's real project.
     *
     * @param  int  $canvasId  Canvas board id
     * @param  string  $canvasType  Board type the board must be of
     * @return array<int, array<string, mixed>>|false Board rows, or false when missing/foreign/unauthorized
     */
    public function getBoard(int $canvasId, string $canvasType): array|false
    {
        $projectId = $this->blueprintsRepo->getCanvasProjectId($canvasId, $canvasType);
        if ($projectId === null || ! $this->can(BlueprintsPermissions::VIEW, $projectId)) {
            return false;
        }

        return $this->blueprintsRepo->getSingleCanvas($canvasId, $canvasType);
    }

    /**
     * List the items of a canvas board, authorized for VIEW against the board's real project.
     * Returns an empty array (the neutral "no items" value) for a missing/foreign/unauthorized
     * board, so a foreign board id is indistinguishable from an empty one.
     *
     * @param  int  $canvasId  Canvas board id
     * @param  string  $canvasType  Board type the board must be of
     * @param  string  $commentModule  Comment module key for the item comment count join
     * @return array<int, array<string, mixed>>
     */
    public function getBoardItems(int $canvasId, string $canvasType, string $commentModule): array
    {
        $projectId = $this->blueprintsRepo->getCanvasProjectId($canvasId, $canvasType);
        if ($projectId === null || ! $this->can(BlueprintsPermissions::VIEW, $projectId)) {
            return [];
        }

        return $this->blueprintsRepo->getCanvasItemsById($canvasId, $commentModule);
    }

    /**
     * List a project's boards of one canvas type, authorized for VIEW on that project. A project
     * the caller can't view gives the same empty list as a project without boards.
     *
     * @param  int  $projectId  Project id
     * @param  string  $canvasType  Board type (e.g. "swotcanvas", "whiteboardscanvas")
     * @return array<int, array<string, mixed>> Boards (id, title, author, created, description,
     *                                          boxItems = number of items), ordered by title
     */
    public function getBoards(int $projectId, string $canvasType): array
    {
        if ($projectId <= 0 || ! $this->can(BlueprintsPermissions::VIEW, $projectId)) {
            return [];
        }

        $boards = $this->blueprintsRepo->getAllCanvas($projectId, $canvasType);

        return is_array($boards) ? $boards : [];
    }

    /**
     * Create a canvas item, authorized for CREATE against the target board's real project.
     *
     * @param  array<string, mixed>  $values  Item values (must include `canvasId`)
     * @param  string  $canvasType  Board type the target board must be of
     * @return false|string New item id, or false on insert failure
     *
     * @throws AuthorizationException When the target board is unknown/foreign or CREATE is denied.
     */
    public function createCanvasItem(array $values, string $canvasType): false|string
    {
        $projectId = $this->blueprintsRepo->getCanvasProjectId((int) ($values['canvasId'] ?? 0), $canvasType);
        if ($projectId === null) {
            throw new AuthorizationException;
        }
        $this->authorize(BlueprintsPermissions::CREATE, $projectId);

        $newId = $this->blueprintsRepo->addCanvasItem($values);

        if ($newId !== false && (int) $newId > 0) {
            CanvasItemCreated::dispatch(canvasItemId: (int) $newId, type: $canvasType, projectId: $projectId);
        }

        return $newId;
    }

    /**
     * Update a canvas item, authorized for EDIT against the item's real project. The board id
     * is resolved from the existing item — `canvasId` in the payload is ignored for scope, so
     * an item cannot be relocated into another project.
     *
     * @param  array<string, mixed>  $values  Item values (must include `itemId` or `id`)
     * @param  string  $canvasType  Board type the item must belong to
     *
     * The id is validated strictly (an array such as `itemId[]=N` is rejected rather than cast)
     * and the SAME authorized id is written back into the payload, so the row that is written is
     * always the row that was authorized.
     *
     * @throws AuthorizationException When the item id is invalid, the item is unknown/foreign or EDIT is denied.
     */
    public function updateCanvasItem(array $values, string $canvasType): void
    {
        $rawItemId = $values['itemId'] ?? $values['id'] ?? null;
        $itemId = is_int($rawItemId) || is_string($rawItemId) ? filter_var($rawItemId, FILTER_VALIDATE_INT) : false;
        if ($itemId === false || $itemId <= 0) {
            throw new AuthorizationException;
        }

        $projectId = $this->blueprintsRepo->getCanvasItemProjectId($itemId, $canvasType);
        if ($projectId === null) {
            throw new AuthorizationException;
        }
        $this->authorize(BlueprintsPermissions::EDIT, $projectId);

        // Write exactly the id that was authorized.
        $values['itemId'] = $itemId;
        $values['id'] = $itemId;

        $this->blueprintsRepo->editCanvasItem($values);

        CanvasItemUpdated::dispatch(
            canvasItemId: $itemId,
            changedFields: $this->fieldNames($values),
            legacyHook: __FUNCTION__,
        );
    }

    /**
     * Extract the canvas-item field names from a controller payload for the
     * CanvasItemUpdated event, dropping the transport/identifier keys (id,
     * itemId, canvasId, changeItem, routing params) that ride along in the
     * payload but are not columns — so `changedFields` reads as field names,
     * not request plumbing.
     *
     * @param  array<string, mixed>  $payload
     * @return array<int, string>
     */
    private function fieldNames(array $payload): array
    {
        $transportKeys = ['id', 'itemId', 'canvasId', 'changeItem', 'action', 'module'];

        return array_values(array_diff(array_map(strval(...), array_keys($payload)), $transportKeys));
    }

    /**
     * Patch allowlisted columns of a canvas item, authorized for EDIT against the item's real
     * project. Used by the inline board-update API.
     *
     * @param  int  $id  Canvas item id
     * @param  array<string, mixed>  $params  Fields to patch (allowlisted in the repository)
     * @param  string  $canvasType  Board type the item must belong to
     * @return bool False when no allowlisted columns were present (a client error, not a denial)
     *
     * @throws AuthorizationException When the item is unknown/foreign or EDIT is denied.
     *
     * @api
     */
    #[RequiresPermission(BlueprintsPermissions::EDIT, entityScoped: true)]
    public function patchCanvasItem(int $id, array $params, string $canvasType): bool
    {
        $projectId = $this->blueprintsRepo->getCanvasItemProjectId($id, $canvasType);
        if ($projectId === null) {
            throw new AuthorizationException;
        }
        $this->authorize(BlueprintsPermissions::EDIT, $projectId);

        $patched = $this->blueprintsRepo->patchCanvasItem($id, $params);

        if ($patched) {
            CanvasItemUpdated::dispatch(
                canvasItemId: $id,
                changedFields: $this->fieldNames($params),
                legacyHook: __FUNCTION__,
            );
        }

        return $patched;
    }

    /**
     * Change one column of a canvas item, starting from what is stored now, authorized for EDIT
     * against the item's real project. $change gets the stored value and returns the new one.
     * The row is locked while it runs, so two changes at the same time can't overwrite each
     * other (for example two "add these notes" calls on one whiteboard).
     *
     * @param  int  $id  Canvas item id
     * @param  string  $field  A patchable column (see the repository's allowlist)
     * @param  callable(?string): string  $change  Gets the stored value, returns the new one
     * @param  string  $canvasType  Board type the item must belong to
     * @return bool True when the new value is stored (or was already stored), false when the
     *              item no longer exists
     *
     * @throws AuthorizationException When the item is unknown/foreign or EDIT is denied.
     * @throws \InvalidArgumentException When $field isn't a patchable column.
     */
    public function changeCanvasItemField(int $id, string $field, callable $change, string $canvasType): bool
    {
        $projectId = $this->blueprintsRepo->getCanvasItemProjectId($id, $canvasType);
        if ($projectId === null) {
            throw new AuthorizationException;
        }
        $this->authorize(BlueprintsPermissions::EDIT, $projectId);

        $changed = $this->blueprintsRepo->changeCanvasItemField($id, $field, $change);
        if ($changed === null) {
            return false;
        }

        if ($changed) {
            CanvasItemUpdated::dispatch(canvasItemId: $id, changedFields: [$field]);
        }

        return true;
    }

    /**
     * Delete a canvas item, authorized for DELETE against the item's real project.
     *
     * @param  int  $id  Canvas item id
     * @param  string  $canvasType  Board type the item must belong to
     *
     * @throws AuthorizationException When the item is unknown/foreign or DELETE is denied.
     */
    public function deleteCanvasItem(int $id, string $canvasType): void
    {
        $projectId = $this->blueprintsRepo->getCanvasItemProjectId($id, $canvasType);
        if ($projectId === null) {
            throw new AuthorizationException;
        }
        $this->authorize(BlueprintsPermissions::DELETE, $projectId);

        $this->blueprintsRepo->delCanvasItem($id);
    }

    /**
     * Create a canvas board, authorized for CREATE against the target project.
     *
     * @param  array<string, mixed>  $values  Board values (must include `projectId`)
     * @param  string  $canvasType  Board type to create
     * @return false|string New board id, or false on insert failure
     *
     * @throws AuthorizationException When projectId is missing or CREATE is denied.
     */
    public function createBoard(array $values, string $canvasType): false|string
    {
        $projectId = (int) ($values['projectId'] ?? 0);
        if ($projectId === 0) {
            throw new AuthorizationException;
        }
        $this->authorize(BlueprintsPermissions::CREATE, $projectId);

        $newId = $this->blueprintsRepo->addCanvas($values, $canvasType);

        if ($newId !== false) {
            $this->applyStartContent((int) $newId, $canvasType);

            CanvasCreated::dispatch(canvasId: (int) $newId, type: $canvasType, projectId: $projectId);
        }

        return $newId;
    }

    /**
     * If the blueprint for this canvas type declares a startContent
     * reference, look up the matching ContentTemplate and apply it to the
     * freshly-created board. Silent no-op when the blueprint has no
     * starter content or the referenced template can't be found — board
     * creation never fails because of a missing/broken starter.
     */
    private function applyStartContent(int $canvasId, string $canvasType): void
    {
        // createBoard() is invoked with the DATABASE type (e.g. "swotcanvas",
        // "logicmodelcanvas"), but both registries key by the SLUG form
        // ("swot", "logicmodel"). Use getByDatabaseType() to bridge, then
        // pass the resolved slug to the ContentTemplates lookups so both
        // sides agree on the identifier. Prior to this the initial registry
        // read silently returned null and the whole feature was a no-op.
        $blueprint = $this->templateRegistry->getByDatabaseType($canvasType);
        if ($blueprint === null || $blueprint->startContent === null) {
            return;
        }

        $slug = $blueprint->slug;

        $contentTpl = $this->contentTemplates->get($slug, $blueprint->startContent);
        if ($contentTpl === null) {
            Log::debug(sprintf(
                'Blueprints::createBoard: blueprint "%s" references startContent "%s" but the template was not found.',
                $slug,
                $blueprint->startContent
            ));

            return;
        }

        $applier = $this->contentTemplates->applierFor($slug);
        if ($applier === null) {
            return;
        }

        try {
            $applier->apply($canvasId, $contentTpl, [
                'userId' => (int) session('userdata.id'),
                'mode' => 'add',
            ]);
        } catch (\Throwable $e) {
            // Don't let a bad starter break board creation. Log + move on.
            Log::warning(sprintf(
                'Blueprints::createBoard: startContent "%s" failed to apply to canvas %d: %s',
                $blueprint->startContent,
                $canvasId,
                $e->getMessage()
            ));
        }
    }

    /**
     * Whether a new title for a board is already the title of another board of the same type in its
     * project. The title the board has now is always free, also when another board shares it.
     *
     * @param  int  $canvasId  The board that gets the title
     * @param  string  $title  New title
     * @param  string  $canvasType  Board type the board must be of
     * @return bool False as well when the board is unknown or not visible to the user: renaming it is refused anyway.
     */
    public function isTitleOfAnotherBoard(int $canvasId, string $title, string $canvasType): bool
    {
        $board = $this->getBoard($canvasId, $canvasType);
        if ($board === false || $board === [] || $board[0]['title'] === $title) {
            return false;
        }

        return $this->blueprintsRepo->otherBoardHasTitle($canvasId, (int) $board[0]['projectId'], $title, $canvasType);
    }

    /**
     * Rename a canvas board, authorized for EDIT against the board's real project.
     *
     * @param  int  $canvasId  Canvas board id
     * @param  string  $title  New title
     * @param  string  $canvasType  Board type the board must be of
     *
     * @throws AuthorizationException When the board is unknown/foreign or EDIT is denied.
     */
    public function renameBoard(int $canvasId, string $title, string $canvasType): mixed
    {
        $projectId = $this->blueprintsRepo->getCanvasProjectId($canvasId, $canvasType);
        if ($projectId === null) {
            throw new AuthorizationException;
        }
        $this->authorize(BlueprintsPermissions::EDIT, $projectId);

        return $this->blueprintsRepo->updateCanvas(['id' => $canvasId, 'title' => $title]);
    }

    /**
     * Copy a canvas board into a target project. Requires VIEW on the SOURCE board's real
     * project (you must be able to read what you copy) AND CREATE in the target project.
     *
     * @param  int  $sourceCanvasId  Source board id
     * @param  int  $targetProjectId  Destination project id
     * @param  int  $authorId  Author of the new board
     * @param  string  $title  New board title
     * @param  string  $canvasType  Board type the source must be of (and the copy will be)
     * @return int New board id
     *
     * @throws AuthorizationException When the source is unknown/foreign, or VIEW/CREATE is denied.
     */
    public function copyBoard(int $sourceCanvasId, int $targetProjectId, int $authorId, string $title, string $canvasType): int
    {
        $sourceProjectId = $this->blueprintsRepo->getCanvasProjectId($sourceCanvasId, $canvasType);
        if ($sourceProjectId === null || $targetProjectId <= 0) {
            throw new AuthorizationException;
        }
        $this->authorize(BlueprintsPermissions::VIEW, $sourceProjectId);
        $this->authorize(BlueprintsPermissions::CREATE, $targetProjectId);

        $newCanvasId = $this->blueprintsRepo->copyCanvas($targetProjectId, $sourceCanvasId, $authorId, $title, $canvasType);

        if ($newCanvasId > 0) {
            CanvasCreated::dispatch(canvasId: $newCanvasId, type: $canvasType, projectId: $targetProjectId);
        }

        return $newCanvasId;
    }

    /**
     * Merge a source board's items into a target board. Requires EDIT on the TARGET board's
     * real project and VIEW on the SOURCE board's real project — both resolved by id, so
     * neither can cross a project boundary.
     *
     * @param  int  $targetCanvasId  Board receiving the items
     * @param  int  $sourceCanvasId  Board whose items are copied
     * @param  string  $canvasType  Board type both boards must be of
     *
     * @throws AuthorizationException When either board is unknown/foreign, or EDIT/VIEW is denied.
     */
    public function mergeBoard(int $targetCanvasId, int $sourceCanvasId, string $canvasType): bool
    {
        $targetProjectId = $this->blueprintsRepo->getCanvasProjectId($targetCanvasId, $canvasType);
        $sourceProjectId = $this->blueprintsRepo->getCanvasProjectId($sourceCanvasId, $canvasType);
        if ($targetProjectId === null || $sourceProjectId === null) {
            throw new AuthorizationException;
        }
        $this->authorize(BlueprintsPermissions::EDIT, $targetProjectId);
        $this->authorize(BlueprintsPermissions::VIEW, $sourceProjectId);

        return $this->blueprintsRepo->mergeCanvas($targetCanvasId, $sourceCanvasId);
    }

    /**
     * Delete a canvas board (and its items), authorized for DELETE against the board's real
     * project.
     *
     * @param  int  $canvasId  Canvas board id
     * @param  string  $canvasType  Board type the board must be of
     *
     * @throws AuthorizationException When the board is unknown/foreign or DELETE is denied.
     */
    public function deleteBoard(int $canvasId, string $canvasType): void
    {
        $projectId = $this->blueprintsRepo->getCanvasProjectId($canvasId, $canvasType);
        if ($projectId === null) {
            throw new AuthorizationException;
        }
        $this->authorize(BlueprintsPermissions::DELETE, $projectId);

        $this->blueprintsRepo->deleteCanvas($canvasId);
    }

    /**
     * Validate that a resolved import file path is safe to read.
     *
     * Rejects files outside a fixed allow-list of local directories and
     * requires a known extension. The caller must resolve the path via
     * {@see realpath()} first — realpath canonicalizes the path (resolves
     * symlinks, relative segments, and `..` traversal) so the allow-list
     * check operates on the true absolute path rather than the
     * user-supplied string.
     *
     * The allow-list covers two directories:
     *  - the PHP upload temp directory (UI file-upload flow), and
     *  - the shipped fixture directory under the Blueprints domain.
     *
     * base_path('userfiles') is intentionally EXCLUDED: the global userfiles
     * storage is managed by the Files domain with per-file authorization.
     * Allowing import() to read arbitrary .xml files from userfiles would
     * bypass that authorization — a caller with CREATE on any project could
     * ingest files they should not have access to.
     *
     * .xml files in sys_get_temp_dir() are accepted by design: this is how PHP
     * delivers uploaded files to the application (upload_tmp_dir / sys_temp_dir).
     * On Unix systems the temp directory is typically world-writable with the
     * sticky bit; the allow-list check is the gate, and we accept the residual
     * risk that another local user could place a malicious .xml there — that
     * attacker already has local code execution as the web server user, so
     * crafting a temp file does not represent an additional escalation.
     *
     * @param  string  $resolvedPath  Already-resolved absolute path (from realpath)
     * @return bool True when the path is within an allowed directory
     *              and has an allowed extension
     */
    private function isImportPathAllowed(string $resolvedPath): bool
    {
        $allowedDirs = [
            sys_get_temp_dir(),
            APP_ROOT.'/app/Domain/Blueprints/imports',
        ];

        // Validate file extension — only XML is permitted because import()
        // parses via DOMDocument::loadXML(). Shipped fixture files under the
        // imports/ directory are .xml as well.
        $ext = strtolower(pathinfo($resolvedPath, PATHINFO_EXTENSION));
        if ($ext !== 'xml') {
            Log::warning('Blueprints import: disallowed file extension', [
                'resolvedPath' => $resolvedPath,
                'extension' => $ext,
            ]);

            return false;
        }

        // Anchor each allowed directory with a trailing separator so
        // str_starts_with doesn't match sibling-prefix paths (e.g.
        // /tmp-evil/x must NOT match against allowed /tmp).
        foreach ($allowedDirs as $allowedDir) {
            $resolvedAllowed = realpath($allowedDir);

            if ($resolvedAllowed === false) {
                continue;
            }

            if (str_starts_with($resolvedPath, $resolvedAllowed.DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        Log::warning('Blueprints import: path traversal or SSRF attempt blocked', [
            'resolvedPath' => $resolvedPath,
        ]);

        return false;
    }

    /**
     * Import a canvas board from an XML file.
     *
     * Parses the XML, validates its structure, then creates a new canvas board
     * with all items from the file.
     *
     * @param  string  $filename  Path to the XML file
     * @param  string  $canvasSlug  Canvas type slug (e.g., "swot", "lean")
     * @param  int  $projectId  Project identifier
     * @param  int  $authorId  Author user identifier
     * @return false|int False on failure, or the new canvas board ID on success
     *
     * @throws BindingResolutionException
     * @throws AuthorizationException When the user cannot create canvases in $projectId.
     *
     * @api
     */
    #[RequiresPermission(BlueprintsPermissions::CREATE, entityScoped: true)]
    public function import(string $filename, string $canvasSlug, int $projectId, int $authorId): false|int
    {
        // Authorize CREATE against the TARGET project (the destination of the import), not the
        // session project — import is reachable via RPC with an arbitrary projectId.
        $this->authorize(BlueprintsPermissions::CREATE, $projectId);

        $template = $this->templateRegistry->get($canvasSlug);
        if ($template === null) {
            Log::error("Blueprints import failed: unknown canvas slug '{$canvasSlug}'");

            return false;
        }

        $dom = new DOMDocument('1.0', 'UTF-8');

        // Validate the file path and extension to prevent SSRF and Local File
        // Inclusion. Reject URL wrappers (http://, ftp://, etc.), restrict
        // reads to allowed local directories, and require a known import
        // extension.
        $resolvedPath = realpath($filename);
        if ($resolvedPath === false) {
            Log::warning('Blueprints import: file not found or path does not exist', [
                'filename' => $filename,
            ]);

            return false;
        }

        if (! $this->isImportPathAllowed($resolvedPath)) {
            return false;
        }

        // Guard against non-regular files (FIFO, device, socket) in
        // world-writable /tmp — a named pipe named *.xml would hang the
        // request if read without this check.
        if (! is_file($resolvedPath) || ! is_readable($resolvedPath)) {
            Log::warning('Blueprints import: path is not a readable regular file', [
                'resolvedPath' => $resolvedPath,
            ]);

            return false;
        }

        $canvasData = file_get_contents($resolvedPath);
        if ($canvasData === false) {
            return false;
        }

        // Defend against XXE-based SSRF: LIBXML_NONET disables network access
        // during parsing. PHP 8.0+ disables external entity loading by default;
        // this flag provides defense-in-depth for older or misconfigured builds.
        $oldInternalErrors = libxml_use_internal_errors(true);
        $oldErrorReporting = error_reporting(error_reporting() & ~E_WARNING);
        $status = $dom->loadXML($canvasData, LIBXML_NONET);
        error_reporting($oldErrorReporting);
        libxml_use_internal_errors($oldInternalErrors);
        if ($status === false) {
            return false;
        }

        $canvasAry = ['projectId' => $projectId, 'author' => $authorId];
        $recordsAry = [];

        $canvasNodeList = $dom->getElementsByTagName('canvas');
        if ($canvasNodeList->count() !== 1) {
            return false;
        }

        $importedCanvasName = $canvasNodeList->item(0)->getAttribute('key');

        $titleNodeList = $canvasNodeList->item(0)->getElementsByTagName('title');
        if ($titleNodeList->count() !== 1) {
            return false;
        }
        $canvasAry['title'] = $titleNodeList->item(0)->nodeValue;

        $dataNodeList = $canvasNodeList->item(0)->getElementsByTagName('content');
        if ($dataNodeList->count() !== 1) {
            return false;
        }

        $elementNodeList = $dataNodeList->item(0)->getElementsByTagName('element');

        // Resolved here rather than at the top of the method: it is only needed to map
        // item authors below, so a rejected path or malformed document never pays for
        // building a database-backed repository.
        $users = app()->make(UserRepository::class);

        foreach ($elementNodeList as $elementNode) {
            if (! $elementNode->hasAttribute('key')) {
                return false;
            }
            $elementKey = $elementNode->getAttribute('key');

            $itemNodeList = $elementNode->getElementsByTagName('item');
            foreach ($itemNodeList as $itemName) {
                $authorNodeList = $itemName->getElementsByTagName('author');
                if ($authorNodeList->count() !== 1) {
                    return false;
                }
                if (! $authorNodeList->item(0)->hasAttribute('firstname')) {
                    return false;
                }
                $authorFirstname = $authorNodeList->item(0)->getAttribute('firstname');
                if (! $authorNodeList->item(0)->hasAttribute('lastname')) {
                    return false;
                }
                $authorLastname = $authorNodeList->item(0)->getAttribute('lastname');
                $author = $users->getUserIdByName($authorFirstname, $authorLastname);
                if ($author === false) {
                    $author = $authorId;
                }

                $descriptionNodeList = $itemName->getElementsByTagName('description');
                if ($descriptionNodeList->count() !== 1) {
                    return false;
                }
                $description = $descriptionNodeList->item(0)->nodeValue;

                $statusNodeList = $itemName->getElementsByTagName('status');
                if ($statusNodeList->count() !== 1) {
                    return false;
                }
                if (! $statusNodeList->item(0)->hasAttribute('key')) {
                    return false;
                }
                $statusKey = $statusNodeList->item(0)->getAttribute('key');

                $relatesNodeList = $itemName->getElementsByTagName('relates');
                if ($relatesNodeList->count() !== 1) {
                    return false;
                }
                if (! $relatesNodeList->item(0)->hasAttribute('key')) {
                    return false;
                }
                $relates = $relatesNodeList->item(0)->getAttribute('key');

                $assumptionsNodeList = $itemName->getElementsByTagName('assumptions');
                if ($assumptionsNodeList->count() !== 1) {
                    return false;
                }
                $assumptions = empty($assumptionsNodeList->item(0)->nodeValue) ? '' :
                    $dom->saveHTML($assumptionsNodeList->item(0)->firstChild);

                $importDataNodeList = $itemName->getElementsByTagName('data');
                if ($importDataNodeList->count() !== 1) {
                    return false;
                }
                $data = empty($importDataNodeList->item(0)->nodeValue) ? '' :
                    $dom->saveHTML($importDataNodeList->item(0)->firstChild);

                $conclusionNodeList = $itemName->getElementsByTagName('conclusion');
                if ($conclusionNodeList->count() !== 1) {
                    return false;
                }
                $conclusion = empty($conclusionNodeList->item(0)->nodeValue) ? '' :
                    $dom->saveHTML($conclusionNodeList->item(0)->firstChild);

                $recordsAry[] = [
                    'description' => $description,
                    'assumptions' => $assumptions,
                    'data' => $data,
                    'conclusion' => $conclusion,
                    'box' => $elementKey,
                    'author' => $author,
                    'status' => $statusKey,
                    'relates' => $relates,
                    'milestoneId' => '',
                ];
            }
        }

        $expectedCanvasKey = $template->getDatabaseType();
        if ($expectedCanvasKey !== $importedCanvasName) {
            return false;
        }

        $canvasType = $template->getDatabaseType();

        $canvasAry['title'] .= ' [imported]';
        if ($this->blueprintsRepo->existCanvas($projectId, $canvasAry['title'], $canvasType)) {
            return false;
        }

        $canvasId = $this->blueprintsRepo->addCanvas($canvasAry, $canvasType);
        if ($canvasId === false) {
            return false;
        }

        foreach ($recordsAry as $record) {
            $record['canvasId'] = $canvasId;
            $this->blueprintsRepo->addCanvasItem($record);
        }

        CanvasCreated::dispatch(canvasId: (int) $canvasId, type: $canvasType, projectId: $projectId);

        return (int) $canvasId;
    }

    /**
     * Get progress percentages for canvas boards in a project.
     *
     * Counts items per box type for each canvas and calculates what fraction
     * of box types have at least one item.
     *
     * @param  string  $projectId  Project identifier (empty string for the current project)
     * @param  array<int, string>  $boards  Array of database canvas types to check
     * @return array<string, float> Map of canvas type to max progress (0.0 to 1.0)
     *
     * @throws BindingResolutionException
     *
     * @api
     */
    #[RequiresPermission(BlueprintsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getBoardProgress(string $projectId = '', array $boards = []): array
    {
        // An omitted project means the current one, which is also what the permission check authorized.
        $resolvedProjectId = $projectId !== '' ? (int) $projectId : (int) session('currentProject');

        $values = $this->blueprintsRepo->getCanvasProgressCount($resolvedProjectId, $boards);

        $results = [];

        foreach ($values as $row) {
            $canvasType = $row['canvasType'];

            $results[$canvasType] ??= [];

            if (! isset($results[$canvasType][$row['canvasId']])) {
                $template = $this->templateRegistry->getByDatabaseType($canvasType);
                $results[$canvasType][$row['canvasId']] = [];

                if ($template !== null) {
                    foreach ($template->boxes as $type => $box) {
                        $results[$canvasType][$row['canvasId']][$type] = 0;
                    }
                }
            }

            if ($row['box'] != '' && $row['boxItems'] > 0) {
                $results[$canvasType][$row['canvasId']][$row['box']]++;
            }
        }

        $progressResults = [];

        foreach ($results as $key => &$canvas) {
            $template = $this->templateRegistry->getByDatabaseType($key);
            $numOfBoxes = $template !== null ? count($template->boxes) : 1;

            $progressResults[$key] ??= '';

            $maxProgress = 0;
            foreach ($canvas as $canvasId => $singleCanvas) {
                $numOfBoxesFilled = 0;
                foreach ($singleCanvas as $box) {
                    if ($box > 0) {
                        $numOfBoxesFilled++;
                    }
                }
                $progress = $numOfBoxesFilled / $numOfBoxes;
                if ($progress > $maxProgress) {
                    $maxProgress = $progress;
                }
            }

            $progressResults[$key] = $maxProgress;
        }

        return $progressResults;
    }

    /**
     * A project's Blueprints boards, most recently changed first. Empty without a project or
     * without view rights in it.
     *
     * @param  int|null  $projectId  The project.
     * @param  array<int, string>  $boards  Database canvas types to include; empty means every Blueprints board type.
     * @return array<int, array<string, mixed>> Boards with id, type, title and when they last changed.
     *
     * @throws BindingResolutionException
     *
     * @api
     */
    #[RequiresPermission(BlueprintsPermissions::VIEW, entityScoped: true)]
    public function getLastUpdatedCanvas(?int $projectId = null, array $boards = []): array
    {
        // The view check lives here, not in the attribute, so every caller (API, assistant or
        // in-process) gets the same empty list for a missing project or one it can't view.
        if ($projectId === null || $projectId <= 0 || ! $this->can(BlueprintsPermissions::VIEW, $projectId)) {
            return [];
        }

        return $this->blueprintsRepo->getLastUpdatedCanvas($projectId, $boards === [] ? $this->getBoardTypes() : $boards);
    }

    /**
     * The board types of a project's Blueprints hub, each with its boxes, statuses, "relates
     * to" labels and text fields, translated for the caller. Types are named by slug ("swot");
     * the types the hub hides, and ideas, docs, goals, logic models and whiteboards, are not
     * offered. Empty when the project has Blueprints switched off. A caller without view rights
     * is refused by the API's permission check; an in-process caller gets an empty list.
     *
     * @param  int  $projectId  Project id
     * @return list<array{type: string, name: string, description: string, boxes: array<string, string>, statuses: array<string, string>, relates: array<string, string>, fields: array<string, string>}>
     *
     * @api
     */
    #[RequiresPermission(BlueprintsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getBlueprintTypes(int $projectId): array
    {
        if (! $this->blueprintsReadableIn($projectId)) {
            return [];
        }

        return array_values(array_map($this->describeType(...), $this->assistantTypes()));
    }

    /**
     * A project's Blueprints boards, of every type or of one type, ordered by type and title.
     * Empty when the project has none or has Blueprints switched off. A caller without view
     * rights is refused by the API's permission check; an in-process caller gets an empty list.
     *
     * @param  int  $projectId  Project id
     * @param  string  $type  A type slug from getBlueprintTypes() ("swot"), or '' for every type
     * @return list<array{id: int, type: string, typeName: string, title: string, description: string, items: int, created: string, author: string}>
     *
     * @throws ValidationException When $type is not one of the hub's types.
     *
     * @api
     */
    #[RequiresPermission(BlueprintsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getBlueprints(int $projectId, string $type = ''): array
    {
        $types = $this->assistantTypes();
        $type = strtolower(trim($type));
        if ($type !== '' && ! isset($types[$type])) {
            throw $this->unknownType($type, $types);
        }

        if (! $this->blueprintsReadableIn($projectId)) {
            return [];
        }

        // One query for every asked type; boards come back in title order and are grouped by
        // type here, in the hub's type order.
        $asked = $type === '' ? $types : [$type => $types[$type]];
        $byType = [];
        foreach ($this->blueprintsRepo->getAllCanvasOfTypes($projectId, array_values(array_map(fn ($template) => $template->getDatabaseType(), $asked))) as $board) {
            $byType[(string) ($board['type'] ?? '')][] = $board;
        }

        $boards = [];
        foreach ($asked as $slug => $template) {
            $typeName = $this->language->__('label.'.$template->getDatabaseType());
            foreach ($byType[$template->getDatabaseType()] ?? [] as $board) {
                $boards[] = [
                    'id' => (int) $board['id'],
                    'type' => $slug,
                    'typeName' => $typeName,
                    'title' => (string) ($board['title'] ?? ''),
                    'description' => (string) ($board['description'] ?? ''),
                    'items' => (int) ($board['boxItems'] ?? 0),
                    'created' => (string) ($board['created'] ?? ''),
                    'author' => trim(($board['authorFirstname'] ?? '').' '.($board['authorLastname'] ?? '')),
                ];
            }
        }

        return $boards;
    }

    /**
     * One Blueprints board with its type and items. False when the board doesn't exist, isn't
     * one of the hub's types, or sits in a project the caller can't view or that has Blueprints
     * switched off: all four read the same, so a board id says nothing about other projects.
     * That is why it checks with can() and returns false instead of throwing from authorize().
     *
     * Items keep their stored values: `description` is the item's title, `box`, `status` and
     * `relates` are keys of the type, and the type's text fields (`fields`) name the columns
     * that hold the rest. Dates are UTC.
     *
     * @param  int  $boardId  Board id
     * @return array{board: array{id: int, title: string, projectId: int, created: string, author: string}, type: array<string, mixed>, items: list<array<string, mixed>>}|false
     *
     * @api
     */
    #[RequiresPermission(BlueprintsPermissions::VIEW, entityScoped: true)]
    public function getBlueprint(int $boardId): array|false
    {
        $template = $this->assistantBoardType($boardId);
        $projectId = $template !== null ? $this->blueprintsRepo->getCanvasProjectId($boardId, $template->getDatabaseType()) : null;
        if ($template === null || $projectId === null || ! $this->blueprintsReadableIn($projectId)) {
            return false;
        }

        $board = ($this->getBoard($boardId, $template->getDatabaseType()) ?: [])[0] ?? null;
        if (! is_array($board)) {
            return false;
        }

        $items = [];
        foreach ($this->getBoardItems($boardId, $template->getDatabaseType(), $template->getCommentModule()) as $item) {
            $items[] = [
                'id' => (int) $item['id'],
                'box' => (string) ($item['box'] ?? ''),
                'description' => (string) ($item['description'] ?? ''),
                'status' => (string) ($item['status'] ?? ''),
                'relates' => (string) ($item['relates'] ?? ''),
                'conclusion' => (string) ($item['conclusion'] ?? ''),
                'data' => (string) ($item['data'] ?? ''),
                'assumptions' => (string) ($item['assumptions'] ?? ''),
                'author' => trim(($item['authorFirstname'] ?? '').' '.($item['authorLastname'] ?? '')),
                'created' => (string) ($item['created'] ?? ''),
                'modified' => (string) ($item['modified'] ?? ''),
                'comments' => (int) ($item['commentCount'] ?? 0),
            ];
        }

        return [
            'board' => [
                'id' => (int) $board['id'],
                'title' => (string) ($board['title'] ?? ''),
                'projectId' => $projectId,
                'created' => (string) ($board['created'] ?? ''),
                'author' => trim(($board['authorFirstname'] ?? '').' '.($board['authorLastname'] ?? '')),
            ],
            'type' => $this->describeType($template),
            'items' => $items,
        ];
    }

    /**
     * Creates an empty Blueprints board of one of the hub's types. The signed-in person is its
     * author.
     *
     * @param  int  $projectId  Project id
     * @param  string  $type  A type slug from getBlueprintTypes() ("swot")
     * @param  string  $title  Board title, unique for this type in the project
     * @param  string  $description  Optional board description
     * @return int The new board's id.
     *
     * @throws ValidationException When the project doesn't exist, or the type, title or project's Blueprints switch doesn't allow it.
     * @throws AuthorizationException When the caller may not create Blueprints in the project.
     *
     * @api
     */
    #[RequiresPermission(BlueprintsPermissions::CREATE, projectIdParam: 'projectId')]
    public function createBlueprint(int $projectId, string $type, string $title, string $description = ''): int
    {
        $types = $this->assistantTypes();
        $slug = strtolower(trim($type));
        if (! isset($types[$slug])) {
            throw $this->unknownType($slug, $types);
        }

        $this->authorize(BlueprintsPermissions::CREATE, $projectId);

        // Admins pass the check for any id, so make sure the project exists: no orphan boards.
        if (app()->make(ProjectRepository::class)->getProject($projectId) === false) {
            throw $this->invalid('projectId', 'There is no project with that ID.');
        }

        $this->requireBlueprintsOn($projectId);

        $title = trim($title);
        if ($title === '') {
            throw $this->invalid('title', 'A board needs a title.');
        }
        if (mb_strlen($title) > 255) {
            throw $this->invalid('title', 'A board title can be at most 255 characters.');
        }

        $dbType = $types[$slug]->getDatabaseType();

        // The title check and the insert run under one lock per project and type, so two calls at
        // once can't both find the title free and create two boards with it.
        return $this->blueprintsRepo->withBoardCreateLock($projectId, $dbType, function () use ($projectId, $title, $description, $dbType): int {
            if ($this->blueprintsRepo->existCanvas($projectId, $title, $dbType)) {
                throw $this->invalid('title', "There is already a {$this->language->__('label.'.$dbType)} board called {$title} in this project.");
            }

            $id = $this->createBoard([
                'title' => $title,
                'description' => trim($description),
                'author' => (int) session('userdata.id'),
                'projectId' => $projectId,
            ], $dbType);

            if ($id === false || (int) $id <= 0) {
                throw $this->invalid('title', 'The board could not be saved.');
            }

            return (int) $id;
        });
    }

    /**
     * Adds items to a Blueprints board, all or none. Each item needs a box of the board's type and
     * a title (`description`, one line); `status` and `relates` take keys of the type (the type's
     * first one when left out, as in the app), and the type's text fields hold longer text, as
     * plain text or HTML. The signed-in person is the author.
     *
     * @param  int  $boardId  Board id
     * @param  array<mixed>  $items  A list of items, each an object with box, description, and optional status, relates and
     *                               text fields. Checked here: callers (JSON-RPC, assistants) can send anything.
     * @return list<int> The new items' ids, in the order given.
     *
     * @throws NotFoundException When the board doesn't exist, isn't a hub board, or the caller can't view it.
     * @throws ValidationException When an item doesn't fit the board's type; nothing is added then.
     * @throws AuthorizationException When the caller may view but not add to the board.
     *
     * @api
     */
    #[RequiresPermission(BlueprintsPermissions::CREATE, entityScoped: true)]
    public function addBlueprintItems(int $boardId, array $items): array
    {
        [$template, $projectId] = $this->writableBoard($boardId, BlueprintsPermissions::CREATE);

        if ($items === [] || ! array_is_list($items)) {
            throw $this->invalid('items', 'Send a list of items, each with a box and its text.');
        }
        if (count($items) > self::MAX_ITEMS_PER_CALL) {
            throw $this->invalid('items', 'Send at most '.self::MAX_ITEMS_PER_CALL.' items at once.');
        }

        $type = $this->describeType($template);
        $rows = [];
        foreach ($items as $i => $item) {
            $label = 'Item '.($i + 1);
            if (! is_array($item)) {
                throw $this->invalid('items', "{$label} is not an item.");
            }
            // A field sent as null counts as left out, so it gets the type's default.
            $item = array_filter($item, static fn ($value): bool => $value !== null);
            if (! isset($item['box']) || (is_string($item['box']) && trim($item['box']) === '')) {
                throw $this->invalid('items', "{$label} needs a box. Boxes: ".implode(', ', array_keys($type['boxes'])).'.');
            }

            $rows[] = $this->itemValues($type, $item + [
                'status' => array_key_first($type['statuses']) ?? '',
                'relates' => array_key_first($type['relates']) ?? '',
            ], $label, true) + [
                'canvasId' => $boardId,
                'author' => (int) session('userdata.id'),
            ];
        }

        // One transaction: a database error saves none of them, so a retry can't duplicate any.
        $ids = $this->blueprintsRepo->addCanvasItems($rows);
        foreach ($ids as $id) {
            CanvasItemCreated::dispatch(canvasItemId: $id, type: $template->getDatabaseType(), projectId: $projectId);
        }

        return $ids;
    }

    /**
     * Changes a Blueprints item: its title (`description`), box (moves it), status, relates or the
     * type's text fields. Only what's sent changes; a field sent as null is left as it is.
     *
     * @param  int  $itemId  Item id
     * @param  array<string, mixed>  $changes  description, box, status, relates, or a text field of the type
     * @return bool Always true: a change that can't be made throws.
     *
     * @throws NotFoundException When the item doesn't exist, isn't on a hub board, or the caller can't view it.
     * @throws ValidationException When a change doesn't fit the board's type.
     * @throws AuthorizationException When the caller may view but not edit it.
     *
     * @api
     */
    #[RequiresPermission(BlueprintsPermissions::EDIT, entityScoped: true)]
    public function editBlueprintItem(int $itemId, array $changes): bool
    {
        [$template] = $this->writableBoard($this->itemBoardId($itemId), BlueprintsPermissions::EDIT, 'item');

        $changes = array_filter($changes, static fn ($value): bool => $value !== null);
        if ($changes === []) {
            throw $this->invalid('changes', 'Nothing to change.');
        }

        $values = $this->itemValues($this->describeType($template), $changes, 'The change', false);

        // The item exists (checked above), so a change that matches what's stored is still a
        // success. `modified` is set like the item dialog's save, so the board shows as updated.
        $this->blueprintsRepo->patchCanvasItem($itemId, $values);
        $this->blueprintsRepo->touchCanvasItem($itemId);
        CanvasItemUpdated::dispatch(canvasItemId: $itemId, changedFields: array_keys($values));

        return true;
    }

    /**
     * Deletes one Blueprints item for good. Boards are never deleted this way.
     *
     * @param  int  $itemId  Item id
     * @return string The deleted item's title.
     *
     * @throws NotFoundException When the item doesn't exist, isn't on a hub board, or the caller can't view it.
     * @throws AuthorizationException When the caller may view but not delete it.
     *
     * @api
     */
    #[RequiresPermission(BlueprintsPermissions::DELETE, entityScoped: true)]
    public function deleteBlueprintItem(int $itemId): string
    {
        [$template] = $this->writableBoard($this->itemBoardId($itemId), BlueprintsPermissions::DELETE, 'item');

        $item = $this->blueprintsRepo->getCanvasItemText($itemId);
        $this->deleteCanvasItem($itemId, $template->getDatabaseType());

        return (string) $item;
    }

    /**
     * The board's template and project, when the board is a hub board in a project where the
     * caller can view Blueprints and they're switched on, and the caller has $permission there.
     *
     * @return array{0: CanvasTemplate, 1: int}
     *
     * @throws NotFoundException When the board isn't one the caller can see (all cases read the same).
     * @throws AuthorizationException When the caller can see it but lacks $permission.
     */
    private function writableBoard(?int $boardId, string $permission, string $what = 'board'): array
    {
        $template = $boardId !== null ? $this->assistantBoardType($boardId) : null;
        $projectId = $template !== null ? $this->blueprintsRepo->getCanvasProjectId($boardId, $template->getDatabaseType()) : null;

        if ($template === null || $projectId === null || ! $this->blueprintsReadableIn($projectId)) {
            throw new NotFoundException(ucfirst($what).' not found, or you can\'t view it.');
        }
        $this->authorize($permission, $projectId);

        return [$template, $projectId];
    }

    /**
     * The board an item is on, or null when there's no such item.
     */
    private function itemBoardId(int $itemId): ?int
    {
        return $itemId > 0 ? $this->blueprintsRepo->getCanvasItemBoardId($itemId) : null;
    }

    /**
     * Checks an item's values against its type and returns the columns to store. Keys are the
     * type's own (as getBlueprintTypes() lists them); text fields keep line breaks and lists.
     *
     * @param  array<string, mixed>  $type  describeType() of the board's type
     * @param  array<string, mixed>  $values  Sent values
     * @param  string  $label  How errors name the item ("Item 2")
     * @param  bool  $new  A new item needs a title
     * @return array<string, string>
     *
     * @throws ValidationException When a key, box, status or relates value isn't the type's, or the title is empty.
     */
    private function itemValues(array $type, array $values, string $label, bool $new): array
    {
        $choices = ['box' => $type['boxes'], 'status' => $type['statuses'], 'relates' => $type['relates']];
        $allowed = ['description', ...array_keys($choices), ...array_keys($type['fields'])];

        $unknown = array_diff(array_map(strval(...), array_keys($values)), $allowed);
        if ($unknown !== []) {
            throw $this->invalid($new ? 'items' : 'changes', "{$label} has fields this type doesn't have: ".implode(', ', $unknown).'. Fields: '.implode(', ', $allowed).'.');
        }

        $row = [];
        foreach ($values as $key => $value) {
            if (! is_scalar($value) && $value !== null) {
                throw $this->invalid($new ? 'items' : 'changes', "{$label}: {$key} must be text.");
            }
            $value = trim((string) $value);

            if (isset($choices[$key])) {
                // A type without statuses or relates stores none.
                if ($choices[$key] === [] && $value === '') {
                    $row[$key] = '';

                    continue;
                }
                if (! isset($choices[$key][$value])) {
                    $valid = $choices[$key] === [] ? 'none' : implode(', ', array_keys($choices[$key]));
                    throw $this->invalid($new ? 'items' : 'changes', "{$label}: {$key} {$value} isn't one of this type's. Use: {$valid}.");
                }
                $row[$key] = $value;
            } elseif ($key === 'description') {
                // The item's title: one line, as the dialog's input holds it.
                $row[$key] = trim((string) preg_replace('/\s+/u', ' ', $value));
            } else {
                $row[$key] = (string) Str::textToHtml($value);
            }
        }

        if (($new || array_key_exists('description', $row)) && ($row['description'] ?? '') === '') {
            throw $this->invalid($new ? 'items' : 'changes', "{$label} needs a title (description).");
        }

        return $row;
    }

    /**
     * Refuses a write where the project has Blueprints switched off.
     *
     * @throws ValidationException
     */
    private function requireBlueprintsOn(int $projectId): void
    {
        if (! $this->projectModules->isEnabled('blueprints', $projectId)) {
            throw $this->invalid('projectId', 'Blueprints are switched off in this project.');
        }
    }

    /**
     * A ValidationException for one field with one message.
     */
    private function invalid(string $field, string $message): ValidationException
    {
        return new ValidationException([$field => [$message]], $message);
    }

    /**
     * The hub's board types keyed by slug: those {@see getBoardMetadata()} doesn't hide and that
     * have a template.
     *
     * @return array<string, CanvasTemplate>
     */
    private function assistantTypes(): array
    {
        $types = [];
        foreach ($this->getBoardMetadata() as $dbType => $meta) {
            if (($meta['visible'] ?? '1') === '0') {
                continue;
            }

            $template = $this->templateRegistry->getByDatabaseType($dbType);
            if ($template !== null) {
                $types[$template->slug] = $template;
            }
        }

        return $types;
    }

    /**
     * A board's template when the board is one of the hub's types; null otherwise (including a
     * board that doesn't exist). Reads only the board's type, never its content.
     */
    private function assistantBoardType(int $boardId): ?CanvasTemplate
    {
        $dbType = $boardId > 0 ? $this->blueprintsRepo->getCanvasType($boardId) : null;
        foreach ($this->assistantTypes() as $template) {
            if ($template->getDatabaseType() === $dbType) {
                return $template;
            }
        }

        return null;
    }

    /**
     * Whether the caller may view Blueprints in a project and the module is on there. MCP tools
     * call services in-process, past the route gate, so the switch is checked here.
     */
    private function blueprintsReadableIn(int $projectId): bool
    {
        return $projectId > 0
            && $this->can(BlueprintsPermissions::VIEW, $projectId)
            && $this->projectModules->isEnabled('blueprints', $projectId);
    }

    /**
     * A type as the API describes it: slug, name, description and its translated keys.
     *
     * @return array{type: string, name: string, description: string, boxes: array<string, string>, statuses: array<string, string>, relates: array<string, string>, fields: array<string, string>}
     */
    private function describeType(CanvasTemplate $template): array
    {
        $titles = static fn (array $labels): array => array_map(
            static fn (array $label): string => (string) ($label['title'] ?? ''),
            array_filter($labels, static fn (array $label): bool => (bool) ($label['active'] ?? true)),
        );

        // A type may only translate its field titles per box (Project Value has
        // label.valueCanvas.data.problem but no label.valueCanvas.data); the type-wide title then
        // falls back to the field's generic name (label.data, "Data").
        $fields = [];
        foreach ($template->dataLabels as $label) {
            if (($label['active'] ?? false) && isset($label['field'])) {
                $field = (string) $label['field'];
                $fields[$field] = $this->language->__((string) ($label['title'] ?? ''), $this->language->__('label.'.$field));
            }
        }

        return [
            'type' => $template->slug,
            'name' => $this->language->__('label.'.$template->getDatabaseType()),
            'description' => $this->language->__('description.'.$template->getDatabaseType()),
            'boxes' => $titles($this->getTranslatedBoxes($template)),
            'statuses' => $titles($this->getTranslatedStatusLabels($template)),
            'relates' => $titles($this->getTranslatedRelatesLabels($template)),
            'fields' => $fields,
        ];
    }

    /**
     * The error for a type slug the hub doesn't have.
     *
     * @param  array<string, CanvasTemplate>  $types  The hub's types
     */
    private function unknownType(string $type, array $types): ValidationException
    {
        $message = "There is no Blueprints type '{$type}'. Types: ".implode(', ', array_keys($types)).'.';

        return new ValidationException(['type' => [$message]], $message);
    }

    /**
     * Translate the box labels from a CanvasTemplate.
     *
     * Returns the boxes array with title values run through the language service.
     *
     * @param  CanvasTemplate  $template  Canvas template
     * @return array<string, array<string, mixed>> Translated box definitions
     */
    public function getTranslatedBoxes(CanvasTemplate $template): array
    {
        $boxes = $template->boxes;
        foreach ($boxes as $key => $data) {
            if (isset($data['title'])) {
                $boxes[$key]['title'] = $this->language->__($data['title']);
            }
        }

        return $boxes;
    }

    /**
     * Translate the status labels from a CanvasTemplate.
     *
     * @param  CanvasTemplate  $template  Canvas template
     * @return array<string, array<string, mixed>> Translated status labels
     */
    public function getTranslatedStatusLabels(CanvasTemplate $template): array
    {
        $statusLabels = $template->statusLabels;
        foreach ($statusLabels as $key => $data) {
            if (isset($data['title'])) {
                $statusLabels[$key]['title'] = $this->language->__($data['title']);
            }
        }

        return $statusLabels;
    }

    /**
     * Translate the relates labels from a CanvasTemplate.
     *
     * @param  CanvasTemplate  $template  Canvas template
     * @return array<string, array<string, mixed>> Translated relates labels
     */
    public function getTranslatedRelatesLabels(CanvasTemplate $template): array
    {
        $relatesLabels = $template->relatesLabels;
        foreach ($relatesLabels as $key => $data) {
            if (isset($data['title'])) {
                $relatesLabels[$key]['title'] = $this->language->__($data['title']);
            }
        }

        return $relatesLabels;
    }

    /**
     * Translate the data labels from a CanvasTemplate.
     *
     * With a box, a label can be worded per box: "{title}.{box}" (for example
     * label.valueCanvas.assumptions.problem) is used when the language has it, and
     * "{title}" otherwise.
     *
     * @param  CanvasTemplate  $template  Canvas template
     * @param  string  $box  Box of the item the labels are shown for ('' for none)
     * @return array<int, array<string, mixed>> Translated data labels
     */
    public function getTranslatedDataLabels(CanvasTemplate $template, string $box = ''): array
    {
        $dataLabels = $template->dataLabels;
        foreach ($dataLabels as $key => $data) {
            if (! isset($data['title'])) {
                continue;
            }

            $translatedTitle = $this->language->__($data['title']);
            if ($box !== '') {
                $translatedTitle = $this->language->__($data['title'].'.'.$box, $translatedTitle);
            }

            $dataLabels[$key]['title'] = $translatedTitle;
        }

        return $dataLabels;
    }

    /**
     * Translate the disclaimer string from a CanvasTemplate.
     *
     * @param  CanvasTemplate  $template  Canvas template
     * @return string Translated disclaimer, or empty string if none
     */
    public function getTranslatedDisclaimer(CanvasTemplate $template): string
    {
        if (empty($template->disclaimer)) {
            return '';
        }

        return $this->language->__($template->disclaimer);
    }

    /**
     * Returns the metadata map for every selectable blueprint board (canvas) type.
     *
     * Each entry holds the routing module, the translatable name/description labels,
     * an icon class and the (empty) placeholders used when no board of that type exists yet.
     *
     * @return array<string, array<string, string>> Board type keyed metadata map.
     */
    public function getBoardMetadata(): array
    {
        return [
            'logicmodelcanvas' => ['module' => 'logicmodelcanvas',  'name' => 'label.logicmodelcanvas', 'description' => 'description.logicmodelcanvas', 'icon' => 'fa-solid fa-diagram-project', 'numberOfBoards' => '', 'lastTitle' => '', 'lastCanvasId' => '', 'lastUpdate' => ''],
            'retroscanvas' => ['module' => 'blueprints/retros',     'name' => 'label.retroscanvas', 'description' => 'description.retroscanvas', 'icon' => 'fa-solid fa-hand-spock', 'numberOfBoards' => '', 'lastTitle' => '', 'lastCanvasId' => '', 'lastUpdate' => ''],
            'valuecanvas' => ['module' => 'blueprints/value',       'name' => 'label.valuecanvas',  'description' => 'description.valuecanvas', 'icon' => 'fa-solid fa-ranking-star',  'numberOfBoards' => '', 'lastTitle' => '', 'lastCanvasId' => '', 'lastUpdate' => ''],
            'swotcanvas' => ['module' => 'blueprints/swot',     'name' => 'label.swotcanvas', 'description' => 'description.swotcanvas', 'icon' => 'fa-solid fa-dumbbell',  'numberOfBoards' => '', 'lastTitle' => '', 'lastCanvasId' => '', 'lastUpdate' => ''],
            'obmcanvas' => ['module' => 'blueprints/obm',     'name' => 'label.obmcanvas',       'description' => 'description.obmcanvas', 'icon' => 'fa-solid fa-object-group', 'numberOfBoards' => '', 'lastTitle' => '', 'lastCanvasId' => '', 'lastUpdate' => ''],
            'leancanvas' => ['module' => 'blueprints/lean',     'name' => 'label.leancanvas',       'description' => 'description.leancanvas', 'icon' => 'fa-solid fa-person-circle-question', 'numberOfBoards' => '', 'lastTitle' => '', 'lastCanvasId' => '', 'lastUpdate' => ''],
            'minempathycanvas' => ['module' => 'blueprints/minempathy',       'name' => 'label.minempathycanvas',  'description' => 'description.minempathycanvas', 'icon' => 'fa-solid fa-heart-circle-check',  'numberOfBoards' => '', 'lastTitle' => '', 'lastCanvasId' => '', 'lastUpdate' => ''],
            'sbcanvas' => ['module' => 'blueprints/sb',       'name' => 'label.sbcanvas',  'description' => 'description.sbcanvas',           'icon' => 'fa-solid fa-briefcase',  'numberOfBoards' => '', 'lastTitle' => '', 'lastCanvasId' => '', 'lastUpdate' => ''],
            'riskscanvas' => ['module' => 'blueprints/risks',    'name' => 'label.riskscanvas',  'description' => 'description.riskscanvas',        'icon' => 'fa-solid fa-triangle-exclamation',  'numberOfBoards' => '', 'lastTitle' => '', 'lastCanvasId' => '', 'lastUpdate' => ''],
            'eacanvas' => ['module' => 'blueprints/ea',       'name' => 'label.eacanvas', 'description' => 'description.eacanvas', 'icon' => 'fa-solid fa-seedling',  'numberOfBoards' => '', 'lastTitle' => '', 'lastCanvasId' => '', 'lastUpdate' => ''],
            'lbmcanvas' => ['visible' => '0', 'module' => 'blueprints/lbm',      'name' => 'label.lbmcanvas', 'description' => 'description.lbmcanvas', 'icon' => 'fa-solid fa-building',  'numberOfBoards' => '', 'lastTitle' => '', 'lastCanvasId' => '', 'lastUpdate' => ''],
            'dbmcanvas' => ['visible' => '0', 'module' => 'blueprints/dbm',      'name' => 'label.dbmcanvas', 'description' => 'description.dbmcanvas', 'icon' => 'fa-solid fa-city',  'numberOfBoards' => '', 'lastTitle' => '', 'lastCanvasId' => '', 'lastUpdate' => ''],
            'sqcanvas' => ['visible' => '0', 'module' => 'blueprints/sq',       'name' => 'label.sqcanvas', 'description' => 'description.sqcanvas', 'icon' => 'fa fa-chess',  'numberOfBoards' => '', 'lastTitle' => '', 'lastCanvasId' => '', 'lastUpdate' => ''],
            'insightscanvas' => ['module' => 'blueprints/insights', 'name' => 'label.insightscanvas', 'description' => 'description.insightscanvas',      'icon' => 'fa-solid fa-arrows-down-to-people',  'numberOfBoards' => '', 'lastTitle' => '', 'lastCanvasId' => '', 'lastUpdate' => ''],
            'cpcanvas' => ['visible' => '0', 'module' => 'blueprints/cp',       'name' => 'label.cpcanvas', 'description' => 'description.cpcanvas', 'icon' => 'fa-solid fa-list-check',  'numberOfBoards' => '', 'lastTitle' => '', 'lastCanvasId' => '', 'lastUpdate' => ''],
            'smcanvas' => ['visible' => '0', 'module' => 'blueprints/sm',       'name' => 'label.smcanvas', 'description' => 'description.smcanvas', 'icon' => 'fa-solid fa-comments-dollar',  'numberOfBoards' => '', 'lastTitle' => '', 'lastCanvasId' => '', 'lastUpdate' => ''],
            'emcanvas' => ['visible' => '0', 'module' => 'blueprints/em',       'name' => 'label.emcanvas', 'description' => 'description.emcanvas', 'icon' => 'fa-solid fa-hand-holding-heart',  'numberOfBoards' => '', 'lastTitle' => '', 'lastCanvasId' => '', 'lastUpdate' => ''],
        ];
    }

    /**
     * Returns the ordered list of blueprint board (canvas) types used to query progress and recent activity.
     *
     * @return array<int, string> List of board type keys.
     */
    public function getBoardTypes(): array
    {
        return [
            'emcanvas', 'smcanvas', 'cpcanvas', 'insightscanvas',
            'sqcanvas', 'dbmcanvas', 'lbmcanvas', 'eacanvas', 'riskscanvas', 'sbcanvas',
            'swotcanvas', 'obmcanvas', 'valuecanvas', 'leancanvas', 'minempathycanvas', 'retroscanvas',
        ];
        // Note: logicmodelcanvas is intentionally absent. It is its own domain (no
        // Blueprints YAML template), so it can't go through the template-based
        // progress/recent computation here — it would hit undefined box keys
        // (e.g. "lm_inputs"). It still appears in the hub via getBoardMetadata().
    }

    /**
     * Merges the recently updated canvas boards into the board metadata map.
     *
     * For the first occurrence of a board type the metadata entry is seeded with the
     * latest board's count, title, modified date and id, and that type is removed from the
     * remaining "other" board list. Subsequent occurrences only increment the count.
     *
     * @param  array<int, array<string, mixed>>  $recentlyUpdatedCanvas  Canvas rows ordered by last updated item.
     * @param  array<string, array<string, string>>  $boardMetadata  Board type keyed metadata map (passed by reference so the consumed types are removed).
     * @return array<string, array<string, mixed>> The recently used board metadata keyed by board type.
     */
    public function buildRecentProgressCanvas(array $recentlyUpdatedCanvas, array &$boardMetadata): array
    {
        $recentProgressCanvas = [];

        foreach ($recentlyUpdatedCanvas as $canvas) {
            if (! isset($recentProgressCanvas[$canvas['type']])) {
                $recentProgressCanvas[$canvas['type']] = $boardMetadata[$canvas['type']];
                $recentProgressCanvas[$canvas['type']]['count'] = 1;
                $recentProgressCanvas[$canvas['type']]['lastTitle'] = $canvas['title'];
                $recentProgressCanvas[$canvas['type']]['lastUpdate'] = $canvas['modified'];
                $recentProgressCanvas[$canvas['type']]['lastCanvasId'] = $canvas['id'];
                unset($boardMetadata[$canvas['type']]);
            } else {
                $recentProgressCanvas[$canvas['type']]['count']++;
            }
        }

        return $recentProgressCanvas;
    }

    /**
     * Builds the blueprints boards overview for a project.
     *
     * Loads the recently updated boards and board progress for the project, merges the recent
     * activity into the board metadata and returns a ready-to-render structure for the boards page.
     *
     * @param  int  $projectId  Active project identifier.
     * @return array{recentProgressCanvas: array<string, array<string, mixed>>, otherBoards: array<string, array<string, string>>, recentlyUpdatedCanvas: array<int, array<string, mixed>>, canvasProgress: array<string, float|string>} Render-ready overview data.
     *
     * @throws BindingResolutionException
     */
    public function getBoardsOverview(int $projectId): array
    {
        $boardMetadata = $this->getBoardMetadata();
        $boards = $this->getBoardTypes();

        $recentlyUpdatedCanvas = $this->getLastUpdatedCanvas($projectId, $boards);

        $recentProgressCanvas = $this->buildRecentProgressCanvas($recentlyUpdatedCanvas, $boardMetadata);

        $canvasProgress = $this->getBoardProgress((string) $projectId, $boards);

        return [
            'recentProgressCanvas' => $recentProgressCanvas,
            'otherBoards' => $boardMetadata,
            'recentlyUpdatedCanvas' => $recentlyUpdatedCanvas,
            'canvasProgress' => $canvasProgress,
        ];
    }
}
