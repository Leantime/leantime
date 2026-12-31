<?php

namespace Leantime\Domain\Setting\Services;

use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Auth\IdleTimeout;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Domains\BaseService;
use Leantime\Core\Exceptions\NotFoundException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Files\Contracts\FileManagerInterface;
use Leantime\Domain\Clients\Repositories\Clients as ClientRepository;
use Leantime\Domain\Ideas\Repositories\Ideas as IdeaRepository;
use Leantime\Domain\Notifications\Models\EmailFrequency;
use Leantime\Domain\Notifications\Models\Notification;
use Leantime\Domain\Notifications\Services\PushRelay;
use Leantime\Domain\Projects\Repositories\Projects as ProjectRepository;
use Leantime\Domain\Reports\Services\Reports as ReportService;
use Leantime\Domain\Setting\Permissions\SettingPermissions;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Tickets\Events\StatusLabelsUpdated;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * @api
 */
class Setting extends BaseService
{
    /** Whether the text editor suggests emojis when people type ":". On unless stored as '0'. */
    public const SETTING_EMOJI_SUGGESTIONS = 'companysettings.editor.emojiSuggestions';

    /** Whether the help guide shows (Help\Services\HelpGuide). On unless stored as '0'. */
    public const SETTING_HELP_GUIDE = 'companysettings.helpGuide';

    /** The client a new project goes under when none is chosen (Company settings). Not set: no client. */
    public const SETTING_DEFAULT_CLIENT = 'companysettings.defaultClientId';

    /**
     * Temporary switch while the settings pages move to the new layout. Off unless stored as '1'. Company
     * settings shows it once the first page uses it. Read it through usesNewSettingsLayout(); it goes
     * away once every settings page has moved.
     */
    public const SETTING_NEW_SETTINGS_LAYOUT = 'companysettings.ui.newSettingsLayout';

    private readonly FileManagerInterface $fileManager;

    private readonly TicketRepository $ticketsRepo;

    private readonly IdeaRepository $ideaRepo;

    public function __construct(
        public SettingRepository $settingsRepo,
        FileManagerInterface $fileManager,
        TicketRepository $ticketsRepo,
        IdeaRepository $ideaRepo,
        private readonly ProjectRepository $projectRepo,
        private readonly ClientRepository $clientRepo,
    ) {
        $this->fileManager = $fileManager;
        $this->ticketsRepo = $ticketsRepo;
        $this->ideaRepo = $ideaRepo;
    }

    /**
     * @throws BindingResolutionException
     *
     * @internal Not @api: invoked only by Setting\Controllers\Logo, which authorizes
     *           the upload (admin+). The company logo is a global setting, so this
     *           must not be callable over JSON-RPC by any authenticated user.
     */
    public function setLogo($file): bool
    {
        try {
            $uploadedFile = $file['file'];

            // Create a UploadedFile instance
            $symfonyFile = new UploadedFile(
                $uploadedFile['tmp_name'],
                $uploadedFile['name'],
                $uploadedFile['type'],
                $uploadedFile['error'],
                true
            );

            $logo = $this->fileManager->upload($symfonyFile, 'public');

            if ($logo['newPath'] !== false) {

                // Save the setting
                $this->settingsRepo->saveSetting('companysettings.logoPath', $logo['newPath']);

                $logoPath = $this->fileManager->getFileUrl($logo['newPath'], 'public', (60 * 24));
                // Update the session
                session(['companysettings.logoPath' => $logoPath]);

                return true;
            }

            return false;
        } catch (\Exception $e) {
            Log::error($e);

            return false;
        }
    }

    /**
     * @internal Internal-only; resets the company logo. Reached only via the company-settings
     *           page (gated company.settings.view/edit) — not on the JSON-RPC surface.
     */
    public function resetLogo(): void
    {

        $this->settingsRepo->deleteSetting('companysettings.logoPath');
        session()->forget('companysettings.logoPath');
        session(['companysettings.logoPath' => '']);
    }

    /**
     * @internal Foundational key/value primitive — writes ANY setting (company.*, usersettings.*,
     *           projectsettings.*, licenses, …). Internal-only; deliberately excluded from the
     *           JSON-RPC surface (RPC write-any-setting would be a privilege-escalation hole).
     *           Callers that touch sensitive keys gate at their own boundary.
     */
    public function saveSetting($key, $value): bool
    {
        return $this->settingsRepo->saveSetting($key, $value);
    }

