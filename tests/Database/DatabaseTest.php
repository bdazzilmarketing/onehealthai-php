<?php

namespace Tests\Database;

use App\Database\Db;
use App\Database\SqlMigrator;
use App\Database\Tx;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

/**
 * Port of src/lib/db.server.test.ts: the SQL schema, the grants and the
 * per-transaction user context, on a real MariaDB (or MySQL) server. The
 * policy-by-policy checks are in SecurityPolicyTest.
 */
final class DatabaseTest extends TestCase
{
    private static TestDatabase $database;

    private static Db $db;

    private static string $admin;

    private static string $superOnly;

    private static string $auditor;

    private static string $plain;

    public static function setUpBeforeClass(): void
    {
        self::$database = new TestDatabase('test');
        $result = self::$database->install();
        self::assertSame(['0001_schema.sql', '0002_access.sql', '0003_grants.sql', '0004_seed_config.sql', '0005_sales_role.sql'], $result['applied']);

        self::$db = self::$database->db();
        [self::$admin, self::$superOnly, self::$auditor, self::$plain] = [self::uuid(), self::uuid(), self::uuid(), self::uuid()];
        self::$db->withServiceContext(function (Tx $tx) {
            foreach ([[self::$admin, 'admin'], [self::$superOnly, 'super_admin'], [self::$auditor, 'security_auditor'], [self::$plain, null]] as [$id, $role]) {
                $tx->execute('insert into auth_users (id, email) values (?, ?)', [$id, "{$id}@example.test"]);
                $tx->execute('insert into profiles (id, email) values (?, ?)', [$id, "{$id}@example.test"]);
                if ($role) {
                    $tx->execute('insert into user_roles (user_id, role) values (?, ?)', [$id, $role]);
                }
            }
        });
    }

    public static function tearDownAfterClass(): void
    {
        self::$database->stop();
    }

