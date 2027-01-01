<?php

declare(strict_types=1);

namespace Leantime\Domain\Connector\Services;

use Illuminate\Cache\RateLimiter;
use Illuminate\Filesystem\FilesystemManager;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Domains\BaseService;
use Leantime\Core\Events\DispatchesEvents;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Audit\Repositories\Audit as AuditRepository;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Domain\Auth\Services\Auth as AuthService;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Repositories\FullExport as FullExportRepository;
use Leantime\Domain\Connector\Support\FullExportTables;
use Leantime\Domain\Connector\Support\WhenCutOff;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Users\Permissions\UsersPermissions;
use Leantime\Domain\Users\Repositories\Users as UserRepository;

/**
 * Writes everything in this Leantime into one ZIP: leantime.json and the uploaded files.
 * FullExportTables says what goes in. The file is complete before it is handed over; anything that
 * goes wrong is an exception.
 */
class FullExport extends BaseService
{
    use DispatchesEvents;

    /** Goes up when a file written before can't be read the same way anymore. */
    public const FORMAT_VERSION = 1;

    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    /** Seconds after which a temporary folder can't belong to a running export anymore. */
    private const LEFT_BEHIND_AFTER = 3600;

    /** @var array<int, string> Names by id, for the fields that point at a person. */
    private array $people = [];

    /** @var array<int, string> Names by id, for the fields that point at a project. */
    private array $projects = [];

    /** @var array<string, string>|null The stored statuses of the projects that have their own, by the key of the setting. */
    private ?array $ownStatuses = null;

    /** @var array<string, string> Where the uploaded files are on this server, by their path in the ZIP. */
    private array $uploads = [];

    /** @var array<int, string> Uploaded files that Leantime knows, but that aren't in its storage anymore. */
    private array $missing = [];

    public function __construct(
        private readonly FullExportRepository $repository,
        private readonly TicketRepository $ticketRepository,
        private readonly UserRepository $userRepository,
        private readonly RateLimiter $rateLimiter,
        private readonly FilesystemManager $storage,
        private readonly AuditRepository $audit,
        private readonly AppSettings $appSettings,
    ) {}

    /**
     * Makes the file to download, for admins and owners. The two permissions alone aren't enough: a role below an
     * admin can have them, and the file has everyone's private notes.
     *
     * @param  string  $password  The person's own password, asked again. Not checked when asksForPassword() is false.
     * @return array{name: string, type: string, file: resource} The file, at its start. It is removed when it is closed.
     *
     * @throws AuthorizationException When the person may not export.
     * @throws ValidationException When the password is wrong, or was wrong too often.
     */
    public function create(string $password): array
    {
        $this->authorize(ConnectorPermissions::MANAGE, forceGlobal: true);
        // The file has everyone's email address.
        $this->authorize(UsersPermissions::VIEW, forceGlobal: true);
        if (! self::isForAdmins()) {
            throw new AuthorizationException;
        }
        $this->confirmPassword($password);

        if (function_exists('set_time_limit')) {
            set_time_limit(300);
        }

        // What a server that was stopped or restarted couldn't remove.
        foreach (glob(sys_get_temp_dir().'/lt-full-export-*') ?: [] as $left) {
            // Another account of the server could have put a link here, to a folder with something else in it.
            if (! is_link($left) && (int) @filemtime($left) < time() - self::LEFT_BEHIND_AFTER) {
                self::remove($left);
            }
        }

        $folder = sys_get_temp_dir().'/lt-full-export-'.bin2hex(random_bytes(8));
        if (! mkdir($folder, 0700)) {
            throw new \RuntimeException('Could not make a temporary folder for the export.');
        }

        // PHP skips "finally" when the time or the memory runs out, but not this.
        new WhenCutOff(fn () => self::remove($folder));

        try {
            $this->repository->atOneMoment(fn () => $this->writeJson($folder));
            $file = $this->zip($folder);
        } finally {
            self::remove($folder);
        }

        $this->audit->storeEvent('connector.fullExport', '', 'export', 0, (int) $this->currentUserId());

        return ['name' => 'leantime-everything-'.dtHelper()->userNow()->format('Y-m-d').'.zip', 'type' => 'application/zip', 'file' => $file];
    }

    /** Whether the person is an admin or owner. The page asks too, so nobody else gets a button that doesn't work. */
    public static function isForAdmins(): bool
    {
        return AuthService::userIsAtLeast(Roles::$admin, true);
    }