    /**
     * @return false|mixed
     *
     * @internal Foundational key/value primitive — reads ANY setting. Internal-only;
     *           deliberately excluded from the JSON-RPC surface (RPC read-any-setting could
     *           leak license keys / OIDC/LDAP config secrets stored as settings).
     */
    public function getSetting($key, $default = false): mixed
    {
        return $this->settingsRepo->getSetting($key, $default);
    }

    /**
     * @internal Foundational key/value primitive — deletes ANY setting. Internal-only;
     *           deliberately excluded from the JSON-RPC surface.
     */
    public function deleteSetting($key): void
    {
        $this->settingsRepo->deleteSetting($key);
    }

    /**
     * @internal Infrastructure accessor (returns the repository instance) — not an API surface.
     */
    public function getSettingsRepo(): SettingRepository
    {
        return $this->settingsRepo;
    }

    /**
     * @internal Infrastructure mutator (swaps the repository dependency) — not an API surface.
     */
    public function setSettingsRepo(SettingRepository $settingsRepo): void
    {
        $this->settingsRepo = $settingsRepo;
    }

    /**
     * The instance's anonymous company id (setting companysettings.telemetry.anonymousId),
     * created on first read. A random UUID, not sensitive: analytics clients (the mobile app)
     * scope their PostHog distinct ids with it as `{companyId}:{userId}`, matching the web.
     *
     * Once it exists it never changes: a new one is only created when the database confirms there
     * is none. When the database can't answer, nothing is created and the caller gets null, and
     * leaves out whatever needed the id (a marketplace call, telemetry).
     *
     * Intentionally no #[RequiresPermission]: any authenticated user may read it. JSON-RPC
     * still requires an authenticated caller (AuthCheck).
     *
     * @return string|null The id, or null when the database can't be read right now.
     *
     * @api
     */
    public function getCompanyId(): ?string
    {
        $companyId = $this->getSetting(SettingRepository::INSTALL_ID);
        if ($companyId) {
            return (string) $companyId;
        }

        // The cache may hold an outdated "not set", and a failed read looks the same as a missing
        // row, so only the database decides whether there is an id.
        try {
            $companyId = $this->settingsRepo->getStoredSetting(SettingRepository::INSTALL_ID);

            if ($companyId === null) {
                // Never overwrites: when another process stored an id first, that one is read back.
                $this->settingsRepo->addSettingIfAbsent(SettingRepository::INSTALL_ID, Uuid::uuid4()->toString());
                $companyId = $this->settingsRepo->getStoredSetting(SettingRepository::INSTALL_ID);
            }
        } catch (\Exception $e) {
            Log::error('Could not read the install ID: '.$e->getMessage());

            return null;
        }

        return $companyId ?: null;
    }

    public function onboardingHandler()
    {

        $completedOnboarding = $this->settingsRepo->getSetting('companysettings.completedOnboarding');
        $isFirstLogin = $this->settingsRepo->getSetting('user.'.session('userdata.id').'.firstLoginCompleted');

        if ($isFirstLogin && $completedOnboarding) {
            $isFirstLogin = false;
        }

        return self::dispatchFilter('completeOnboardingHandler', $isFirstLogin);

    }

    /**
     * Resolve the current label value for a given module/label key.
     *
     * Reads the current label name from the appropriate source label set
     * (ticket state labels or idea labels)
     * for the given project.
     *
     * @param  string  $module  The label module (ticketlabels|idealabels).
     * @param  int|string  $labelKey  The label key: a status id for ticketlabels, the stage key (idea, research, ...) for idealabels.
     * @param  int  $projectId  The project the labels belong to.
     * @return string The current label name, or an empty string when not found.
     *
     * @api
     */
    #[RequiresPermission(SettingPermissions::PROJECT_LABELS, projectIdParam: 'projectId')]
    public function getProjectLabel(string $module, int|string $labelKey, int $projectId): string
    {
        if ($module === 'ticketlabels') {
            $stateLabels = $this->ticketsRepo->getStateLabels($projectId);
            if (isset($stateLabels[$labelKey]['name'])) {
                return $stateLabels[$labelKey]['name'];
            }

            return '';
        }

        if ($module === 'idealabels') {
            // The named project's column names, not the ones of the project open in the app.
            $names = $projectId > 0 ? $this->ideaRepo->getStageNames($projectId) : [];

            return $names[$labelKey] ?? '';
        }

        return '';
    }

