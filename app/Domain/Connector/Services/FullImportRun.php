<?php

declare(strict_types=1);

namespace Leantime\Domain\Connector\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Auth\AccountStatus;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Audit\Repositories\Audit as AuditRepository;
use Leantime\Domain\Connector\Repositories\FullImport as FullImportRepository;
use Leantime\Domain\Connector\Support\FullExportFile;
use Leantime\Domain\Connector\Support\FullExportTables;
use Leantime\Domain\Connector\Support\WhenCutOff;

/**
 * The import of a full export from start to end, for the Import & export page and the system:import command.
 *
 * Only for a Leantime that is still new. What its setup made is replaced; the owner stays, with the same
 * password.
 *
 * Carries no @api tags on purpose: it replaces everything, so only the page and the command may start it.
 */
class FullImportRun
{
    /** How much a new Leantime has at most: what the setup made, and a few first to-dos. */
    private const NEW_HAS_AT_MOST = [
        'zp_user' => 1, 'zp_clients' => 1, 'zp_projects' => 1, 'zp_tickets' => 10, 'zp_canvas' => 10,
        'zp_canvas_items' => 0, 'zp_sprints' => 0, 'zp_timesheets' => 0, 'zp_comment' => 0, 'zp_file' => 0, 'zp_note' => 0,
        'zp_goal_history' => 0, 'zp_recurring_patterns' => 0, 'zp_entity_relationship' => 0, 'zp_reactions' => 0, 'zp_approvals' => 0,
        'zp_calendar' => 0, 'zp_gcallinks' => 0, 'zp_punch_clock' => 0,
        // Access that would belong to someone else afterwards.
        'zp_access_tokens' => 0, 'zp_oauth_access_tokens' => 0, 'zp_oauth_auth_codes' => 0, 'zp_oauth_refresh_tokens' => 0,
    ];

    /** What the setup and the first steps leave besides. It is deleted with the rest, however much there is. */
    private const TRACES = [
        'zp_relationuserproject', 'zp_tickethistory', 'zp_notifications', 'zp_read', 'zp_stats',
        // Waiting emails and jobs name people by id, and someone else can have that id afterwards.
        'zp_queue', 'zp_jobs',
        // It names docs and people by id too, and is shown as the history of a doc.
        'zp_audit',
    ];

    /** Whether the rows are in and only have to be saved. */
    private bool $saving = false;

    public function __construct(
        private readonly FullImportRepository $repository,
        private readonly FullImport $import,
        private readonly FullImportUploads $uploads,
        private readonly AppSettings $appSettings,
        private readonly Environment $config,
        private readonly AuditRepository $audit,
    ) {}

    /** Why nothing can be imported here, as a language key; null when it can. */
    public function whyNot(): ?string
    {
        if (! $this->config->get('fullImport', false)) {
            return 'notification.full_import_off';
        }
        // The command can be started before the setup.
        if (! $this->repository->isSetUp()) {
            return 'notification.full_import_no_owner';
        }

        // One table at a time: a Leantime in use is over the limit at the first ones, before the large ones are counted.
        foreach (self::NEW_HAS_AT_MOST as $table => $most) {
            if ($this->repository->counts([$table])[$table] > $most) {
                return 'notification.full_import_not_new';
            }
        }

        // The setup makes empty boards. One with a description is somebody's work.
        if ($this->repository->hasDescribedBoards()) {
            return 'notification.full_import_not_new';
        }

        $owner = $this->repository->onlyPerson();

        return $owner === null || ! AccountStatus::isActive($owner) || (string) ($owner['password'] ?? '') === '' ? 'notification.full_import_no_owner' : null;
    }

    /** @return array{projects: int, todos: int} What the setup made that is replaced. */
    public function replaced(): array
    {
        ['zp_projects' => $projects, 'zp_tickets' => $todos] = $this->repository->counts(['zp_projects', 'zp_tickets']);

        return ['projects' => $projects, 'todos' => $todos];
    }

    /**
     * What is in the file. Nothing is changed.
     *
     * @return array{leantimeVersion: string, source: string, created: string, counts: array<string, int>, uploads: int, notIncluded: array<string, mixed>, unknown: array<string, int>, missingRoles: array<string, array<int, int>>, admins: array<int, string>} "admins" has the names of everyone else who would be an admin or owner.
     *
     * @throws ValidationException When the file can't be used.
     */
    public function check(string $path): array
    {
        $file = $this->open($path);
        $owner = mb_strtolower((string) ($this->repository->onlyPerson()['username'] ?? ''));
        $ownerId = 0;
        $roles = $this->import->rolesBefore(function (\Closure $look) use ($file, $owner, &$ownerId, &$about): void {
            $about = $file->check(function (string $section, array $row) use ($look, $owner, &$ownerId): void {
                $look($section, $row);
                if ($section === 'people' && is_string($row['email'] ?? null) && mb_strtolower($row['email']) === $owner) {
                    $ownerId = $row['id'];
                }
            });
        });

        return $about + [
            // A plugin of the other Leantime can add its own.
            'unknown' => array_filter(array_diff_key($about['counts'], FullExportTables::TABLES)),
            'missingRoles' => self::withoutOwner($roles['missingRoles'], $ownerId),
            'admins' => array_values(array_diff_key($roles['admins'], [$ownerId => true])),
        ];
    }

