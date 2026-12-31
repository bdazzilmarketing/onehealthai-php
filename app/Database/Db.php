<?php

namespace App\Database;

use InvalidArgumentException;
use PDO;
use Pdo\Mysql;
use Throwable;

/**
 * Database access for the application (port of src/lib/db.server.ts, now on
 * MariaDB/MySQL). Every query runs inside a transaction that first fixes who
 * is asking:
 *
 *   withUserContext($userId, $fn)  SET ROLE <prefix>_authenticated and records
 *                                  the user in app_context for this
 *                                  transaction. That role can use only the
 *                                  staff_read_* / staff_write_* views and a few
 *                                  procedures, and the views show and accept
 *                                  only the rows the original row-level
 *                                  security policies allowed that user.
 *   withServiceContext($fn)        SET ROLE <prefix>_service (trusted server
 *                                  work, full row access to the tables).
 *   withAuthContext($fn)           SET ROLE <prefix>_auth (sign-in tables only).
 *
 * The runtime login holds these roles but none is active by default (SET
 * DEFAULT ROLE NONE), so a query that runs outside these helpers has no
 * privileges and is refused; every helper ends with SET ROLE NONE. The user
 * record is written inside the transaction and removed before it commits, so
 * it never outlives the transaction (rolled back on error).
 */
final class Db
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /** @var \WeakMap<PDO, bool>|null */
    private static ?\WeakMap $mariaDb = null;

    /** @param \Closure(): PDO $pdo */
    public function __construct(private readonly \Closure $pdo, private readonly DbRoles $roles = new DbRoles) {}

    public static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::UUID, $value) === 1;
    }

    /**
     * @template T
     *
     * @param  callable(Tx): T  $fn
     * @return T
     */
    public function withUserContext(string $userId, callable $fn): mixed
    {
        if (! self::isUuid($userId)) {
            throw new InvalidArgumentException('withUserContext requires a user UUID');
        }

        return $this->transaction($this->roles->authenticated, function (PDO $pdo) use ($userId, $fn) {
            $tx = new Tx($pdo);
            $tx->call('app_set_user', [strtolower($userId)]);
            $result = $fn($tx);
            $tx->call('app_clear_user');

            return $result;
        });
    }

    /**
     * Trusted server work (full row access). Callers authorize first.
     *
     * @template T
     *
     * @param  callable(Tx): T  $fn
     * @return T
     */
    public function withServiceContext(callable $fn): mixed
    {
        return $this->transaction($this->roles->service, fn (PDO $pdo) => $fn(new Tx($pdo)));
    }

    /**
     * The authentication tables (sessions, credentials, link tokens, two-step
     * secrets, rate limits) as the auth role, which can touch those tables and
     * nothing else. Only App\Auth uses this.
     *
     * @template T
     *
     * @param  callable(Tx): T  $fn
     * @return T
     */
    public function withAuthContext(callable $fn): mixed
    {
        return $this->transaction($this->roles->auth, fn (PDO $pdo) => $fn(new Tx($pdo)));
    }

    /** The database's own message for a failed statement (what SIGNAL said), without driver decoration. */
    public static function errorMessage(Throwable $error): string
    {
        $text = $error instanceof \PDOException && is_string($error->errorInfo[2] ?? null) ? $error->errorInfo[2] : $error->getMessage();

        return preg_replace('/^SQLSTATE\[[0-9A-Z]{5}\]: [^:]+: \d+ /', '', $text);
    }

    /**
     * The five-character SQLSTATE of a failed statement, or null. MariaDB and
     * MySQL report every integrity error as 23000 and access errors as 42000;
     * these are mapped to the PostgreSQL codes the application checks
     * (23505 unique, 23503 foreign key, 23502 not null, 23514 check, 42501
     * insufficient privilege).
     */
    public static function errorCode(Throwable $error): ?string
    {
        if (! $error instanceof \PDOException) {
            return null;
        }
        $state = is_string($error->errorInfo[0] ?? null) ? $error->errorInfo[0] : null;

        return match ((int) ($error->errorInfo[1] ?? 0)) {
            1062, 1586 => '23505',
            1451, 1452, 1216, 1217 => '23503',
            1048, 1364 => '23502',
            3819, 4025 => '23514',
            1142, 1143, 1227, 1370, 1044 => '42501',
            default => $state,
        };
    }

    /** True for MariaDB, false for MySQL. */
    public static function isMariaDb(PDO $pdo): bool
    {
        self::$mariaDb ??= new \WeakMap;

        return self::$mariaDb[$pdo] ??= str_contains((string) $pdo->query('select version()')->fetchColumn(), 'MariaDB');
    }

    /**
     * A connection with the session settings every query relies on: UTC
     * timestamps, READ COMMITTED (PostgreSQL's default), strict mode, real
     * prepared statements, and UPDATE row counts that count matched rows.
     */
    public static function connectPdo(string $host, int $port, string $database, string $user, string $password): PDO
    {
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            (PHP_VERSION_ID >= 80400 ? Mysql::ATTR_FOUND_ROWS : PDO::MYSQL_ATTR_FOUND_ROWS) => true,
        ];
        // TLS with the same CA as the runtime connection (MYSQL_ATTR_SSL_CA).
        $sslCa = PHP_VERSION_ID >= 80400 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA;
        $ca = app()->bound('config') ? (config('database.connections.onehealth.options') ?? [])[$sslCa] ?? null : null;
        if (is_string($ca) && $ca !== '') {
            $options[$sslCa] = $ca;
        }
        $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $database), $user, $password, $options);
        self::configureSession($pdo);

        return $pdo;
    }

    public static function configureSession(PDO $pdo): void
    {
        $pdo->exec("SET time_zone = '+00:00', sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }

    private function transaction(string $role, callable $fn): mixed
    {
        $pdo = ($this->pdo)();
        if ($pdo->inTransaction()) {
            throw new \LogicException('Database contexts cannot be nested');
        }
        $pdo->exec("SET ROLE `{$role}`");
        try {
            $pdo->beginTransaction();
            try {
                $result = $fn($pdo);
                $pdo->commit();

                return $result;
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $error;
            }
        } finally {
            $pdo->exec('SET ROLE NONE');
        }
    }
}