    /**
     * Persist a renamed project label for a given module/label key.
     *
     * Fetches the project's label set, updates the requested label, serializes the
     * result, and writes it back under the project's settings key. Also handles
     * the per-module cache/session invalidation and (for idea labels) the
     * normalization of the label array shape. The name is stored as plain text
     * (tags removed); every place that shows a label escapes it.
     *
     * @param  string  $module  The label module (ticketlabels|idealabels).
     * @param  int|string  $labelKey  The label key: a whole-number status id for ticketlabels ("2" works,
     *                                "2.5" is refused), the canvas key for idealabels.
     * @param  string  $newLabel  The new label name, 1 to 100 characters.
     * @param  int  $projectId  The project the labels belong to.
     * @return bool True when a label was renamed; false for an unknown module or idea label.
     *
     * @throws ValidationException When the name is empty or too long, or the project has no such status (or it is Archived).
     * @throws NotFoundException When the project doesn't exist.
     *
     * @api
     */
    #[RequiresPermission(SettingPermissions::PROJECT_LABELS, projectIdParam: 'projectId')]
    public function saveProjectLabel(string $module, int|string $labelKey, string $newLabel, int $projectId): bool
    {
        // MCP tools call services directly, so authorize in-body as well.
        $this->authorize(SettingPermissions::PROJECT_LABELS, $projectId);

        // Stored as plain text: every place that shows a label escapes it.
        $newLabel = trim(strip_tags($newLabel));
        if ($newLabel === '' || mb_strlen($newLabel) > 100) {
            $message = 'A label needs a name of 1 to 100 characters.';

            throw new ValidationException(['newLabel' => [$message]], $message);
        }

        if ($module === 'ticketlabels') {
            // Status ids are whole numbers: "not-a-status" must not be read as 0 (Done).
            $statusId = filter_var($labelKey, FILTER_VALIDATE_INT);
            if ($statusId === false) {
                $message = "This project has no status with ID {$labelKey}. getStatusLabels lists its statuses.";

                throw new ValidationException(['labelKey' => [$message]], $message);
            }

            if ($statusId === -1) {
                $message = 'Archived is built in and can\'t be renamed.';

                throw new ValidationException(['labelKey' => [$message]], $message);
            }

            // Admins pass the access check for any id, so make sure the project exists.
            if ($projectId <= 0 || ! $this->projectRepo->getProject($projectId)) {
                throw new NotFoundException("Project {$projectId} was not found.");
            }

            // The named project's statuses, not the ones of the project open in the app (#4217),
            // read and written under the same lock as adding a status.
            return $this->ticketsRepo->withStatusLabelsLock($projectId, function () use ($projectId, $statusId, $newLabel): bool {
                $currentStateLabels = $this->ticketsRepo->getStateLabels($projectId, fresh: true);

                if (! isset($currentStateLabels[$statusId]) || ! is_array($currentStateLabels[$statusId])) {
                    $message = "This project has no status with ID {$statusId}. getStatusLabels lists its statuses.";

                    throw new ValidationException(['labelKey' => [$message]], $message);
                }

                $currentStateLabels[$statusId]['name'] = $newLabel;

                $this->ticketsRepo->saveStateLabels($projectId, $currentStateLabels);

                // Same event as adding a status, for listeners that keep status lists.
                StatusLabelsUpdated::dispatch(projectId: $projectId);

                return true;
            });
        }

        if ($module === 'idealabels') {
            // Admins pass the access check for any id, so make sure the project exists.
            if ($projectId <= 0 || ! $this->projectRepo->getProject($projectId)) {
                throw new NotFoundException("Project {$projectId} was not found.");
            }

            // The named project's column names, not the ones of the project open in the app:
            // the other columns are saved back as that project shows them.
            $newStateLabels = $this->ideaRepo->getStageNames($projectId);

            // Only rename a label that actually exists, mirroring the ticketlabels branch
            // above. Writing an unknown key persisted junk into the project setting, which is
            // how the board ended up permanently broken (#3685).
            if (! is_string($labelKey) || ! isset($newStateLabels[$labelKey])) {
                return false;
            }

            $newStateLabels[$labelKey] = $newLabel;

            // The session keeps the open project's idea labels; read them again after a rename.
            session()->forget('projectsettings.idealabels');
            $this->settingsRepo->saveSetting(
                'projectsettings.'.$projectId.'.idealabels',
                serialize($newStateLabels)
            );

            return true;
        }

        return false;
    }