    /**
     * The owner keeps the role of an owner, so a role that isn't here changes nothing for them.
     *
     * @param  array<string, array<int, int>>  $missingRoles
     * @return array<string, array<int, int>>
     */
    private static function withoutOwner(array $missingRoles, int $ownerId): array
    {
        return array_filter(array_map(fn (array $people): array => array_diff($people, [$ownerId]), $missingRoles));
    }

    /**
     * A text about the custom roles that aren't here.
     *
     * @param  string  $text  The language key. It gets the names and the number of people.
     * @param  array<string, array<int, int>>  $missingRoles
     */
    public static function missingRolesText(string $text, array $missingRoles): string
    {
        return sprintf(__($text), implode(', ', array_keys($missingRoles)), count(array_unique(array_merge(...array_values($missingRoles)))));
    }

    /**
     * What to tell about an import that worked, as plain text: names in it come from the file.
     *
     * @param  array{skipped: array<string, int>, uploadsLeftOut: array<int, string>, missingRoles: array<string, array<int, int>>, foundRoles: array<int, string>}  $result
     */
    public static function report(array $result): string
    {
        return implode(' ', [__('notification.full_import_done'), ...self::notes($result)]);
    }

    /**
     * What an import left out, as plain text.
     *
     * @param  array{skipped: array<string, int>, uploadsLeftOut: array<int, string>, missingRoles: array<string, array<int, int>>, foundRoles: array<int, string>}  $result
     * @return array<int, string>
     */
    public static function notes(array $result): array
    {
        $lines = [];
        if ($result['missingRoles'] !== []) {
            $lines[] = self::missingRolesText('text.import_everything_missing_roles', $result['missingRoles']);
        }
        if ($result['foundRoles'] !== []) {
            $lines[] = sprintf(__('text.import_everything_found_roles'), implode(', ', $result['foundRoles']));
        }
        if ($result['uploadsLeftOut'] !== []) {
            $lines[] = sprintf(__('text.import_everything_left_out'), implode(', ', $result['uploadsLeftOut']));
        }
        if ($result['skipped'] !== []) {
            $lines[] = self::unknownText($result['skipped']);
        }

        return $lines;
    }

    /** @param  array<string, int>  $sections  Numbers of rows by the name in the file. */
    public static function unknownText(array $sections): string
    {
        return sprintf(__('text.import_everything_unknown'), implode(', ', array_map(fn (string $name, int $count): string => $name.' ('.$count.')', array_keys($sections), $sections)));
    }

    /**
     * Replaces what the setup made with everything in the file. When anything goes wrong, all stays as it was.
     *
     * @param  string  $address  The address of this Leantime, for links and images in the texts.
     * @return array{imported: array<string, int>, skipped: array<string, int>, missingRoles: array<string, array<int, int>>, foundRoles: array<int, string>, owner: int, uploadsLeftOut: array<int, string>, counted: array{rows: array<string, array{int, int}>, passwords: int, invitations: int}|null} "owner" is the id the signed-in person has now; "counted" is null when counting failed.
     *
     * @throws ValidationException When this Leantime isn't new anymore, or the file can't be used.
     */
    public function run(string $path, string $address): array
    {
        // The website and the command share this store, whatever address they were started with.
        $lock = Cache::store('installation')->lock('full-import.'.$this->repository->database(), 6 * 3600);
        if (! $lock->get()) {
            throw new ValidationException(['file' => ['notification.full_import_running']]);
        }

        $cutOff = new WhenCutOff(function () use ($lock): void {
            // While the rows are being saved nobody knows if they are. Files too many are better than files missing.
            if (! $this->saving) {
                $this->uploads->takeBack();
            }
            $lock->release();
        });

        try {
            $this->refuseUnlessNew();
            $file = $this->open($path);
            $about = $file->check();
            // check() shortens texts to 255 characters, and links with a part of an address would be changed wrongly.
            $source = mb_strlen($about['source']) < 255 ? $about['source'] : '';
            $leftOut = $this->uploads->copy($file);

            try {
                $result = $this->repository->allOrNothing(function () use ($file, $source, $address): array {
                    $replaced = $this->replace($file, $source, $address);
                    $this->saving = true;

                    return $replaced;
                }, $this->uploads->keep(...));
            } catch (\Throwable $e) {
                $this->uploads->takeBack();

                throw $e;
            }
        } finally {
            $cutOff->done();
            self::afterwards(fn (): bool => $lock->release());
        }

        // Only now, because until the end of the transaction someone could have read the old ones again.
        self::afterwards($this->import->forgetSettings(...));

        $counted = null;
        self::afterwards(function () use (&$counted, $about, $leftOut, $result): void {
            $counted = $this->count($about, count($leftOut), $result['owner']);
        });

        return $result + ['uploadsLeftOut' => $leftOut, 'counted' => $counted];
    }