    /** Removes a temporary folder; quietly, because it can be gone already or belong to another account of the server. */
    private static function remove(string $folder): void
    {
        foreach (glob($folder.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($folder);
    }

    /**
     * Whether the person has a password of their own to give. Accounts that single sign-on or LDAP
     * created have an empty one until the person sets it.
     */
    public function asksForPassword(): bool
    {
        $password = (string) ($this->currentUser()['password'] ?? '');

        return $password !== '' && ! password_verify('', $password);
    }

    /** Asks for the password again, so an open browser isn't enough to take everything. Five tries a minute. */
    private function confirmPassword(string $password): void
    {
        if (! $this->asksForPassword()) {
            return;
        }

        // With the address, because several Leantimes can share one cache.
        $attempts = 'connector.fullExport.'.BASE_URL.'.'.(int) $this->currentUserId();
        if ($this->rateLimiter->tooManyAttempts($attempts, 5)) {
            throw new ValidationException(['password' => ['notification.export_too_many_tries']]);
        }

        if (! password_verify($password, (string) $this->currentUser()['password'])) {
            $this->rateLimiter->hit($attempts, 60);

            throw new ValidationException(['password' => ['notification.export_wrong_password']]);
        }
        $this->rateLimiter->clear($attempts);
    }

    /** @return array<string, mixed> */
    private function currentUser(): array
    {
        return $this->userRepository->getUser((int) $this->currentUserId()) ?: throw new AuthorizationException;
    }

    /** Writes leantime.json row by row, so a large workspace doesn't have to fit into memory. */
    private function writeJson(string $folder): void
    {
        foreach ($this->repository->rows('zp_user', ['id', 'firstname', 'lastname']) as $person) {
            $this->people[(int) $person['id']] = trim($person['firstname'].' '.$person['lastname']);
        }
        foreach ($this->repository->rows('zp_projects', ['id', 'name']) as $project) {
            $this->projects[(int) $project['id']] = (string) $project['name'];
        }

        /** Plugins add their own tables here, in the shape of FullExportTables::TABLES. */
        $sections = self::dispatch_filter('tables', FullExportTables::TABLES);

        $json = fopen($folder.'/leantime.json', 'wb') ?: throw new \RuntimeException('Could not write the export file.');
        self::write($json, substr((string) json_encode([
            'format' => 'leantime-export',
            'formatVersion' => self::FORMAT_VERSION,
            'leantimeVersion' => $this->appSettings->appVersion,
            'databaseVersion' => $this->appSettings->dbVersion,
            'source' => BASE_URL,
            'created' => dtHelper()->dbNow()->format('Y-m-d\TH:i:s\Z'),
        ], self::JSON), 0, -1).",\n\"data\":{");

        $counts = [];
        $settingsLeftOut = 0;
        foreach ($sections as $name => $section) {
            self::write($json, ($counts === [] ? '' : ',')."\n".json_encode((string) $name, self::JSON).':[');
            $counts[$name] = 0;

            foreach ($this->repository->rows($section['table'], self::columns($section['fields'])) as $row) {
                if ($name === 'settings' && ! preg_match(FullExportTables::SETTINGS, (string) $row['key'])) {
                    $settingsLeftOut++;

                    continue;
                }
                self::write($json, ($counts[$name] === 0 ? "\n" : ",\n").json_encode($this->entry((string) $name, $section['fields'], $row, $folder), self::JSON));
                $counts[$name]++;
            }
            self::write($json, ']');
        }

        self::write($json, "\n},\n".substr((string) json_encode([
            'counts' => $counts,
            'notIncluded' => $this->notIncluded($sections) + ['settings' => $settingsLeftOut],
        ], self::JSON), 1));

        if (! fclose($json)) {
            throw new \RuntimeException('Could not write the export file.');
        }
    }

    /**
     * One row as it is written.
     *
     * @param  array<string, string>  $fields
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function entry(string $section, array $fields, array $row, string $folder): array
    {
        $entry = [];
        foreach ($fields as $name => $field) {
            [$kind, $column] = str_contains($field, ':') ? explode(':', $field, 2) : ['', $field];
            $value = $row[$column];

            if ($kind === 'person' || $kind === 'project') {
                $id = (int) $value > 0 ? (int) $value : null;
                $entry[$name.'Id'] = $id;
                $entry[$name] = ($kind === 'person' ? $this->people : $this->projects)[$id] ?? null;

                continue;
            }

            $entry[$name] = match ($kind) {
                'date' => self::date($value),
                'data' => self::data($value),
                default => $value,
            };
        }

        return match ($section) {
            'projects' => $entry + $this->statuses((int) $entry['id']),
            'files' => $entry + ['file' => $this->upload($entry, $folder)],
            // The login of an API key is part of the key.
            'people' => $entry['accountType'] === 'api' ? ['email' => null] + $entry : $entry,
            default => $entry,
        };
    }

    /**
     * A stored list, readable. Everything else stays as it is: a company can be called "1.50" or "null".
     */
    private static function data(mixed $value): mixed
    {
        $list = is_string($value) ? safe_unserialize($value, null) : null;

        return is_array($list) && json_encode($list, self::JSON & ~JSON_THROW_ON_ERROR) !== false ? $list : $value;
    }

    /**
     * The to-do statuses of a project; "status" of a to-do is the id. A project without its own ones has
     * those of every new project, in the language of the person who exports.
     *
     * @return array{ownStatuses: bool, statuses: array<int, array<string, mixed>>}
     */
    private function statuses(int $projectId): array
    {
        // All at once with the first project, instead of a query for each.
        $this->ownStatuses ??= $this->repository->storedStatuses();
        $stored = $this->ownStatuses['projectsettings.'.$projectId.'.ticketlabels'] ?? null;
        $statuses = [];
        foreach ($this->ticketRepository->readStateLabels($stored) as $id => $status) {
            $statuses[] = ['id' => $id] + $status;
        }

        return ['ownStatuses' => $stored !== null, 'statuses' => $statuses];
    }

    /**
     * Gets an uploaded file ready for the ZIP.
     *
     * @param  array<string, mixed>  $entry
     * @return string|null Its path in the ZIP; null when it isn't in the storage anymore.
     */
    private function upload(array $entry, string $folder): ?string
    {
        $stored = basename($entry['storedName'].'.'.$entry['extension']);
        if (isset($this->uploads['files/'.$stored])) {
            return 'files/'.$stored;
        }
        $disk = $this->storage->disk();
        $inZip = 'files/'.$stored;

        // Without an extension the dot is only there when uploads get a new name.
        if ((string) $entry['extension'] === '' && ! $disk->exists($stored)) {
            $stored = substr($stored, 0, -1);
        }
        // Without a stored name this would be the folder itself.
        if (trim($stored, '.') === '' || ! $disk->exists($stored)) {
            $this->missing[] = (string) $entry['name'];

            return null;
        }

        if ($this->storage->getDefaultDriver() === 'local') {
            $path = $disk->path($stored);
        } else {
            // The ZIP is written from files on this server, so a file in S3 is fetched first.
            $path = $folder.'/upload-'.count($this->uploads);
            $source = $disk->readStream($stored);
            if (! is_resource($source) || file_put_contents($path, $source) === false) {
                throw new \RuntimeException('Could not read an uploaded file for the export.');
            }
            fclose($source);
        }

        $this->uploads[$inZip] = $path;

        return $inZip;
    }

    /**
     * What isn't in the file, so nothing is missing without being named.
     *
     * @param  array<string, array{table: string, fields: array<string, string>, leftOut?: array<int, string>}>  $sections
     * @return array<string, mixed>
     */
    private function notIncluded(array $sections): array
    {
        $exported = array_column($sections, null, 'table');
        $rows = [];
        $fields = [];

        foreach ($this->repository->tables() as $table => $columns) {
            $leftOut = $this->repository->leftOutRows($table, all: ! isset($exported[$table]));
            if ($leftOut > 0) {
                $rows[$table] = $leftOut;
            }
            $unknown = isset($exported[$table]) ? array_diff($columns, self::columns($exported[$table]['fields']), $exported[$table]['leftOut'] ?? []) : [];
            if ($unknown !== []) {
                $fields[$table] = array_values($unknown);
            }
        }

        return [
            'always' => FullExportTables::NEVER_INCLUDED,
            'rowsByTable' => (object) $rows,
            'unknownFieldsByTable' => (object) $fields,
            'missingFiles' => $this->missing,
        ];
    }

    /**
     * Puts leantime.json and the uploaded files into one ZIP.
     *
     * @return resource
     */
    private function zip(string $folder)
    {
        $path = $folder.'/export.zip';
        $zip = new \ZipArchive;
        $complete = $zip->open($path, \ZipArchive::CREATE) === true && $zip->addFile($folder.'/leantime.json', 'leantime.json');
        foreach ($this->uploads as $name => $upload) {
            // Not compressed: photos, videos and PDFs hardly get smaller, and gigabytes of them take minutes.
            $complete = $complete && $zip->addFile($upload, $name) && $zip->setCompressionName($name, \ZipArchive::CM_STORE);
        }

        // close() reads and writes the files, so this is where a full disk shows. The open file stays
        // readable after the folder is gone.
        $file = $complete && $zip->close() ? fopen($path, 'rb') : false;

        return $file ?: throw new \RuntimeException('Could not write the export file.');
    }

    /**
     * The columns behind the fields.
     *
     * @param  array<string, string>  $fields
     * @return array<int, string>
     */
    private static function columns(array $fields): array
    {
        return array_values(array_map(fn (string $field): string => (string) preg_replace('/^[a-z]+:/', '', $field), $fields));
    }

    /** A stored date in UTC as 2027-01-04T09:00:00Z; null for none, also for MySQL's 0000-00-00. */
    private static function date(mixed $value): ?string
    {
        return preg_match('/^(?!0000)(\d{4}-\d\d-\d\d) (\d\d:\d\d:\d\d)/', (string) $value, $parts) === 1 ? $parts[1].'T'.$parts[2].'Z' : null;
    }

    /** @param  resource  $file */
    private static function write($file, string $text): void
    {
        if (fwrite($file, $text) !== strlen($text)) {
            throw new \RuntimeException('Could not write the export file.');
        }
    }
}