    /**
     * Build the company settings view model.
     *
     * Encapsulates the company-settings defaulting/fallback chain: colors
     * (including legacy mainColor fallback), sitename, language, message
     * frequency, the editor's emoji suggestions, default notification event
     * types, and the default notification relevance level.
     *
     * @param  string  $logoUrl  The resolved logo URL from the theme.
     * @return array{
     *     companySettings: array<string, mixed>,
     *     defaultNotificationTypes: array<int, string>,
     *     defaultRelevance: string,
     *     pushRelayEnabled: bool,
     *     pushRelayContent: string
     * }
     *
     * @api
     */
    #[RequiresPermission(SettingPermissions::COMPANY_VIEW, global: true)]
    public function getCompanySettings(string $logoUrl): array
    {
        $companySettings = [
            'logo' => $logoUrl,
            'primarycolor' => session('companysettings.primarycolor') ?? '',
            'secondarycolor' => session('companysettings.secondarycolor') ?? '',
            'name' => session('companysettings.sitename'),
            'language' => session('companysettings.language'),
            'telemetryActive' => $this->settingsRepo->getSetting('companysettings.telemetry.optOut') !== 'true',
            'telemetryAllowedByConfig' => (app('config')->allowTelemetry ?? true) === true,
            'messageFrequency' => '',
            'emojiSuggestions' => $this->settingsRepo->getSetting(self::SETTING_EMOJI_SUGGESTIONS) !== '0',
            'helpGuideAllowedByConfig' => (bool) env('LEAN_HELP_GUIDE_ENABLED', true),
            'helpGuide' => $this->settingsRepo->getSetting(self::SETTING_HELP_GUIDE) !== '0',
            'defaultClientId' => $this->getDefaultClientId(),
            'newSettingsLayout' => $this->usesNewSettingsLayout(),
            'idleTimeoutMinutes' => (int) $this->settingsRepo->getSetting(IdleTimeout::SETTING),
        ];

        $mainColor = $this->settingsRepo->getSetting('companysettings.mainColor');
        if ($mainColor !== false) {
            $companySettings['primarycolor'] = '#'.$mainColor;
            $companySettings['secondarycolor'] = '#'.$mainColor;
        }

        $primaryColor = $this->settingsRepo->getSetting('companysettings.primarycolor');
        if ($primaryColor !== false) {
            $companySettings['primarycolor'] = $primaryColor;
        }

        $secondaryColor = $this->settingsRepo->getSetting('companysettings.secondarycolor');
        if ($secondaryColor !== false) {
            $companySettings['secondarycolor'] = $secondaryColor;
        }

        $sitename = $this->settingsRepo->getSetting('companysettings.sitename');
        if ($sitename !== false) {
            $companySettings['name'] = $sitename;
        }

        $language = $this->settingsRepo->getSetting('companysettings.language');
        if ($language !== false) {
            $companySettings['language'] = $language;
        }

        $messageFrequency = $this->settingsRepo->getSetting('companysettings.messageFrequency');
        if ($messageFrequency !== false) {
            $companySettings['messageFrequency'] = EmailFrequency::seconds($messageFrequency);
        }

        // Load default notification event types
        $defaultNotificationTypes = $this->settingsRepo->getSetting('companysettings.defaultNotificationEventTypes');
        $allCategories = array_keys(Notification::NOTIFICATION_CATEGORIES);
        if ($defaultNotificationTypes) {
            $defaultNotificationTypes = json_decode($defaultNotificationTypes, true);
        }
        if (! is_array($defaultNotificationTypes)) {
            $defaultNotificationTypes = $allCategories;
        }

        // Load default notification relevance level
        $defaultRelevance = $this->settingsRepo->getSetting('companysettings.defaultNotificationRelevance');
        if (! $defaultRelevance || ! Notification::isValidRelevanceLevel($defaultRelevance)) {
            $defaultRelevance = Notification::RELEVANCE_ALL;
        }

        return [
            'companySettings' => $companySettings,
            'defaultNotificationTypes' => $defaultNotificationTypes,
            'defaultRelevance' => $defaultRelevance,
            // Mobile push: the relay switch (self-hosted only; Cloud sends directly), and what
            // phone notifications show, which applies to every push.
            'pushRelayEnabled' => $this->settingsRepo->getSetting(PushRelay::SETTING_ENABLED) === '1',
            'pushRelayContent' => self::pushContentLevel($this->settingsRepo->getSetting(PushRelay::SETTING_CONTENT)),
        ];
    }

