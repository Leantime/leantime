<?php

namespace Leantime\Core\Db;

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

    public function __construct(private Environment $config) {}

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
     * The settings of the connection Leantime itself uses.
     *
     * @return array<string, mixed>
     */
    protected function connection(): array
    {
        return (array) config('database.connections.'.config('database.default'));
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
            // Has to be the first option.
            '--defaults-extra-file='.$optionFile,
            // Without it, there is no closing line to check.
            '--comments',
            // The character set Leantime stores text in, emoji included.
            '--default-character-set=utf8mb4',
            // One moment in time, without locking people out while it runs.
            '--single-transaction',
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
        $file = tempnam(sys_get_temp_dir(), 'ltb');
        if ($file === false || file_put_contents($file, self::optionFile($connection, $isMariaDb)) === false) {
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

        if (! empty($connection['unix_socket'])) {
            $options['socket'] = $connection['unix_socket'];
        } else {
            // "localhost" would make the tool look for a socket instead of the port.
            $options['host'] = ($connection['host'] ?? '') === 'localhost' ? '127.0.0.1' : ($connection['host'] ?? '');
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

        if ($isMariaDb && ! $checksCertificate) {
            // MariaDB's tool turns down the certificate MySQL makes for itself, which Leantime's
            // own connection accepts unless it's set to check.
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
            array_map('trim', explode("\n", $errorOutput)),
            fn (string $line): bool => $line !== '' && ! str_contains($line, 'Deprecated program name')
        );

        return $lines === [] ? 'The backup tool stopped without saying why.' : implode("\n", $lines);
    }
}
