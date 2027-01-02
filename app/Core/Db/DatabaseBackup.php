<?php

namespace Leantime\Core\Db;

use Illuminate\Support\Facades\DB;
use Leantime\Core\Configuration\Environment;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Backs up a MySQL or MariaDB database into one .sql file, with the server's own backup tool.
 *
 * MySQL's and MariaDB's tools share a name (`mysqldump`) but not all their options, so the options
 * depend on which one is installed. A backup only counts when the tool finished and wrote its
 * closing line. Until then it has a temporary name, so a failed try never leaves something that
 * looks like a backup, and never replaces an earlier one.
 */
class DatabaseBackup
{
    /** Both tools end a complete backup with this line. */
    private const LAST_LINE = '-- Dump completed';

    public function __construct(private readonly Environment $config) {}

    /**
     * Makes the backup.
     *
     * @return string The path of the file.
     *
     * @throws \RuntimeException When there is no usable backup. The message says why.
     */
    public function create(): string
    {
        $connection = $this->connection();

        if (! in_array($connection['driver'] ?? '', ['mysql', 'mariadb'], true)) {
            throw new \RuntimeException('This command only backs up MySQL and MariaDB. Back up PostgreSQL with pg_dump.');
        }

        $folder = $this->folder();
        // Its own name, so two backups at the same time don't write into one file.
        $unfinished = $folder.'/unfinished_'.uniqid('', true).'.part';
        $optionFile = null;

        try {
            $tool = $this->tool();
            $optionFile = $this->writeOptionFile($connection, $this->isMariaDb($tool));

            $process = $this->process($this->command($tool, $optionFile, $unfinished, (string) $connection['database']));
            $process->run();

            if (! $process->isSuccessful()) {
                throw new \RuntimeException(self::reason($process->getErrorOutput()));
            }

            if (! self::isComplete($unfinished)) {
                throw new \RuntimeException('The backup file is empty or cut off. '.self::reason($process->getErrorOutput()));
            }

            $target = self::freeName($folder, (string) $connection['database']);

            if (! rename($unfinished, $target)) {
                throw new \RuntimeException('The finished backup couldn\'t be saved as '.$target.'.');
            }

            return $target;
        } finally {
            foreach ([$optionFile, $unfinished] as $temporaryFile) {
                if ($temporaryFile !== null && is_file($temporaryFile)) {
                    unlink($temporaryFile);
                }
            }
        }
    }

    /**
     * The settings of the connection Leantime itself uses, also when they come from LEAN_DB_URL.
     *
     * @return array<string, mixed>
     */
    protected function connection(): array
    {
        return (array) DB::connection()->getConfig();
    }

    /**
     * Whether some tables use an engine that can't show one moment in time (MyISAM or Aria, on
     * installs that started years ago).
     */
    protected function hasTablesToLock(): bool
    {
        return DB::table('information_schema.tables')
            ->whereRaw('table_schema = database()')
            ->where('table_type', 'BASE TABLE')
            ->where('engine', '!=', 'InnoDB')
            ->exists();
    }

    /**
     * @param  list<string>  $command
     */
    protected function process(array $command): Process
    {
        // No time limit: a large database takes as long as it takes.
        return new Process($command, timeout: null);
    }

    /**
     * The backup tool on this server.
     */
    protected function tool(): string
    {
        $finder = new ExecutableFinder;
        $tool = $finder->find('mysqldump') ?? $finder->find('mariadb-dump');

        if ($tool === null) {
            throw new \RuntimeException('The backup tool isn\'t installed on this server. Install the MySQL or MariaDB client tools (mysqldump or mariadb-dump).');
        }

        return $tool;
    }

    private function isMariaDb(string $tool): bool
    {
        $process = $this->process([$tool, '--version']);
        $process->run();

        return stripos($process->getOutput(), 'mariadb') !== false;
    }

    /**
     * @return list<string>
     */
    private function command(string $tool, string $optionFile, string $file, string $database): array
    {
        return [
            $tool,
            // Has to be the first option. Only this file: the server's own option files can have
            // another user or host in them.
            '--defaults-file='.$optionFile,
            // Without it, there is no closing line to check.
            '--comments',
            // The character set Leantime stores text in, emoji included.
            '--default-character-set=utf8mb4',
            // One moment in time, without locking people out while it runs. Older table engines
            // can't do that, so those are locked.
            $this->hasTablesToLock() ? '--lock-tables' : '--single-transaction',
            // Reading tablespaces needs a right that Leantime's database user usually lacks.
            '--no-tablespaces',
            '--result-file='.$file,
            $database,
        ];
    }