    /**
     * Whether settings pages show the new layout (a menu card beside the open section, settings in
     * cards). The one check every settings page uses while the layout is being tried, e.g.
     * `:layout="app(\Leantime\Domain\Setting\Services\Setting::class)->usesNewSettingsLayout() ? 'menu' : null"`.
     * Off unless switched on.
     */
    public function usesNewSettingsLayout(): bool
    {
        return $this->settingsRepo->getSetting(self::SETTING_NEW_SETTINGS_LAYOUT) === '1';
    }

    /**
     * The client a new project goes under when none is chosen, as set in Company settings, or 0
     * when none is set. Projects::addProject() checks that the client still exists.
     *
     * @return int The client id, or 0 for none.
     */
    public function getDefaultClientId(): int
    {
        $stored = $this->settingsRepo->getSetting(self::SETTING_DEFAULT_CLIENT);

        return is_string($stored) && ctype_digit($stored) ? (int) $stored : 0;
    }

    /**
     * Clears the default client when it is the given client, so a deleted client isn't used for
     * new projects. Called when a client is deleted.
     *
     * @param  int  $clientId  The client that was deleted.
     */
    public function forgetDefaultClient(int $clientId): void
    {
        if ($clientId > 0 && $this->getDefaultClientId() === $clientId) {
            $this->settingsRepo->deleteSetting(self::SETTING_DEFAULT_CLIENT);
        }
    }

