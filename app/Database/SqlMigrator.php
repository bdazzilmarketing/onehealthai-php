<?php

namespace App\Database;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Applies database/mysql/migrations/*.sql in name order as the migration
 * login, which owns (defines) every table, view and procedure. Applied files
 * are recorded with their SHA-256; editing an applied file stops the run.
 *
 * MariaDB and MySQL commit every CREATE/ALTER/GRANT at once, so a file cannot
 * be rolled back as a whole the way PostgreSQL did: a failing file stops the
 * run and is not recorded, and the statements before the failure stay. Take a
 * backup before migrating a database that holds data.
 *
 * The runner fills in a few placeholders (see the header of 0001_schema.sql
 * and 0003_grants.sql) and understands the mysql client's DELIMITER lines.
 */
final class SqlMigrator
{
    private const LOCK = 'onehealth_migrate';

    /** @return list<array{name: string, body: string, sha256: string}> */
    public static function readMigrations(string $dir): array
    {
        $names = array_values(array_filter(scandir($dir) ?: [], fn ($name) => str_ends_with($name, '.sql')));
        sort($names, SORT_STRING);

        return array_map(function ($name) use ($dir) {
            $body = file_get_contents($dir.'/'.$name);

            return ['name' => $name, 'body' => $body, 'sha256' => hash('sha256', $body)];
        }, $names);
    }

    /**
     * @param  callable(string): void|null  $log
     * @return array{applied: list<string>, skipped: list<string>}
     */
    public static function migrate(PDO $pdo, string $dir, DbRoles $roles, ?callable $log = null): array
    {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $files = self::readMigrations($dir);
        $result = ['applied' => [], 'skipped' => []];
        // Session lock: a second runner waits instead of interleaving files.
        if ((int) $pdo->query("select get_lock('".self::LOCK."', 600)")->fetchColumn() !== 1) {
            throw new RuntimeException('Another migration run holds the lock');
        }
        try {
            $pdo->exec('
                CREATE TABLE IF NOT EXISTS onehealth_schema_migrations (
                  name VARCHAR(255) NOT NULL PRIMARY KEY,
                  sha256 CHAR(64) NOT NULL,
                  applied_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $known = $pdo->query('select name, sha256 from onehealth_schema_migrations')->fetchAll(PDO::FETCH_KEY_PAIR);
            $present = array_column($files, 'name');
            foreach (array_keys($known) as $name) {
                if (! in_array($name, $present, true)) {
                    throw new RuntimeException("Applied migration {$name} is missing from {$dir}");
                }
            }
            $placeholders = self::placeholders($pdo, $roles);
            foreach ($files as $file) {
                if (array_key_exists($file['name'], $known)) {
                    if ($known[$file['name']] !== $file['sha256']) {
                        throw new RuntimeException("Applied migration {$file['name']} was modified (checksum mismatch)");
                    }
                    $result['skipped'][] = $file['name'];

                    continue;
                }
                try {
                    foreach (self::statements(strtr($file['body'], $placeholders)) as $statement) {
                        // query() + closeCursor(): a statement that answers rows must not block the next one.
                        $pdo->query($statement)->closeCursor();
                    }
                    $insert = $pdo->prepare('insert into onehealth_schema_migrations (name, sha256) values (?, ?)');
                    $insert->execute([$file['name'], $file['sha256']]);
                } catch (Throwable $error) {
                    throw new RuntimeException("Migration {$file['name']} failed: ".Db::errorMessage($error), 0, $error);
                }
                $result['applied'][] = $file['name'];
                if ($log) {
                    $log("applied {$file['name']}");
                }
            }

            return $result;
        } finally {
            try {
                $pdo->query("select release_lock('".self::LOCK."')");
            } catch (Throwable) {
            }
        }
    }

    /** @return array<string, string> */
    public static function placeholders(PDO $pdo, DbRoles $roles): array
    {
        // Binary, no-pad: byte order and exact comparison, as PostgreSQL text
        // in the C locale ('a' and 'a ' differ).
        $collation = Db::isMariaDb($pdo) ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin';
        $uuid = "LOWER(CONCAT(HEX(RANDOM_BYTES(4)), '-', HEX(RANDOM_BYTES(2)), '-4', SUBSTR(HEX(RANDOM_BYTES(2)), 2), '-', "
            ."HEX(8 | (ASCII(RANDOM_BYTES(1)) & 3)), SUBSTR(HEX(RANDOM_BYTES(2)), 2), '-', HEX(RANDOM_BYTES(6))))";

        return [
            '{{uuid}}' => 'CHAR(36) CHARACTER SET ascii COLLATE ascii_general_ci',
            '{{uuid_default}}' => "DEFAULT ({$uuid})",
            '{{collation}}' => $collation,
            '{{table}}' => "ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE={$collation}",
            '{{role_service}}' => "'{$roles->service}'",
            '{{role_authenticated}}' => "'{$roles->authenticated}'",
            '{{role_auth}}' => "'{$roles->auth}'",
            '{{login_app}}' => $roles->quotedLogin(),
        ];
    }

    /**
     * Splits a script into statements like the mysql client: on the current
     * delimiter outside quotes and comments, with DELIMITER lines changing it.
     *
     * @return list<string>
     */
    public static function statements(string $sql): array
    {
        $out = [];
        $delimiter = ';';
        $current = '';
        $length = strlen($sql);
        $i = 0;
        $lineStart = true;
        while ($i < $length) {
            if ($lineStart && preg_match('/\G[ \t]*DELIMITER[ \t]+(\S+)[ \t]*(\r?\n|$)/Ai', $sql, $m, 0, $i)) {
                $delimiter = $m[1];
                $i += strlen($m[0]);

                continue;
            }
            $char = $sql[$i];
            $lineStart = false;
            if ($char === '-' && substr($sql, $i, 3) === '-- ' || $char === '#') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end;

                continue;
            }
            if ($char === '/' && ($sql[$i + 1] ?? '') === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $length : $end + 2;

                continue;
            }
            if ($char === "'" || $char === '"' || $char === '`') {
                $j = $i + 1;
                while ($j < $length) {
                    if ($sql[$j] === '\\' && $char !== '`') {
                        $j += 2;

                        continue;
                    }
                    if ($sql[$j] === $char) {
                        if (($sql[$j + 1] ?? '') === $char) {
                            $j += 2;

                            continue;
                        }
                        break;
                    }
                    $j++;
                }
                $current .= substr($sql, $i, $j - $i + 1);
                $i = $j + 1;

                continue;
            }
            if (substr($sql, $i, strlen($delimiter)) === $delimiter) {
                if (trim($current) !== '') {
                    $out[] = trim($current);
                }
                $current = '';
                $i += strlen($delimiter);

                continue;
            }
            if ($char === "\n") {
                $lineStart = true;
            }
            $current .= $char;
            $i++;
        }
        if (trim($current) !== '') {
            $out[] = trim($current);
        }

        return $out;
    }

    /** PDO for a mysql:// or mariadb:// URL (the migration login, never the runtime login). */
    public static function connect(string $url): PDO
    {
        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['host'], $parts['path']) || ! in_array($parts['scheme'] ?? '', ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('Invalid database URL (expected mysql://user:password@host:port/database)');
        }

        return Db::connectPdo(
            $parts['host'], (int) ($parts['port'] ?? 3306), ltrim(urldecode($parts['path']), '/'),
            urldecode($parts['user'] ?? ''), urldecode($parts['pass'] ?? ''),
        );
    }
}
