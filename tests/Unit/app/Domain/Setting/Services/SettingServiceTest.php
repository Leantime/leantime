<?php

namespace Unit\app\Domain\Setting\Services;

use Leantime\Core\Auth\IdleTimeout;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\NotFoundException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Files\Contracts\FileManagerInterface;
use Leantime\Domain\Clients\Repositories\Clients as ClientRepository;
use Leantime\Domain\Ideas\Repositories\Ideas as IdeaRepository;
use Leantime\Domain\Notifications\Services\PushRelay;
use Leantime\Domain\Projects\Repositories\Projects as ProjectRepository;
use Leantime\Domain\Reports\Services\Reports as ReportService;
use Leantime\Domain\Setting\Permissions\SettingPermissions;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Setting\Services\Setting as SettingService;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Unit\TestCase;

/**
 * Unit tests for the Setting service helpers extracted during the
 * thin-controller refactor (getProjectLabel).
 */
final class SettingServiceTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /**
     * Builds a real Setting service, allowing each dependency to be
     * overridden with a stub so we can observe the label resolution.
     */
    private function makeService(
        ?SettingRepository $settingsRepo = null,
        ?TicketRepository $ticketsRepo = null,
        ?IdeaRepository $ideaRepo = null,
        ?ProjectRepository $projectRepo = null,
        ?ClientRepository $clientRepo = null,
    ): SettingService {
        return new SettingService(
            $settingsRepo ?? $this->make(SettingRepository::class),
            $this->makeEmpty(FileManagerInterface::class),
            $ticketsRepo ?? $this->make(TicketRepository::class),
            $ideaRepo ?? $this->make(IdeaRepository::class),
            $projectRepo ?? $this->make(ProjectRepository::class, ['getProject' => fn ($id): array => ['id' => $id]]),
            $clientRepo ?? $this->make(ClientRepository::class, ['getClient' => fn ($id): array|bool => in_array((int) $id, [1, 7], true) ? ['id' => (int) $id] : false]),
        );
    }

    /**
     * A Setting service for renaming statuses: records which project's labels were read and
     * what was saved; the permission engine allows unless one is given.
     *
     * @return array{0: SettingService, 1: \ArrayObject}
     */
    private function renamingService(?PermissionService $permissions = null, bool $projectExists = true): array
    {
        $log = new \ArrayObject(['readFor' => [], 'saved' => [], 'locked' => []]);
        $labels = [
            3 => ['name' => 'New', 'class' => 'label-info', 'statusType' => 'NEW', 'kanbanCol' => true, 'sortKey' => 1],
            2 => ['name' => 'Waiting for Approval', 'class' => 'label-warning', 'statusType' => 'INPROGRESS', 'kanbanCol' => true, 'sortKey' => 2],
            0 => ['name' => 'Done', 'class' => 'label-success', 'statusType' => 'DONE', 'kanbanCol' => true, 'sortKey' => 3],
            -1 => ['name' => 'Archived', 'class' => 'label-default', 'statusType' => 'DONE', 'kanbanCol' => false, 'sortKey' => 3],
        ];
        $service = $this->makeService(
            ticketsRepo: $this->make(TicketRepository::class, [
                'saveStateLabels' => function (int $projectId, array $labels) use ($log): bool {
                    $log['saved'] = [...$log['saved'], ['projectsettings.'.$projectId.'.ticketlabels', serialize($labels)]];

                    return true;
                },
                'getStateLabels' => function ($projectId = null, bool $fresh = false) use ($log, $labels): array {
                    $log['readFor'] = [...$log['readFor'], $projectId];
                    $log['fresh'] = [...($log['fresh'] ?? []), $fresh];

                    return $labels;
                },
                'withStatusLabelsLock' => function (int $projectId, callable $work) use ($log) {
                    $log['locked'] = [...$log['locked'], $projectId];

                    return $work();
                },
            ]),
            projectRepo: $this->make(ProjectRepository::class, ['getProject' => fn ($id): array|bool => $projectExists ? ['id' => $id] : false]),
        );
        $service->setPermissionService($permissions ?? $this->make(PermissionService::class, [
            'currentUserCan' => fn (): bool => true,
            'authorize' => fn (): null => null,
        ]));

        return [$service, $log];
    }

    public function test_renaming_a_status_uses_the_named_projects_statuses(): void
    {
        [$service, $log] = $this->renamingService();

        $this->assertTrue($service->saveProjectLabel('ticketlabels', 2, ' <b>R&D review</b> ', 7));

        $this->assertSame([7], $log['readFor'], 'the named project, not the one open in the app (#4217)');
        $this->assertSame([7], $log['locked'], 'under that project\'s status lock');
        $this->assertSame([true], $log['fresh'], 'read from storage, not the cache');
        $this->assertCount(1, $log['saved']);
        [$key, $value] = $log['saved'][0];
        $this->assertSame('projectsettings.7.ticketlabels', $key);
        $stored = unserialize($value);
        $this->assertSame('R&D review', $stored[2]['name'], 'stored as plain text; pages escape it');
        $this->assertSame('New', $stored[3]['name']);
    }

    public function test_renaming_refuses_an_unknown_status_archived_or_an_empty_name(): void
    {
        [$service, $log] = $this->renamingService();

        foreach ([[99, 'Submitted'], ['not-a-status', 'Submitted'], ['2.5', 'Submitted'], [-1, 'Gone'], [2, '  '], [2, '<i></i>']] as [$statusId, $name]) {
            try {
                $service->saveProjectLabel('ticketlabels', $statusId, $name, 7);
                $this->fail('Expected a refusal for '.var_export([$statusId, $name], true));
            } catch (ValidationException $e) {
                $this->assertNotSame('', $e->getClientMessage());
            }
        }

        $this->assertSame([], $log['saved']);
    }

    public function test_renaming_refuses_a_project_that_does_not_exist(): void
    {
        [$service, $log] = $this->renamingService(projectExists: false);

        try {
            $service->saveProjectLabel('ticketlabels', 2, 'Submitted', 404);
            $this->fail('Expected a missing project to be refused');
        } catch (NotFoundException $e) {
            $this->assertStringContainsString('Project 404 was not found', $e->getClientMessage());
        }

        $this->assertSame([], $log['saved']);
    }

    public function test_renaming_checks_the_label_permission_in_that_project(): void
    {
        $checked = [];
        [$service, $log] = $this->renamingService($this->make(PermissionService::class, [
            'authorize' => function ($permission, $projectId = null) use (&$checked): never {
                $checked[] = [$permission, $projectId];

                throw new AuthorizationException;
            },
        ]));

        try {
            $service->saveProjectLabel('ticketlabels', 2, 'Submitted', 7);
            $this->fail('Expected the permission check to refuse');
        } catch (AuthorizationException) {
        }

        $this->assertSame([[SettingPermissions::PROJECT_LABELS, 7]], $checked);
        $this->assertSame([], $log['saved']);
    }

    public function test_get_project_label_reads_ticket_state_label_name(): void
    {
        $ticketsRepo = $this->make(TicketRepository::class, [
            'getStateLabels' => fn (): array => [
                3 => ['name' => 'In Progress'],
            ],
        ]);

        $label = $this->makeService(ticketsRepo: $ticketsRepo)->getProjectLabel('ticketlabels', 3, 1);

        $this->assertSame('In Progress', $label);
    }

    public function test_get_project_label_returns_empty_for_missing_ticket_label(): void
    {
        $ticketsRepo = $this->make(TicketRepository::class, [
            'getStateLabels' => fn (): array => [
                3 => ['name' => 'In Progress'],
            ],
        ]);

        $label = $this->makeService(ticketsRepo: $ticketsRepo)->getProjectLabel('ticketlabels', 99, 1);

        $this->assertSame('', $label);
    }

    public function test_get_project_label_reads_the_named_projects_idea_column(): void
    {
        $readFor = [];
        $ideaRepo = $this->make(IdeaRepository::class, [
            'getCanvasLabels' => fn () => $this->fail('the open project\'s labels must not be read'),
            'getStageNames' => function (int $projectId) use (&$readFor): array {
                $readFor[] = $projectId;

                return ['idea' => 'Backlog', 'research' => 'Discovery'];
            },
        ]);
        $service = $this->makeService(ideaRepo: $ideaRepo);

        $this->assertSame('Backlog', $service->getProjectLabel('idealabels', 'idea', 12));
        $this->assertSame('', $service->getProjectLabel('idealabels', 'nonsense', 12));
        $this->assertSame('', $service->getProjectLabel('idealabels', 'idea', 0), 'no project, no label');
        $this->assertSame([12, 12], $readFor);
    }

    /**
     * Renaming an idea column for a project starts from that project's names, not those of the
     * project open in the app, and writes them under that project.
     */
    public function test_renaming_an_idea_column_uses_the_named_projects_columns(): void
    {
        $saved = [];
        $service = $this->makeService(
            settingsRepo: $this->make(SettingRepository::class, [
                'saveSetting' => function ($key, $value) use (&$saved): bool {
                    $saved[] = [$key, $value];

                    return true;
                },
            ]),
            ideaRepo: $this->make(IdeaRepository::class, [
                'getCanvasLabels' => fn () => $this->fail('the open project\'s labels must not be read'),
                'getStageNames' => fn (int $projectId) => $projectId === 12
                    ? ['idea' => 'Inbox', 'research' => 'Discovery', 'validation' => 'Board review']
                    : $this->fail('only project 12 is read'),
            ]),
        );
        $service->setPermissionService($this->make(PermissionService::class, ['currentUserCan' => fn () => true, 'authorize' => fn () => null]));

        $this->assertTrue($service->saveProjectLabel('idealabels', 'research', ' Exploring ', 12));
        $this->assertSame([[
            'projectsettings.12.idealabels',
            serialize(['idea' => 'Inbox', 'research' => 'Exploring', 'validation' => 'Board review']),
        ]], $saved);

        $this->assertFalse($service->saveProjectLabel('idealabels', 'nonsense', 'X', 12), 'an unknown column is not written');
        $this->assertFalse($service->saveProjectLabel('idealabels', 0, 'X', 12), 'a number is no column key (#3685)');
        $this->assertCount(1, $saved);
    }

    public function test_renaming_an_idea_column_refuses_a_project_that_does_not_exist(): void
    {
        $service = $this->makeService(
            settingsRepo: $this->make(SettingRepository::class, ['saveSetting' => fn () => $this->fail('nothing is saved')]),
            ideaRepo: $this->make(IdeaRepository::class, ['getStageNames' => fn () => $this->fail('nothing is read')]),
            projectRepo: $this->make(ProjectRepository::class, ['getProject' => fn () => false]),
        );
        $service->setPermissionService($this->make(PermissionService::class, ['currentUserCan' => fn () => true, 'authorize' => fn () => null]));

        foreach ([99, 0] as $projectId) {
            try {
                $service->saveProjectLabel('idealabels', 'idea', 'Inbox', $projectId);
                $this->fail('a missing project is refused');
            } catch (\Leantime\Core\Exceptions\NotFoundException $e) {
                $this->assertStringContainsString("Project {$projectId} was not found", $e->getMessage());
            }
        }
    }

    public function test_get_project_label_returns_empty_for_unknown_module(): void
    {
        $label = $this->makeService()->getProjectLabel('doesnotexist', 1, 1);

        $this->assertSame('', $label);
    }

    /**
     * Runs saveCompanySettings() with only the telemetry toggle (no other settings), with the
     * stored opt-out flag set to $storedOptOut, and records which ReportService calls it made.
     *
     * @param  array<string, mixed>  $params
     * @return array{saved: bool, calls: array<int, string>}
     */
    private function saveTelemetryToggle(array $params, string|false $storedOptOut): array
    {
        $calls = [];
        $reports = $this->make(ReportService::class, [
            'optOutTelemetry' => function () use (&$calls): void {
                $calls[] = 'optOut';
            },
            'optInTelemetry' => function () use (&$calls): void {
                $calls[] = 'optIn';
            },
        ]);
        app()->instance(ReportService::class, $reports);

        $settingsRepo = $this->make(SettingRepository::class, [
            'getSetting' => fn ($key) => $key === 'companysettings.telemetry.optOut' ? $storedOptOut : false,
        ]);

        try {
            $saved = $this->makeService(settingsRepo: $settingsRepo)->saveCompanySettings($params);
        } finally {
            app()->forgetInstance(ReportService::class);
        }

        return ['saved' => $saved, 'calls' => $calls];
    }

    public function test_unchecking_the_toggle_opts_out_once(): void
    {
        $result = $this->saveTelemetryToggle(['telemetryActive' => false], false);

        $this->assertSame(['optOut'], $result['calls']);
        $this->assertTrue($result['saved'], 'an opt-out counts as a save even without other settings');
    }

    public function test_unchecked_toggle_when_already_opted_out_sends_no_second_notice(): void
    {
        $result = $this->saveTelemetryToggle(['telemetryActive' => false], 'true');

        $this->assertSame([], $result['calls']);
    }

    public function test_checking_the_toggle_after_an_opt_out_opts_back_in(): void
    {
        $result = $this->saveTelemetryToggle(['telemetryActive' => true], 'true');

        $this->assertSame(['optIn'], $result['calls']);
        $this->assertTrue($result['saved']);
    }

    public function test_checked_toggle_when_already_opted_in_changes_nothing(): void
    {
        $result = $this->saveTelemetryToggle(['telemetryActive' => true], 'false');

        $this->assertSame([], $result['calls']);
    }

    public function test_callers_without_the_toggle_leave_telemetry_untouched(): void
    {
        $result = $this->saveTelemetryToggle(['messageFrequency' => 300], false);

        $this->assertSame([], $result['calls']);
        $this->assertFalse($result['saved']);
    }

    /**
     * The other main details are saved together with the name, so an empty name used to drop them
     * while the page said everything was saved.
     *
     * @dataProvider emptyNames
     */
    public function test_an_empty_company_name_saves_nothing(?string $name): void
    {
        $saved = [];

        try {
            $this->saveMainDetails(['name' => $name, 'emojiSuggestions' => '1', 'primarycolor' => '#111111', 'secondarycolor' => '#222222'], $saved);
            $this->fail('An empty name must be refused');
        } catch (ValidationException $e) {
            $this->assertSame(['name'], array_keys($e->getErrorData()));
        }

        $this->assertSame([], $saved);
    }

    /** @return array<string, array{0: string|null}> */
    public static function emptyNames(): array
    {
        return ['empty' => [''], 'spaces' => ['  '], 'null, as the request middleware sends it' => [null]];
    }

    public function test_six_hours_is_saved_and_read_as_six_hours(): void
    {
        $this->assertSame(21600, $this->saveMainDetails(['messageFrequency' => '21600'])['companysettings.messageFrequency']);
        $this->assertSame(21600, $this->saveMainDetails(['messageFrequency' => '36000'])['companysettings.messageFrequency'], 'the number a page opened before the update still sends');

        $settingsRepo = $this->make(SettingRepository::class, [
            'getSetting' => fn ($key) => $key === 'companysettings.messageFrequency' ? '36000' : false,
        ]);
        $settings = $this->makeService(settingsRepo: $settingsRepo)->getCompanySettings('');

        $this->assertSame(21600, $settings['companySettings']['messageFrequency']);
    }

    // ---------------------------------------------------------------------
    // Mobile push relay settings, saved with the main company details.
    // ---------------------------------------------------------------------

    /**
     * Runs saveCompanySettings() with the required main details plus $extra and returns every
     * setting it wrote, keyed by setting name.
     *
     * @param  array<string, mixed>  $extra
     * @param  array<string, mixed>  $saved  Filled as well, so a refused save can be looked at.
     * @return array<string, mixed>
     */
    private function saveMainDetails(array $extra, array &$saved = []): array
    {
        $settingsRepo = $this->make(SettingRepository::class, [
            'getSetting' => fn (): bool => false,
            'saveSetting' => function ($key, $value) use (&$saved): bool {
                $saved[$key] = $value;

                return true;
            },
        ]);

        $this->makeService(settingsRepo: $settingsRepo)->saveCompanySettings($extra + ['name' => 'Acme', 'language' => 'en-US', 'messageFrequency' => 3600]);

        return $saved;
    }

    /**
     * The relay switch is read as a boolean: an RPC caller sending false or '0' must switch it
     * off, not on. The form sends '0' for an unchecked box.
     *
     * @dataProvider relaySwitchProvider
     */
    public function test_the_relay_switch_is_read_as_a_boolean(array $params, string $stored): void
    {
        $this->assertSame($stored, $this->saveMainDetails($params)[PushRelay::SETTING_ENABLED]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function relaySwitchProvider(): array
    {
        return [
            'true' => [['pushRelayEnabled' => true], '1'],
            'checkbox' => [['pushRelayEnabled' => 'on'], '1'],
            '"1"' => [['pushRelayEnabled' => '1'], '1'],
            'false' => [['pushRelayEnabled' => false], '0'],
            '"0"' => [['pushRelayEnabled' => '0'], '0'],
            '"false"' => [['pushRelayEnabled' => 'false'], '0'],
        ];
    }

    /**
     * The form doesn't send the switch while it is grayed out (the plugin is missing or its
     * license lapsed) or not shown. Saving another setting then must not turn it off.
     */
    public function test_a_save_without_the_relay_switch_leaves_it_alone(): void
    {
        $this->assertArrayNotHasKey(PushRelay::SETTING_ENABLED, $this->saveMainDetails([]));
    }

    /**
     * The content level is only written when sent: a save that doesn't carry it keeps whatever
     * was stored, so it can't silently flip a content-free relay back to full content.
     */
    public function test_a_save_without_the_content_level_leaves_it_alone(): void
    {
        $saved = $this->saveMainDetails(['pushRelayEnabled' => true]);

        $this->assertArrayNotHasKey(PushRelay::SETTING_CONTENT, $saved);
    }

    public function test_the_content_level_accepts_minimal_and_falls_back_to_full(): void
    {
        $this->assertSame(PushRelay::CONTENT_MINIMAL, $this->saveMainDetails(['pushRelayContent' => 'minimal'])[PushRelay::SETTING_CONTENT]);
        $this->assertSame(PushRelay::CONTENT_FULL, $this->saveMainDetails(['pushRelayContent' => 'full'])[PushRelay::SETTING_CONTENT]);
        $this->assertSame(PushRelay::CONTENT_NAMES, $this->saveMainDetails(['pushRelayContent' => 'names'])[PushRelay::SETTING_CONTENT]);
        $this->assertSame(PushRelay::CONTENT_FULL, $this->saveMainDetails(['pushRelayContent' => 'everything'])[PushRelay::SETTING_CONTENT]);
    }

    // ---------------------------------------------------------------------
    // Emoji suggestions in the text editor, a company-wide switch.
    // ---------------------------------------------------------------------

    /**
     * The form posts '0' (hidden input) or '1' (checked box), and RPC callers may send booleans.
     * The switch is saved on its own, without the main company details.
     *
     * @dataProvider emojiSwitchProvider
     */
    public function test_the_emoji_switch_is_saved_on_its_own_as_a_boolean(mixed $sent, string $stored): void
    {
        $written = [];
        $settingsRepo = $this->make(SettingRepository::class, [
            'getSetting' => fn (): bool => false,
            'saveSetting' => function ($key, $value) use (&$written): bool {
                $written[$key] = $value;

                return true;
            },
        ]);

        $saved = $this->makeService(settingsRepo: $settingsRepo)->saveCompanySettings(['emojiSuggestions' => $sent]);

        $this->assertTrue($saved);
        $this->assertSame([SettingService::SETTING_EMOJI_SUGGESTIONS => $stored], $written);
    }

    /**
     * The help guide switch works like the emoji one; a save without it, or with something that isn't
     * a yes or no, leaves it alone.
     */
    public function test_the_help_guide_switch_is_saved_only_when_sent(): void
    {
        $key = SettingService::SETTING_HELP_GUIDE;

        $this->assertSame('0', $this->saveMainDetails(['helpGuide' => '0'])[$key]);
        $this->assertSame('1', $this->saveMainDetails(['helpGuide' => '1'])[$key]);
        $this->assertSame('0', $this->saveMainDetails(['helpGuide' => false])[$key]);
        $this->assertArrayNotHasKey($key, $this->saveMainDetails([]));
        $this->assertArrayNotHasKey($key, $this->saveMainDetails(['helpGuide' => null]));
        $this->assertArrayNotHasKey($key, $this->saveMainDetails(['helpGuide' => 'maybe']));
    }

    /**
     * With the guide off in the server's config, Company Settings leaves the switch out, so saving
     * the page sends no value and the stored choice stays.
     */
    public function test_company_settings_know_when_the_config_turns_the_help_guide_off(): void
    {
        $settingsRepo = $this->make(SettingRepository::class, [
            'getSetting' => fn ($key): string|bool => $key === SettingService::SETTING_HELP_GUIDE ? '1' : false,
        ]);
        $view = fn (): array => $this->makeService(settingsRepo: $settingsRepo)->getCompanySettings('')['companySettings'];

        $this->assertTrue($view()['helpGuideAllowedByConfig']);

        $_ENV['LEAN_HELP_GUIDE_ENABLED'] = 'false';
        try {
            $this->assertFalse($view()['helpGuideAllowedByConfig']);
            $this->assertTrue($view()['helpGuide'], 'the stored choice is still there');
        } finally {
            unset($_ENV['LEAN_HELP_GUIDE_ENABLED']);
        }

        $template = (string) file_get_contents(APP_ROOT.'/app/Domain/Setting/Templates/editCompanySettings.blade.php');
        $row = strstr((string) strstr($template, "@if (\$companySettings['helpGuideAllowedByConfig'])"), '@endif', true);
        $this->assertStringContainsString('name="helpGuide" value="0"', (string) $row, 'the hidden 0 is left out with the switch');
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function emojiSwitchProvider(): array
    {
        return [
            '"1"' => ['1', '1'],
            'true' => [true, '1'],
            '"0"' => ['0', '0'],
            'false' => [false, '0'],
            '"false"' => ['false', '0'],
        ];
    }

    /**
     * A value that is not a boolean is rejected before anything is saved: it must neither switch
     * the suggestions off nor leave the rest of the form half saved.
     *
     * @dataProvider invalidEmojiSwitchProvider
     */
    public function test_an_invalid_emoji_switch_is_rejected_before_anything_is_saved(mixed $sent): void
    {
        $written = [];
        $settingsRepo = $this->make(SettingRepository::class, [
            'getSetting' => fn (): bool => false,
            'saveSetting' => function ($key, $value) use (&$written): bool {
                $written[$key] = $value;

                return true;
            },
        ]);

        try {
            $this->makeService(settingsRepo: $settingsRepo)->saveCompanySettings(
                ['emojiSuggestions' => $sent, 'name' => 'Acme', 'language' => 'en-US', 'messageFrequency' => 3600]
            );
            $this->fail('An invalid value must throw a ValidationException.');
        } catch (ValidationException) {
            $this->assertSame([], $written);
        }
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidEmojiSwitchProvider(): array
    {
        return [
            'a word' => ['enabled'],
            'a sentence' => ['yes please'],
            'an array' => [['1']],
            'null' => [null],
        ];
    }

    /**
     * The switch is on by default, so a save that doesn't carry it (API, other forms) must not
     * switch it off.
     */
    public function test_a_save_without_the_emoji_switch_leaves_it_alone(): void
    {
        $this->assertArrayNotHasKey(SettingService::SETTING_EMOJI_SUGGESTIONS, $this->saveMainDetails([]));
    }

    /**
     * @dataProvider emojiSuggestionsStoredProvider
     */
    public function test_emoji_suggestions_are_on_unless_switched_off(string|false $stored, bool $expected): void
    {
        $settingsRepo = $this->make(SettingRepository::class, [
            'getSetting' => fn ($key) => $key === SettingService::SETTING_EMOJI_SUGGESTIONS ? $stored : false,
        ]);

        $view = $this->makeService(settingsRepo: $settingsRepo)->getCompanySettings('');

        $this->assertSame($expected, $view['companySettings']['emojiSuggestions']);
    }

    /**
     * @return array<string, array{string|false, bool}>
     */
    public static function emojiSuggestionsStoredProvider(): array
    {
        return [
            'never saved' => [false, true],
            'switched on' => ['1', true],
            'switched off' => ['0', false],
        ];
    }

    /**
     * Company settings choose the client new projects go under when none is picked. 0 or empty
     * clears it; an id no client has is refused before anything is saved.
     */
    public function test_the_default_client_is_saved_cleared_and_checked(): void
    {
        $stored = [];
        $settingsRepo = $this->make(SettingRepository::class, [
            'getSetting' => function ($key) use (&$stored) {
                return $stored[$key] ?? false;
            },
            'saveSetting' => function ($key, $value) use (&$stored): bool {
                $stored[$key] = $value;

                return true;
            },
            'deleteSetting' => function ($key) use (&$stored): void {
                unset($stored[$key]);
            },
        ]);
        $service = $this->makeService(settingsRepo: $settingsRepo);

        $this->assertTrue($service->saveCompanySettings(['defaultClientId' => '7']));
        $this->assertSame('7', $stored[SettingService::SETTING_DEFAULT_CLIENT]);

        foreach ([99, '1.5', 'acme', true, -1] as $wrong) {
            try {
                $service->saveCompanySettings(['defaultClientId' => $wrong, 'emojiSuggestions' => '0']);
                $this->fail('Expected default client '.var_export($wrong, true).' to be refused.');
            } catch (ValidationException) {
            }
        }
        $this->assertSame([SettingService::SETTING_DEFAULT_CLIENT => '7'], $stored, 'nothing else was saved either');

        $service->saveCompanySettings(['defaultClientId' => '0']);
        $this->assertArrayNotHasKey(SettingService::SETTING_DEFAULT_CLIENT, $stored);

        $service->saveCompanySettings(['emojiSuggestions' => '1']);
        $this->assertArrayNotHasKey(SettingService::SETTING_DEFAULT_CLIENT, $stored, 'a save without the field leaves it alone');
    }

    public function test_the_default_client_is_read_and_forgotten_only_for_its_own_client(): void
    {
        $stored = [SettingService::SETTING_DEFAULT_CLIENT => '7'];
        $settingsRepo = $this->make(SettingRepository::class, [
            'getSetting' => function ($key) use (&$stored) {
                return $stored[$key] ?? false;
            },
            'deleteSetting' => function ($key) use (&$stored): void {
                unset($stored[$key]);
            },
        ]);
        $service = $this->makeService(settingsRepo: $settingsRepo);

        $this->assertSame(7, $service->getDefaultClientId());
        $this->assertSame(7, $service->getCompanySettings('')['companySettings']['defaultClientId']);

        $service->forgetDefaultClient(3);
        $this->assertSame(7, $service->getDefaultClientId(), 'another client was deleted');

        $service->forgetDefaultClient(7);
        $this->assertSame(0, $service->getDefaultClientId());
    }

    public function test_the_idle_timeout_is_saved_cleared_and_checked(): void
    {
        $written = [];
        $service = $this->makeService(settingsRepo: $this->make(SettingRepository::class, [
            'saveSetting' => function ($key, $value) use (&$written): bool {
                $written[$key] = $value;

                return true;
            },
        ]));

        $this->assertTrue($service->saveCompanySettings(['idleTimeoutMinutes' => '20']));
        $this->assertSame([IdleTimeout::SETTING => '20'], $written);

        $written = [];
        foreach (['3', '-20', 'soon', true, ['20']] as $wrong) {
            try {
                $service->saveCompanySettings(['idleTimeoutMinutes' => $wrong, 'emojiSuggestions' => '0']);
                $this->fail('accepted '.var_export($wrong, true));
            } catch (ValidationException) {
                $this->assertSame([], $written, 'nothing is saved');
            }
        }

        $service->saveCompanySettings(['emojiSuggestions' => '1']);
        $this->assertArrayNotHasKey(IdleTimeout::SETTING, $written, 'a save without the setting leaves it alone');

        $service->saveCompanySettings(['idleTimeoutMinutes' => '0']);
        $this->assertSame('0', $written[IdleTimeout::SETTING]);
    }
}