    /**
     * A default client id as sent by the form or a caller: 0 (or empty) for none, else the id of
     * an existing client.
     *
     * @throws ValidationException When it isn't a whole number or no client has it.
     */
    private function defaultClientIdFromInput(mixed $value): int
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return 0;
        }

        $clientId = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($clientId === false || is_bool($value) || $this->clientRepo->getClient($clientId) === false) {
            $message = 'defaultClientId must be 0 (no default client) or the ID of an existing client.';

            throw new ValidationException(['defaultClientId' => [$message]], $message);
        }

        return $clientId;
    }

    /**
     * An idle timeout as sent by the form or a caller: 0 (or empty) for off, else one of the
     * offered minutes.
     *
     * @throws ValidationException When it is anything else.
     */
    private function idleTimeoutFromInput(mixed $value): int
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return 0;
        }

        $minutes = is_bool($value) ? false : filter_var($value, FILTER_VALIDATE_INT);
        if (! in_array($minutes, IdleTimeout::OPTIONS, true)) {
            $message = 'idleTimeoutMinutes must be 0 (off) or one of: '.implode(', ', IdleTimeout::OPTIONS).'.';

            throw new ValidationException(['idleTimeoutMinutes' => [$message]], $message);
        }

        return $minutes;
    }

    /**
     * Persist company settings from a submitted form.
     *
     * Owns the post-time persistence: look & feel (color save + legacy mainColor
     * cleanup + session sync), main details (sitename/language/messageFrequency),
     * localization cache invalidation, notification event-type filtering and
     * relevance validation, session sync, telemetry opt-out orchestration, and
     * the editor's emoji suggestions switch.
     *
     * @param  array<string, mixed>  $params  The submitted form parameters.
     * @return bool True when a settings block was persisted, false when nothing changed.
     *
     * @throws ValidationException When name is sent but empty, emojiSuggestions or newSettingsLayout is sent but is not a boolean,
     *                             defaultClientId is sent but isn't 0 or the id of a client, or
     *                             idleTimeoutMinutes is sent but isn't 0 or an offered choice. Nothing is
     *                             saved then.
     * @throws \Exception When telemetry opt-out fails.
     *
     * @api
     */
    #[RequiresPermission(SettingPermissions::COMPANY_EDIT, global: true)]
    public function saveCompanySettings(array $params): bool
    {
        $saved = false;

        // The company name can't be emptied. Checked before anything is saved: the other main
        // details are saved together with it, so an empty name would drop them without a word.
        if (array_key_exists('name', $params) && trim((string) $params['name']) === '') {
            $message = 'The company name is required.';

            throw new ValidationException(['name' => [$message]], $message);
        }

        // The default client for new projects: 0 or empty means none. Checked before anything is
        // saved, so a wrong id doesn't leave the form half saved.
        $defaultClientId = array_key_exists('defaultClientId', $params) ? $this->defaultClientIdFromInput($params['defaultClientId']) : null;

        // The new settings layout switch: a boolean or nothing (a blank value is refused too). Checked before anything is saved, so a
        // wrong value can neither turn it off nor leave the form half saved.
        $newSettingsLayout = null;
        if (array_key_exists('newSettingsLayout', $params)) {
            $sent = $params['newSettingsLayout'];
            $newSettingsLayout = $sent === null || (is_string($sent) && trim($sent) === '')
                ? null
                : filter_var($sent, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($newSettingsLayout === null) {
                $message = 'newSettingsLayout must be a boolean: true, false, 1 or 0.';

                throw new ValidationException(['newSettingsLayout' => [$message]], $message);
            }
        }

        // Minutes without activity until people are signed out. Written only when sent, so a caller
        // that doesn't know the setting can't switch it off.
        $idleTimeout = array_key_exists('idleTimeoutMinutes', $params) ? $this->idleTimeoutFromInput($params['idleTimeoutMinutes']) : null;

        // Emoji suggestions in the text editor. The switch is on by default, so it is written only
        // when sent: a caller without it (API, other forms) must not switch it off. The form posts
        // a hidden '0' before the checkbox, so an unchecked box arrives as '0'. A value that is not
        // a boolean is rejected here, before any other setting is saved, so it can neither switch
        // the suggestions off nor leave the form half saved.
        if (array_key_exists('emojiSuggestions', $params)) {
            $emojiSuggestions = $params['emojiSuggestions'] === null
                ? null
                : filter_var($params['emojiSuggestions'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($emojiSuggestions === null) {
                $message = 'emojiSuggestions must be a boolean: true, false, 1 or 0.';

                throw new ValidationException(['emojiSuggestions' => [$message]], $message);
            }

            $this->settingsRepo->saveSetting(self::SETTING_EMOJI_SUGGESTIONS, $emojiSuggestions ? '1' : '0');
            $saved = true;
        }

        // The help guide, for everyone. Written only when sent, like the emoji switch.
        $helpGuide = filter_var($params['helpGuide'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if (isset($params['helpGuide']) && $helpGuide !== null) {
            $this->settingsRepo->saveSetting(self::SETTING_HELP_GUIDE, $helpGuide ? '1' : '0');
            $saved = true;
        }

        // Try the new settings layout (temporary). Written only when sent. The value was checked above,
        // before anything was saved.
        if ($newSettingsLayout !== null) {
            $this->settingsRepo->saveSetting(self::SETTING_NEW_SETTINGS_LAYOUT, $newSettingsLayout ? '1' : '0');
            $saved = true;
        }

        if ($defaultClientId !== null) {
            if ($defaultClientId === 0) {
                $this->settingsRepo->deleteSetting(self::SETTING_DEFAULT_CLIENT);
            } else {
                $this->settingsRepo->saveSetting(self::SETTING_DEFAULT_CLIENT, (string) $defaultClientId);
            }
            $saved = true;
        }

        if ($idleTimeout !== null) {
            $this->settingsRepo->saveSetting(IdleTimeout::SETTING, (string) $idleTimeout);
            $saved = true;
        }

        // Look & feel updates
        if (isset($params['primarycolor']) && $params['primarycolor'] != '') {
            $this->settingsRepo->saveSetting('companysettings.primarycolor', htmlentities(addslashes($params['primarycolor'])));
            $this->settingsRepo->saveSetting('companysettings.secondarycolor', htmlentities(addslashes($params['secondarycolor'])));

            // Check if main color is still in the system
            // if so remove. This call should be removed in a few versions.
            $mainColor = $this->settingsRepo->getSetting('companysettings.mainColor');
            if ($mainColor !== false) {
                $this->settingsRepo->deleteSetting('companysettings.mainColor');
            }

            session(['companysettings.primarycolor' => htmlentities(addslashes($params['primarycolor']))]);
            session(['companysettings.secondarycolor' => htmlentities(addslashes($params['secondarycolor']))]);

            $saved = true;
        }

        // Main Details
        if (isset($params['name']) && $params['name'] != '' && isset($params['language']) && $params['language'] != '') {
            $this->settingsRepo->saveSetting('companysettings.sitename', htmlspecialchars(addslashes($params['name'])));
            $this->settingsRepo->saveSetting('companysettings.language', htmlentities(addslashes($params['language'])));
            $this->settingsRepo->saveSetting('companysettings.messageFrequency', EmailFrequency::seconds($params['messageFrequency'] ?? 0));

            // Clear the localization cache so middleware re-fetches on next request
            session()->forget('localization.cached');

            // Save default notification event types
            $defaultEventTypes = $params['defaultNotificationEventTypes'] ?? [];
            if (! is_array($defaultEventTypes)) {
                $defaultEventTypes = [];
            }
            $validCategories = array_keys(Notification::NOTIFICATION_CATEGORIES);
            $defaultEventTypes = array_values(array_intersect($defaultEventTypes, $validCategories));
            $this->settingsRepo->saveSetting(
                'companysettings.defaultNotificationEventTypes',
                json_encode($defaultEventTypes)
            );

            // Save default notification relevance level
            $defaultRelevance = $params['defaultNotificationRelevance'] ?? Notification::RELEVANCE_ALL;
            if (! Notification::isValidRelevanceLevel($defaultRelevance)) {
                $defaultRelevance = Notification::RELEVANCE_ALL;
            }
            $this->settingsRepo->saveSetting('companysettings.defaultNotificationRelevance', $defaultRelevance);

            // Mobile push relay: opt-in, and what leaves the server. The value is read as a
            // boolean (an RPC caller may send false or '0'); an unchecked box isn't posted, so a
            // missing key means off. The content level is written only when sent, so a save
            // without it keeps the stored choice (PushRelay::contentLevel() reads full by default).
            $relayEnabled = isset($params['pushRelayEnabled']) && filter_var($params['pushRelayEnabled'], FILTER_VALIDATE_BOOLEAN);
            $this->settingsRepo->saveSetting(PushRelay::SETTING_ENABLED, $relayEnabled ? '1' : '0');
            if (array_key_exists('pushRelayContent', $params)) {
                $this->settingsRepo->saveSetting(PushRelay::SETTING_CONTENT, self::pushContentLevel($params['pushRelayContent']));
            }

            session(['companysettings.sitename' => htmlspecialchars(addslashes($params['name']))]);
            session(['companysettings.language' => htmlentities(addslashes($params['language']))]);

            $saved = true;
        }

        // Telemetry toggle. Independent of the main details so an opt-out is never lost to an
        // unrelated validation. Callers that don't send the toggle (API, forms without it)
        // leave telemetry untouched. ReportService is resolved lazily to avoid a circular
        // service dependency (it depends on this Setting service).
        if (array_key_exists('telemetryActive', $params)) {
            $wasOptedOut = $this->settingsRepo->getSetting('companysettings.telemetry.optOut') === 'true';
            if (! empty($params['telemetryActive'])) {
                if ($wasOptedOut) {
                    app()->make(ReportService::class)->optInTelemetry();
                    $saved = true;
                }
            } elseif (! $wasOptedOut) {
                // Only on the transition, so the opt-out notice goes out once.
                app()->make(ReportService::class)->optOutTelemetry();
                $saved = true;
            }
        }

        return $saved;
    }

    /** A known push content level, or full. */
    private static function pushContentLevel(mixed $value): string
    {
        return in_array($value, [PushRelay::CONTENT_NAMES, PushRelay::CONTENT_MINIMAL], true) ? $value : PushRelay::CONTENT_FULL;
    }
}