    /**
     * Counts what is here now, next to what the file has. Uploads left out on purpose don't count as missing.
     *
     * @param  array{counts: array<string, int>, uploads: int}  $about
     * @return array{rows: array<string, array{int, int}>, passwords: int, invitations: int} The rows have [in the file, here].
     */
    private function count(array $about, int $leftOut, int $owner): array
    {
        $tables = ['people' => 'zp_user', 'projects' => 'zp_projects', 'todos' => 'zp_tickets', 'boardItems' => 'zp_canvas_items', 'comments' => 'zp_comment'];
        $here = $this->repository->counts(array_values($tables));
        $rows = array_map(fn (string $section, string $table): array => [$about['counts'][$section] ?? 0, $here[$table]], array_keys($tables), $tables);

        return ['rows' => array_combine(array_keys($tables), $rows) + ['files' => [$about['uploads'] - $leftOut, $this->uploads->stored()]]] + $this->repository->peopleToTell($owner);
    }

    /** @return array{imported: array<string, int>, skipped: array<string, int>, missingRoles: array<string, array<int, int>>, foundRoles: array<int, string>, owner: int} */
    private function replace(FullExportFile $file, string $source, string $address): array
    {
        // From here until the end nobody else can write. Then look again, because copying the files can take a while.
        $tables = [...array_keys(self::NEW_HAS_AT_MOST), ...self::TRACES];
        $this->repository->lock([...$tables, 'zp_settings']);
        $this->refuseUnlessNew();
        $owner = $this->repository->onlyPerson();
        assert($owner !== null);

        // Not every database can keep others out completely, so what was really deleted decides.
        $cleared = $this->repository->clear($tables);
        foreach (self::NEW_HAS_AT_MOST as $table => $most) {
            if ($cleared['deleted'][$table] > $most) {
                throw new ValidationException(['file' => ['notification.full_import_not_new']]);
            }
        }
        $result = $this->import->bringIn($file->rows(), FullExportTables::TABLES, FullExportTables::SETTINGS, $source, $address);
        $this->import->changed($cleared['cached']);
        $ownerId = $this->keepOwner($owner);
        $this->audit->storeEvent('connector.fullImport', '', 'import', 0, $ownerId);

        // They know Leantime already, so nobody gets the first steps again.
        foreach ($this->repository->activePeople() as $id) {
            $this->import->saveSetting('user.'.$id.'.firstLoginCompleted', '1');
        }

        $result['missingRoles'] = self::withoutOwner($result['missingRoles'], $ownerId);

        return $result + ['owner' => $ownerId];
    }

    /**
     * Whoever set up this Leantime stays its owner and signs in as before: as the person with the same
     * email address in the file, or else as one more person.
     *
     * @param  array<string, mixed>  $owner
     */
    private function keepOwner(array $owner): int
    {
        $access = array_intersect_key($owner, array_flip(['password', 'role', 'status', 'twoFAEnabled', 'twoFASecret', 'lastpwd_change', 'source', 'username']));
        $address = mb_strtolower(trim((string) $owner['username']));
        $same = $this->repository->peopleByEmail((string) $owner['username']);

        // Signing in compares like this. An address that only looks the same belongs to someone else, and with two
        // that are the same, nobody can say which one is the owner.
        if (count($same) > 1 || array_filter($same, fn (string $email): bool => mb_strtolower(trim($email)) !== $address) !== []) {
            throw new ValidationException(['file' => ['notification.full_import_same_email']]);
        }
        if ($same !== []) {
            $id = (int) array_key_first($same);
            $this->repository->updatePerson($id, $access);

            return $id;
        }

        return $this->repository->addPerson(['clientId' => 0, 'profileId' => '', 'session' => ''] + array_diff_key($owner, ['id' => true]));
    }

    /** What happens after the import is saved can't undo it anymore, so it must not look like a failure. */
    private static function afterwards(\Closure $do): void
    {
        try {
            $do();
        } catch (\Throwable $e) {
            // Not a warning: those are only logged with LEAN_DEBUG.
            Log::error('The full import is saved, but the clean-up after it failed.', ['type' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine()]);
        }
    }

    private function refuseUnlessNew(): void
    {
        $why = $this->whyNot();
        if ($why !== null) {
            throw new ValidationException(['file' => [$why]]);
        }
    }

    private function open(string $path): FullExportFile
    {
        return new FullExportFile($path, $this->appSettings->dbVersion);
    }
}