    private static function uuid(): string
    {
        $hex = bin2hex(random_bytes(16));
        $hex[12] = '4';
        $hex[16] = '89ab'[random_int(0, 3)];

        return vsprintf('%s-%s-%s-%s-%s', [substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20)]);
    }

    private function migrator(): PDO
    {
        return self::$database->connect(self::$database->migratorUrl);
    }

    private function copyMigrations(): string
    {
        $copy = sys_get_temp_dir().'/onehealth-migrations-'.bin2hex(random_bytes(4));
        mkdir($copy);
        foreach (glob(TestDatabase::migrationsDir().'/*.sql') as $file) {
            copy($file, $copy.'/'.basename($file));
        }

        return $copy;
    }

    private function removeDir(string $dir): void
    {
        array_map('unlink', glob($dir.'/*'));
        rmdir($dir);
    }

    private function assertThrows(string $message, callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $error) {
            $this->assertStringContainsString($message, $error->getMessage());

            return;
        }
        $this->fail("Expected an error containing \"{$message}\"");
    }

    /** CURRENT_ROLE() as one name: MySQL answers `name`@`%`, MariaDB name; no role is NONE or NULL. */
    private static function currentRole(PDO|Tx $sql): string
    {
        $role = $sql instanceof Tx ? $sql->value('select current_role()') : $sql->query('select current_role()')->fetchColumn();

        return $role === null || $role === 'NONE' ? 'none' : preg_replace('/^`([^`]+)`@`[^`]*`$/', '$1', $role);
    }

    /** @return list<string> */
    private static function grants(string $grantee): array
    {
        return self::$database->grants($grantee);
    }

    // --- migration runner ---------------------------------------------------

    public function test_the_postgresql_reference_migrations_are_byte_identical_to_the_original_application(): void
    {
        // SHA-256 of db/migrations in bdazzilmarketing/onehealthai@migration/portable (ab38afe),
        // kept unchanged in database/postgres-original for the security mapping.
        $expected = json_decode(file_get_contents(__DIR__.'/original-migrations.sha256.json'), true);
        $actual = array_column(SqlMigrator::readMigrations(dirname(__DIR__, 2).'/database/postgres-original/migrations'), 'sha256', 'name');
        $this->assertSame($expected, $actual);
    }

    public function test_rerun_is_a_noop(): void
    {
        $result = SqlMigrator::migrate($this->migrator(), TestDatabase::migrationsDir(), self::$database->roles);
        $this->assertSame([], $result['applied']);
        $this->assertSame(['0001_schema.sql', '0002_access.sql', '0003_grants.sql', '0004_seed_config.sql', '0005_sales_role.sql'], $result['skipped']);
    }

    public function test_refuses_an_applied_migration_that_was_edited_or_removed(): void
    {
        $copy = $this->copyMigrations();
        try {
            file_put_contents($copy.'/0003_grants.sql', "\n-- edited\n", FILE_APPEND);
            $this->assertThrows('0003_grants.sql was modified', fn () => SqlMigrator::migrate($this->migrator(), $copy, self::$database->roles));
            unlink($copy.'/0003_grants.sql');
            $this->assertThrows('0003_grants.sql is missing', fn () => SqlMigrator::migrate($this->migrator(), $copy, self::$database->roles));
        } finally {
            $this->removeDir($copy);
        }
    }

    public function test_does_not_record_a_failing_migration(): void
    {
        $copy = $this->copyMigrations();
        try {
            file_put_contents($copy.'/9999_broken.sql', "SELECT 1;\nSIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'broken on purpose';\n");
            try {
                SqlMigrator::migrate($this->migrator(), $copy, self::$database->roles);
                $this->fail('Expected the broken migration to fail');
            } catch (\RuntimeException $error) {
                $this->assertStringContainsString('Migration 9999_broken.sql failed:', $error->getMessage());
                $this->assertStringContainsString('broken on purpose', $error->getMessage());
            }
            $this->assertSame(0, (int) $this->migrator()->query("select count(*) from onehealth_schema_migrations where name = '9999_broken.sql'")->fetchColumn());
        } finally {
            $this->removeDir($copy);
        }
    }

    // --- schema -------------------------------------------------------------

    public function test_keeps_every_table_and_setting_and_uses_neither_functions_nor_triggers(): void
    {
        $sql = $this->migrator();
        $count = fn (string $query) => (int) $sql->query($query)->fetchColumn();
        $schema = $sql->quote(self::$database->database);
        // 23 application tables, 6 auth_ tables, app_context, app_locks, app_runtime_ping, the migration ledger.
        $this->assertSame(33, $count("select count(*) from information_schema.tables where table_schema = {$schema} and table_type = 'BASE TABLE'"));
        $this->assertSame(0, $count("select count(*) from information_schema.tables where table_schema = {$schema} and table_type = 'BASE TABLE' and engine <> 'InnoDB'"));
        // 17 read views and 13 write views replace the 38 row-level security policies.
        $this->assertSame(17, $count("select count(*) from information_schema.views where table_schema = {$schema} and table_name like 'staff\\_read\\_%' and security_type = 'DEFINER'"));
        $this->assertSame(13, $count("select count(*) from information_schema.views where table_schema = {$schema} and table_name like 'staff\\_write\\_%' and security_type = 'DEFINER' and check_option = 'CASCADED'"));
        $this->assertSame(0, $count("select count(*) from information_schema.routines where routine_schema = {$schema} and routine_type = 'FUNCTION'"));
        $this->assertSame(0, $count("select count(*) from information_schema.triggers where trigger_schema = {$schema}"));
        $this->assertSame(0, $count("select count(*) from information_schema.routines where routine_schema = {$schema} and security_type <> 'DEFINER'"));

        foreach (['laboratories', 'sub_labs', 'parameters', 'parameter_groups', 'hardware', 'hardware_categories', 'dataset_versions'] as $table) {
            $this->assertSame(1, $count("select count(*) from information_schema.tables where table_schema = {$schema} and table_name = '{$table}'"));
        }
        $settings = $sql->query('select (select count(*) from settings) n, ip_rolling_limit rolling, ip_rolling_window_seconds `window` from ai_quota_settings')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['n' => 4, 'rolling' => 20, 'window' => 120], $settings);
    }

    public function test_signed_in_staff_hold_no_privilege_on_any_table(): void
    {
        $tables = $this->migrator()->query('select table_name from information_schema.tables where table_schema = database() and table_type = \'BASE TABLE\'')->fetchAll(PDO::FETCH_COLUMN);
        $onTables = array_filter(self::grants('`'.self::$database->roles->authenticated.'`'), function (string $grant) use ($tables) {
            preg_match('/ ON (?:PROCEDURE )?`[^`]+`\.`([^`]+)`/', $grant, $match);

            return isset($match[1]) && in_array($match[1], $tables, true);
        });
        $this->assertSame([], array_values($onTables));
    }

    public function test_no_runtime_role_may_change_the_schema_or_empty_a_table(): void
    {
        foreach (['service', 'authenticated', 'auth'] as $role) {
            foreach (self::grants('`'.self::$database->roles->{$role}.'`') as $grant) {
                $this->assertDoesNotMatchRegularExpression('/\b(ALL PRIVILEGES|DROP|ALTER|CREATE|INDEX|TRIGGER|REFERENCES|GRANT OPTION|SUPER|FILE|PROCESS)\b/', $grant, "{$role}: {$grant}");
            }
        }
        // The runtime login itself: the three roles (none active by default) and a connection check.
        foreach (self::grants(self::$database->roles->quotedLogin()) as $grant) {
            $this->assertMatchesRegularExpression('/^GRANT (USAGE ON \*\.\*|SELECT ON `[^`]+`\.`app_runtime_ping`|`[^`]+`(@`%`)?(, ?`[^`]+`(@`%`)?)*) TO /', $grant);
        }
    }

    public function test_deleting_roles_and_accounts_goes_through_the_procedures(): void
    {
        $service = implode("\n", self::grants('`'.self::$database->roles->service.'`'));
        $this->assertMatchesRegularExpression('/GRANT SELECT, INSERT ON `[^`]+`\.`user_roles`/', $service);
        $this->assertMatchesRegularExpression('/GRANT SELECT, INSERT, UPDATE ON `[^`]+`\.`auth_users`/', $service);
        $pdo = self::$database->asRole('service');
        $this->assertThrows('denied', fn () => $pdo->exec("delete from user_roles where user_id = '".self::$superOnly."'"));
        $this->assertThrows('denied', fn () => $pdo->exec("update user_roles set role = 'admin' where user_id = '".self::$superOnly."'"));
        $this->assertThrows('denied', fn () => $pdo->exec("delete from auth_users where id = '".self::$superOnly."'"));
    }

    public function test_quota_procedures_are_server_only(): void
    {
        $args = "'v', 'i', 1, 'p', 'n'";
        $this->assertThrows('denied', fn () => self::$database->asRole('authenticated')->query("call ai_reserve_quota({$args})"));
        $this->assertThrows('denied', fn () => self::$database->asRole('auth')->query("call ai_reserve_quota({$args})"));
        $this->assertThrows('denied', fn () => self::$database->connect(self::$database->appUrl)->query("call ai_reserve_quota({$args})"));
    }

    // --- per-transaction user context --------------------------------------

    public function test_refuses_everything_outside_a_context(): void
    {
        $sql = self::$database->connect(self::$database->appUrl);
        $this->assertSame('none', self::currentRole($sql));
        $this->assertThrows('denied', fn () => $sql->query('select count(*) from settings'));
        $this->assertThrows('denied', fn () => $sql->query('select count(*) from staff_read_settings'));
        $this->assertThrows('denied', fn () => $sql->query('select count(*) from app_context'));
        $this->assertThrows('denied', fn () => $sql->query("call app_set_user('".self::$admin."')"));
        $this->assertThrows('denied', fn () => $sql->query("call ai_reserve_quota('v', 'i', 1, 'p', 'n')"));
    }

    public function test_the_user_context_cannot_be_read_or_forged_by_the_runtime_roles(): void
    {
        foreach (['service', 'authenticated', 'auth'] as $role) {
            $pdo = self::$database->asRole($role);
            $this->assertThrows('denied', fn () => $pdo->query('select * from app_context'));
            $this->assertThrows('denied', fn () => $pdo->exec("insert into app_context (connection_id, user_id) values (connection_id(), '".self::$superOnly."')"));
        }
    }

    public function test_rejects_a_user_id_that_is_not_a_uuid(): void
    {
        $this->assertThrows('requires a user UUID', fn () => self::$db->withUserContext("' or true --", fn () => 1));
        $pdo = self::$database->asRole('authenticated');
        $this->assertThrows('22P02', fn () => $pdo->query("call app_set_user('not-a-uuid')"));
    }

    public function test_isolates_the_user_of_each_transaction_across_overlapping_requests(): void
    {
        // PHP serves one request per process, so overlapping requests are
        // separate connections: open 12 transactions inside one another and
        // check each still sees only its own user after the others ran.
        $users = array_map(fn () => self::uuid(), range(1, 12));
        self::$db->withServiceContext(function (Tx $tx) use ($users) {
            foreach ($users as $id) {
                $tx->execute('insert into auth_users (id, email) values (?, ?)', [$id, "{$id}@example.test"]);
                $tx->execute('insert into profiles (id, email) values (?, ?)', [$id, "{$id}@example.test"]);
            }
        });
        $seen = [];
        $open = function (int $index) use (&$open, &$seen, $users) {
            if ($index === count($users)) {
                return;
            }
            self::$database->db()->withUserContext($users[$index], function (Tx $tx) use ($index, &$open, &$seen, $users) {
                $before = ['uid' => $tx->value('select id from staff_read_profiles'), 'role' => self::currentRole($tx)];
                $open($index + 1);
                $seen[] = [$users[$index], $before, $tx->value('select id from staff_read_profiles')];
            });
        };
        $open(0);
        $this->assertCount(12, $seen);
        foreach ($seen as [$id, $before, $after]) {
            $this->assertSame(['uid' => $id, 'role' => self::$database->roles->authenticated], $before);
            $this->assertSame($id, $after);
        }
        $this->assertSame(0, (int) $this->migrator()->query('select count(*) from app_context')->fetchColumn());
    }

    public function test_leaves_no_role_or_user_on_the_connection_after_commit_or_rollback(): void
    {
        $sql = self::$database->connect(self::$database->appUrl);
        $single = self::$database->db($sql);
        $owner = $this->migrator();
        $state = fn () => [
            'role' => self::currentRole($sql),
            'context' => (int) $owner->query('select count(*) from app_context')->fetchColumn(),
        ];
        $clean = ['role' => 'none', 'context' => 0];

        $single->withUserContext(self::$admin, fn (Tx $tx) => $tx->value('select 1'));
        $this->assertSame($clean, $state());

        $this->assertThrows('request failed', fn () => $single->withUserContext(self::$admin, function (Tx $tx) {
            $tx->value('select 1');
            throw new \RuntimeException('request failed');
        }));
        $this->assertSame($clean, $state());

        $this->assertThrows('denied', fn () => $single->withUserContext(self::$admin, fn (Tx $tx) => $tx->value('select count(*) from settings')));
        $this->assertSame($clean, $state());

        // The service context carries no user: views for staff show nothing to it, and it may not even read them.
        $this->assertThrows('denied', fn () => $single->withServiceContext(fn (Tx $tx) => $tx->value('select count(*) from staff_read_settings')));
        $this->assertSame($clean, $state());
    }

    public function test_applies_the_staff_views_per_user_and_gives_the_service_context_every_row(): void
    {
        $profiles = fn (string $id) => self::$db->withUserContext($id, fn (Tx $tx) => array_column($tx->select('select id from staff_read_profiles'), 'id'));
        $this->assertSame([self::$plain], $profiles(self::$plain));
        $this->assertSame([self::$auditor], $profiles(self::$auditor));
        $this->assertGreaterThanOrEqual(4, count($profiles(self::$superOnly)));
        $this->assertGreaterThanOrEqual(4, self::$db->withServiceContext(fn (Tx $tx) => (int) $tx->value('select count(*) from profiles')));

        $update = fn (string $id) => self::$db->withUserContext($id, fn (Tx $tx) => $tx->execute("update staff_write_settings set description = description where `key` = 'ai_model'"));
        $this->assertSame(1, $update(self::$admin));
        $this->assertSame(0, $update(self::$auditor)); // read-only: sees the row, may not change it
        $this->assertSame(0, $update(self::$plain));

        $read = fn (string $id) => self::$db->withUserContext($id, fn (Tx $tx) => count($tx->select('select `key` from staff_read_settings')));
        $this->assertSame(4, $read(self::$auditor));
        $this->assertSame(0, $read(self::$plain));
        $this->assertThrows('denied', fn () => self::$db->withUserContext(self::$plain, fn (Tx $tx) => $tx->select('select * from calculator_submissions')));
    }

    public function test_super_admin_without_the_admin_role_has_the_same_catalog_access_as_an_admin(): void
    {
        $draft = function (string $userId) {
            $id = self::uuid();
            self::$db->withUserContext($userId, fn (Tx $tx) => $tx->execute(
                "insert into staff_write_dataset_versions (id, workbook_type, version_number, status, original_filename, validation_summary)
                 values (?, 'genetics', ?, 'validated', 'test.xlsx', '{\"criticalErrors\": 0}')", [$id, random_int(900, 999999)],
            ));

            return $id;
        };
        $id = $draft(self::$superOnly);
        self::$db->withUserContext(self::$superOnly, fn (Tx $tx) => $tx->call('publish_dataset_version', [$id]));
        $this->assertSame('published', self::$db->withServiceContext(fn (Tx $tx) => $tx->value('select status from dataset_versions where id = ?', [$id])));
        $this->assertThrows('CHECK OPTION', fn () => $draft(self::$auditor));
        $this->assertThrows('Forbidden', fn () => self::$db->withUserContext(self::$auditor, fn (Tx $tx) => $tx->call('publish_dataset_version', [$id])));
    }

    public function test_staff_cannot_grant_roles(): void
    {
        foreach ([self::$admin, self::$superOnly] as $user) {
            $this->assertThrows('denied', fn () => self::$db->withUserContext($user, fn (Tx $tx) => $tx->execute("insert into user_roles (user_id, role) values (?, 'super_admin')", [self::$plain])));
            $this->assertThrows('denied', fn () => self::$db->withUserContext($user, fn (Tx $tx) => $tx->execute("insert into staff_read_user_roles (user_id, role) values (?, 'super_admin')", [self::$plain])));
        }
    }

    public function test_ai_quota_reservation_runs_only_in_the_service_context(): void
    {
        $args = ['visitor-0000000001', 'network-day-22-aaaaaaaa', 100, 'network-day-21-aaaaaaaa', 'network-day-23-aaaaaaaa'];
        $this->assertThrows('denied', fn () => self::$db->withUserContext(self::$admin, fn (Tx $tx) => $tx->call('ai_reserve_quota', $args)));
        $result = self::$db->withServiceContext(function (Tx $tx) use ($args) {
            $reservation = json_decode($tx->call('ai_reserve_quota', $args)[0]['result'], true);
            $tx->call('ai_release_quota', [$reservation['reservation_id'], 80]);

            return $reservation;
        });
        $this->assertTrue($result['ok']);
    }
}
