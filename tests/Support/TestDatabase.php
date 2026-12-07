<?php

namespace Tests\Support;

use App\Auth\Crypto;
use App\Database\Db;
use App\Database\DbRoles;
use App\Database\Provisioning;
use App\Database\SqlMigrator;
use PDO;

/**
 * Throwaway database for tests on a running MariaDB (or MySQL) server: a new
 * database, its own roles, migration login and runtime login (provisioned
 * with the real App\Database\Provisioning statements), the migrations applied
 * as the migration login, which is not an administrator. stop() drops all of
 * it.
 *
 * Server: ONEHEALTH_TEST_DB_URL, an administrator URL without a database,
 * default mysql://root:root@127.0.0.1:3309 (for example
 * `docker run -d -p 127.0.0.1:3309:3306 -e MARIADB_ROOT_PASSWORD=root mariadb:10.11`).
 */
final class TestDatabase
{
    public string $appUrl;

    public string $migratorUrl;

    public string $appLogin;

    public string $migratorLogin;

    public string $database;

    public DbRoles $roles;

    private PDO $admin;

    private bool $started = false;

    public function __construct(string $suffix)
    {
        $root = parse_url(getenv('ONEHEALTH_TEST_DB_URL') ?: 'mysql://root:root@127.0.0.1:3309');
        $host = $root['host'];
        $port = (int) ($root['port'] ?? 3306);
        $this->admin = new PDO("mysql:host={$host};port={$port}", urldecode($root['user'] ?? 'root'), urldecode($root['pass'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        $prefix = 'oht_'.substr(preg_replace('/[^a-z0-9]/', '', strtolower($suffix)), 0, 7).'_'.bin2hex(random_bytes(3));
        $this->database = $prefix;
        $this->migratorLogin = "{$prefix}_own";
        $this->appLogin = "{$prefix}_app";
        $this->roles = new DbRoles($prefix, $this->appLogin, '%');

        $this->started = true;
        $this->admin->exec("CREATE DATABASE `{$this->database}`");
        $this->admin->exec("CREATE USER '{$this->migratorLogin}'@'%' IDENTIFIED BY 'migrator'");
        foreach (Provisioning::statements(Db::isMariaDb($this->admin), $this->database, $this->roles, $this->migratorLogin, '%', 'app') as $statement) {
            $this->admin->exec($statement);
        }

        $this->migratorUrl = "mysql://{$this->migratorLogin}:migrator@{$host}:{$port}/{$this->database}";
        $this->appUrl = "mysql://{$this->appLogin}:app@{$host}:{$port}/{$this->database}";
    }

    public static function migrationsDir(): string
    {
        return dirname(__DIR__, 2).'/database/mysql/migrations';
    }

    /** Applies the migrations as the migration login. */
    public function install(): array
    {
        return SqlMigrator::migrate($this->connect($this->migratorUrl), self::migrationsDir(), $this->roles);
    }

    public function connect(string $url): PDO
    {
        return SqlMigrator::connect($url);
    }

    /** Db on a fresh runtime-login connection (or the given one). */
    public function db(?PDO $pdo = null): Db
    {
        $pdo ??= $this->connect($this->appUrl);

        return new Db(fn () => $pdo, $this->roles);
    }

    /**
     * Inserts one row as the given connection (usually the migration login)
     * and answers its id, as INSERT ... RETURNING id did: generates the id
     * when the row has none, fills the hidden sub_lab_key of parameter_groups,
     * and takes PostgreSQL's 't'/'f' for booleans.
     */
    public static function insert(PDO $pdo, string $table, array $row): string
    {
        if (! in_array($table, ['settings', 'ai_global_usage', 'ai_rate_buckets', 'email_deliveries', 'auth_rate_limits', 'ai_quota_settings'], true) && ! array_key_exists('id', $row)) {
            $row = ['id' => Crypto::uuid()] + $row;
        }
        if ($table === 'parameter_groups') {
            $row['sub_lab_key'] = $row['sub_lab_id'] ?? '00000000-0000-0000-0000-000000000000';
        }
        $row = array_map(fn ($value) => match ($value) {
            't', true => 1,
            'f', false => 0,
            default => $value,
        }, $row);
        $columns = implode(', ', array_map(fn (string $name) => "`{$name}`", array_keys($row)));
        $marks = implode(', ', array_fill(0, count($row), '?'));
        $pdo->prepare("insert into `{$table}` ({$columns}) values ({$marks})")->execute(array_values($row));

        return (string) ($row['id'] ?? $row['key'] ?? '');
    }

    /** SHOW GRANTS for a role or login, read as the server administrator. */
    public function grants(string $grantee): array
    {
        return $this->admin->query("show grants for {$grantee}")->fetchAll(PDO::FETCH_COLUMN);
    }

    /** A runtime-login connection with one runtime role active ('service', 'authenticated' or 'auth'), as Db would set it. */
    public function asRole(string $role): PDO
    {
        $pdo = $this->connect($this->appUrl);
        $pdo->exec('SET ROLE `'.$this->roles->{$role}.'`');

        return $pdo;
    }

    /** Laravel configuration that points the application at this database. */
    public function config(): array
    {
        return [
            'database.connections.onehealth.url' => $this->appUrl,
            'onehealth.env.DB_ROLE_PREFIX' => $this->database,
        ];
    }

    public function stop(): void
    {
        if (! $this->started) {
            return;
        }
        $this->started = false;
        $this->admin->exec("DROP DATABASE IF EXISTS `{$this->database}`");
        foreach (["'{$this->migratorLogin}'@'%'", $this->roles->quotedLogin()] as $user) {
            $this->admin->exec("DROP USER IF EXISTS {$user}");
        }
        foreach ([$this->roles->service, $this->roles->authenticated, $this->roles->auth] as $role) {
            $this->admin->exec("DROP ROLE IF EXISTS `{$role}`");
        }
    }

    public function __destruct()
    {
        try {
            $this->stop();
        } catch (\Throwable) {
        }
    }
}