    /**
     * Writes how to connect into a temporary file for the tool, so any value works, whatever
     * characters it has.
     *
     * @param  array<string, mixed>  $connection
     */
    private function writeOptionFile(array $connection, bool $isMariaDb): string
    {
        $content = self::optionFile($connection, $isMariaDb);
        $file = tempnam(sys_get_temp_dir(), 'ltb');

        if ($file === false || file_put_contents($file, $content) !== strlen($content)) {
            if ($file !== false) {
                unlink($file);
            }

            throw new \RuntimeException('Couldn\'t write a temporary file to '.sys_get_temp_dir().'.');
        }

        return $file;
    }

    /**
     * The content of the tool's option file.
     *
     * @param  array<string, mixed>  $connection
     */
    public static function optionFile(array $connection, bool $isMariaDb): string
    {
        $options = [
            'user' => $connection['username'] ?? '',
            'password' => $connection['password'] ?? '',
        ];

        $host = (string) ($connection['host'] ?? '');
        $socket = (string) ($connection['unix_socket'] ?? '');
        if ($socket === '' && $host === 'localhost') {
            // For "localhost", PHP uses its own socket. The tool may look for another one.
            $socket = (string) ini_get('pdo_mysql.default_socket');
            $socket = file_exists($socket) ? $socket : '';
        }

        if ($socket !== '') {
            $options['socket'] = $socket;
        } else {
            $options['host'] = $host === 'localhost' ? '127.0.0.1' : $host;
            $options['port'] = $connection['port'] ?? 3306;
        }

        $pdoOptions = (array) ($connection['options'] ?? []);
        foreach (['ssl-ca' => 'MYSQL_ATTR_SSL_CA', 'ssl-cert' => 'MYSQL_ATTR_SSL_CERT', 'ssl-key' => 'MYSQL_ATTR_SSL_KEY'] as $option => $constant) {
            $value = defined('PDO::'.$constant) ? ($pdoOptions[constant('PDO::'.$constant)] ?? '') : '';
            if ($value !== '') {
                $options[$option] = $value;
            }
        }

        $lines = ['[client]'];
        foreach ($options as $option => $value) {
            // The tool reads these as special inside a quoted value.
            $lines[] = $option.'="'.addcslashes((string) $value, "\\\"\n\r\t").'"';
        }

        $checksCertificate = defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')
            && ! empty($pdoOptions[\PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT]);

        // Checks the server's certificate when Leantime's own connection does. MariaDB's tool would
        // otherwise always check, and turn down the one MySQL makes for itself.
        if ($checksCertificate) {
            $lines[] = $isMariaDb ? 'ssl-verify-server-cert' : 'ssl-mode=VERIFY_IDENTITY';
        } elseif ($isMariaDb) {
            $lines[] = 'skip-ssl-verify-server-cert';
        }

        if (! $isMariaDb) {
            $lines[] = '';
            $lines[] = '[mysqldump]';
            // "loose": older versions don't know these. The first asks for something MariaDB and
            // MySQL 5.7 servers don't have. The second lets the backup go back into the same server.
            $lines[] = 'loose-column-statistics=0';
            $lines[] = 'loose-set-gtid-purged=OFF';
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * The backup folder, made when it isn't there yet.
     */
    private function folder(): string
    {
        $folder = APP_ROOT.'/'.trim($this->config->dbBackupPath, '/');

        if (! is_dir($folder) && ! @mkdir($folder, 0755, true) && ! is_dir($folder)) {
            throw new \RuntimeException('The backup folder '.$folder.' doesn\'t exist and couldn\'t be made.');
        }

        if (! is_writable($folder)) {
            throw new \RuntimeException('Leantime can\'t write to the backup folder '.$folder.'.');
        }

        return $folder;
    }

    /**
     * The name for a finished backup: one a day, and with the time added when there is one already,
     * so a second try never replaces the backup from before.
     */
    private static function freeName(string $folder, string $database): string
    {
        $name = $folder.'/'.str_replace('/', '_', $database).'_'.date('Y-m-d');

        return is_file($name.'.sql') ? $name.'_'.date('His').'.sql' : $name.'.sql';
    }

    /**
     * Whether the file is a whole backup: not empty, and with the closing line.
     */
    public static function isComplete(string $file): bool
    {
        clearstatcache(true, $file);
        $size = is_file($file) ? (int) filesize($file) : 0;
        if ($size === 0) {
            return false;
        }

        $end = file_get_contents($file, false, null, max(0, $size - 1024));

        if ($end === false) {
            return false;
        }

        $lines = explode("\n", rtrim($end));

        return str_starts_with((string) end($lines), self::LAST_LINE);
    }

    /**
     * What the tool said went wrong, without its note about its own name.
     */
    public static function reason(string $errorOutput): string
    {
        $lines = array_filter(
            array_map(trim(...), explode("\n", $errorOutput)),
            fn (string $line): bool => $line !== '' && ! str_contains($line, 'Deprecated program name')
        );

        return $lines === [] ? 'The backup tool stopped without saying why.' : implode("\n", $lines);
    }
}
