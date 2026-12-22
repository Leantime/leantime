<?php

namespace Leantime\Domain\Install\Services;

use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Log;

/**
 * Tells the installer whether Leantime can use its database, and if not, which setting to look at.
 *
 * Not part of the JSON-RPC surface. The answer is shown before anyone can sign in, so it is only
 * one of the kinds below. The error itself, which names the host, user and database, goes to the log.
 */
class DatabaseCheck
{
    /** No answer from the database: wrong host or port, not running, or restarting. */
    public const UNREACHABLE = 'unreachable';

    /** The database answered, but refused the user name or password. */
    public const SIGN_IN = 'sign_in';

    /** The database server answered, but the database isn't there or this user can't open it. */
    public const MISSING = 'missing';

    /** MySQL/MariaDB error codes that mean the user name or password was refused. */
    private const MYSQL_SIGN_IN = [1045, 1524, 1698, 2054, 2061];

    /**
     * MySQL/MariaDB: "Unknown database" and "Access denied to database". A user without rights gets
     * the second one for a database that doesn't exist, too, so they are one kind.
     */
    private const MYSQL_MISSING = [1044, 1049];

    public function __construct(private DatabaseManager $db) {}

    /**
     * The kind of problem with the database connection, or null when it works.
     */
    public function problem(): ?string
    {
        try {
            $this->db->connection()->select('select 1');

            return null;
        } catch (\Throwable $e) {
            Log::error('The installer can\'t use the database: '.$e->getMessage());

            return self::kindOf($e);
        }
    }

    /**
     * Sorts a connection error into one of the kinds. Anything unknown counts as unreachable.
     */
    public static function kindOf(\Throwable $error): string
    {
        // Laravel wraps the driver's error, so look at the innermost one.
        while ($error->getPrevious() !== null) {
            $error = $error->getPrevious();
        }

        $code = $error instanceof \PDOException && isset($error->errorInfo[1])
            ? (int) $error->errorInfo[1]
            : (int) $error->getCode();

        if (in_array($code, self::MYSQL_SIGN_IN, true)) {
            return self::SIGN_IN;
        }

        if (in_array($code, self::MYSQL_MISSING, true)) {
            return self::MISSING;
        }

        // PostgreSQL reports every connection error under one code; only the text tells them apart.
        $message = $error->getMessage();

        if (str_contains($message, 'authentication failed') || preg_match('/role ".*" does not exist/', $message) === 1) {
            return self::SIGN_IN;
        }

        if (preg_match('/database ".*" does not exist|permission denied for database/', $message) === 1) {
            return self::MISSING;
        }

        return self::UNREACHABLE;
    }
}
