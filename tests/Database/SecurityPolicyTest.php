<?php

namespace Tests\Database;

use App\Auth\Crypto;
use App\Database\Db;
use App\Database\Tx;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

/**
 * One test per row-level security policy of the original PostgreSQL database
 * (38 in public, 6 on the auth tables) and for the last-Super-Admin trigger:
 * each proves that the users and roles the policy admitted still get in, and
 * that everyone else is refused, now that views, grants and procedures
 * enforce it. docs/security/mysql-access-control.md maps each policy to its
 * replacement.
 */
final class SecurityPolicyTest extends TestCase
{
    private const VIEWERS = ['admin', 'super_admin', 'security_auditor'];

    private const MANAGERS = ['admin', 'super_admin'];

    // Sales reads submissions only through the PHP service context: every staff view refuses it.
    private const STAFF = ['admin', 'super_admin', 'security_auditor', 'sales', 'none'];

    private static TestDatabase $database;

    private static Db $db;

    private static PDO $owner;

    /** @var array<string, string> user id by role ('none' holds no role) */
    private static array $users = [];

    /** @var array<string, string> seeded row ids */
    private static array $ids = [];

    public static function setUpBeforeClass(): void
    {
        self::$database = new TestDatabase('policy');
        self::$database->install();
        self::$owner = self::$database->connect(self::$database->migratorUrl);
        self::$db = self::$database->db();
        foreach (self::STAFF as $role) {
            $id = self::$users[$role] = Crypto::uuid();
            TestDatabase::insert(self::$owner, 'auth_users', ['id' => $id, 'email' => "{$role}@example.test"]);
            TestDatabase::insert(self::$owner, 'profiles', ['id' => $id, 'email' => "{$role}@example.test"]);
            if ($role !== 'none') {
                TestDatabase::insert(self::$owner, 'user_roles', ['user_id' => $id, 'role' => $role]);
            }
        }
        // In order: the catalog rows need the dataset version and laboratory before them.
        foreach (['settings', 'ai_prompt_versions', 'dataset_versions', 'laboratories', 'sub_labs', 'parameter_groups', 'hardware_categories',
            'parameters', 'hardware', 'uploaded_files', 'sales_report_recipients'] as $table) {
            self::$ids[$table] = TestDatabase::insert(self::$owner, $table, self::rowFor($table));
        }
        TestDatabase::insert(self::$owner, 'ai_global_usage', ['day' => gmdate('Y-m-d'), 'requests' => 1]);
        TestDatabase::insert(self::$owner, 'ai_usage_events', ['outcome' => 'rejected']);
        TestDatabase::insert(self::$owner, 'audit_log', ['event_type' => 'test.seed']);
    }

    public static function tearDownAfterClass(): void
    {
        self::$database->stop();
    }

    /** A new valid row for each table staff may write, built on the seeded catalog. */
    private static function rowsFor(): array
    {
        $unique = bin2hex(random_bytes(4));
        $version = self::$ids['dataset_versions'] ?? null;
        $lab = self::$ids['laboratories'] ?? null;
        $catalog = ['dataset_version_id' => $version, 'laboratory_id' => $lab];

        return array_filter([
            'settings' => ['key' => "test_{$unique}", 'value' => '{}'],
            'ai_prompt_versions' => ['id' => Crypto::uuid(), 'prompt_text' => 'Test prompt', 'version_number' => random_int(1000, 9_999_999)],
            'dataset_versions' => ['id' => Crypto::uuid(), 'workbook_type' => 'poct', 'version_number' => random_int(1000, 9_999_999), 'original_filename' => 'x.xlsx'],
            'laboratories' => $version === null ? null : ['id' => Crypto::uuid(), 'dataset_version_id' => $version, 'code' => "lab_{$unique}", 'name' => 'Lab'],
            'sub_labs' => $lab === null ? null : ['id' => Crypto::uuid(), ...$catalog, 'code' => "sub_{$unique}", 'name' => 'Sub-lab'],
            'parameter_groups' => $lab === null ? null : ['id' => Crypto::uuid(), ...$catalog, 'group_name' => 'Group', 'normalized_group_name' => "group_{$unique}",
                'sub_lab_key' => '00000000-0000-0000-0000-000000000000'],
            'hardware_categories' => $lab === null ? null : ['id' => Crypto::uuid(), ...$catalog, 'category_name' => 'Category', 'normalized_category_name' => "category_{$unique}"],
            'parameters' => $lab === null ? null : ['id' => Crypto::uuid(), ...$catalog, 'parameter_name' => 'Parameter'],
            'hardware' => $lab === null ? null : ['id' => Crypto::uuid(), ...$catalog, 'hardware_name' => 'Hardware'],
            'uploaded_files' => ['id' => Crypto::uuid(), 'filename' => 'x.xlsx', 'storage_path' => "poct/{$unique}.xlsx"],
            'sales_report_recipients' => ['id' => Crypto::uuid(), 'email' => "sales-{$unique}@example.test"],
        ]);
    }

    private static function rowFor(string $table): array
    {
        return self::rowsFor()[$table];
    }

    /** @return array{0: string, 1: string} key column and the seeded row's key */
    private static function key(string $table): array
    {
        return match ($table) {
            'settings' => ['`key`', self::$ids['settings']],
            'ai_quota_settings' => ['id', 1],
            default => ['id', self::$ids[$table]],
        };
    }

    private static function as(string $role, callable $fn): mixed
    {
        return self::$db->withUserContext(self::$users[$role], $fn);
    }

    /** Runs $fn and answers the error message, or null when nothing was refused. */
    private static function refusal(callable $fn): ?string
    {
        try {
            $fn();

            return null;
        } catch (\Throwable $error) {
            return Db::errorMessage($error);
        }
    }

    private function assertRefused(string $pattern, callable $fn, string $message = ''): void
    {
        $refusal = self::refusal($fn);
        $this->assertNotNull($refusal, "{$message}: expected a refusal");
        $this->assertMatchesRegularExpression($pattern, $refusal, $message);
    }

    private static function insertAs(string $role, string $table, array $row): int
    {
        $columns = implode(', ', array_map(fn (string $name) => "`{$name}`", array_keys($row)));
        $marks = implode(', ', array_fill(0, count($row), '?'));

        return self::as($role, fn (Tx $tx) => $tx->execute("insert into staff_write_{$table} ({$columns}) values ({$marks})", array_values($row)));
    }

    // ------------------------------------------------------------ the checks

    /** SELECT policy: the staff_read_ view shows the rows to $allowed only. */
    private function checkRead(string $table, array $allowed): void
    {
        $total = (int) self::$owner->query("select count(*) from `{$table}`")->fetchColumn();
        $this->assertGreaterThan(0, $total, "{$table} needs a seeded row");
        foreach (self::STAFF as $role) {
            $seen = (int) self::as($role, fn (Tx $tx) => $tx->value("select count(*) from staff_read_{$table}"));
            $this->assertSame(in_array($role, $allowed, true) ? $total : 0, $seen, "{$role} reading {$table}");
            // The table itself stays closed to signed-in staff.
            $this->assertRefused('/denied/', fn () => self::as($role, fn (Tx $tx) => $tx->value("select count(*) from `{$table}`")), "{$role} reading the {$table} table");
        }
        // The read view never takes writes.
        $this->assertRefused('/denied/', fn () => self::as('super_admin', fn (Tx $tx) => $tx->execute("delete from staff_read_{$table}")), "delete through staff_read_{$table}");
    }

    /** INSERT policy WITH CHECK: through staff_write_, only $allowed may add a row. */
    private function checkInsert(string $table, array $allowed): void
    {
        foreach (self::STAFF as $role) {
            $row = self::rowFor($table);
            if (in_array($role, $allowed, true)) {
                $this->assertSame(1, self::insertAs($role, $table, $row), "{$role} inserting into {$table}");
            } else {
                $this->assertRefused('/CHECK OPTION/', fn () => self::insertAs($role, $table, $row), "{$role} inserting into {$table}");
            }
            $this->assertRefused('/denied/', fn () => self::as($role, fn (Tx $tx) => $tx->execute(
                "insert into `{$table}` (".implode(', ', array_map(fn ($c) => "`{$c}`", array_keys($row))).') values ('.implode(', ', array_fill(0, count($row), '?')).')',
                array_values($row),
            )), "{$role} inserting into the {$table} table");
        }
    }

    /** UPDATE policy: only $allowed reach the row through staff_write_; nobody reaches the table. */
    private function checkUpdate(string $table, string $column, array $allowed): void
    {
        [$key, $value] = self::key($table);
        foreach (self::STAFF as $role) {
            $changed = self::as($role, fn (Tx $tx) => $tx->execute("update staff_write_{$table} set {$column} = {$column} where {$key} = ?", [$value]));
            $this->assertSame(in_array($role, $allowed, true) ? 1 : 0, $changed, "{$role} updating {$table}");
            $this->assertRefused('/denied/', fn () => self::as($role, fn (Tx $tx) => $tx->execute("update `{$table}` set {$column} = {$column} where {$key} = ?", [$value])), "{$role} updating the {$table} table");
        }
    }

    /** DELETE policy: only $allowed remove a row through staff_write_. */
    private function checkDelete(string $table, array $allowed): void
    {
        foreach (self::STAFF as $role) {
            $id = TestDatabase::insert(self::$owner, $table, self::rowFor($table));
            $keyColumn = $table === 'settings' ? '`key`' : 'id';
            $removed = self::as($role, fn (Tx $tx) => $tx->execute("delete from staff_write_{$table} where {$keyColumn} = ?", [$id]));
            $this->assertSame(in_array($role, $allowed, true) ? 1 : 0, $removed, "{$role} deleting from {$table}");
            $this->assertRefused('/denied/', fn () => self::as($role, fn (Tx $tx) => $tx->execute("delete from `{$table}` where {$keyColumn} = ?", [$id])), "{$role} deleting from the {$table} table");
        }
    }

    /** ALL policy (USING and WITH CHECK): read, add, change and remove. */
    private function checkManage(string $table, string $column, array $allowed): void
    {
        foreach (self::STAFF as $role) {
            $seen = (int) self::as($role, fn (Tx $tx) => $tx->value("select count(*) from staff_write_{$table}"));
            $this->assertSame(in_array($role, $allowed, true), $seen > 0, "{$role} seeing {$table} through staff_write_{$table}");
        }
        $this->checkInsert($table, $allowed);
        $this->checkUpdate($table, $column, $allowed);
        $this->checkDelete($table, $allowed);
    }

    /** The service role's full-access policy, and no access for the other roles. */
    private function checkServiceOnly(string $table, array $row, bool $canDelete = true): void
    {
        $service = self::$database->asRole('service');
        $tx = new Tx($service);
        $id = $row['id'];
        $this->assertSame(1, $tx->execute("insert into `{$table}` (".implode(', ', array_keys($row)).') values ('.implode(', ', array_fill(0, count($row), '?')).')', array_values($row)));
        $this->assertSame(1, count($tx->select("select id from `{$table}` where id = ?", [$id])));
        if ($canDelete) {
            $this->assertSame(1, $tx->execute("delete from `{$table}` where id = ?", [$id]));
        }
        foreach (['authenticated', 'auth'] as $role) {
            $this->assertRefused('/denied/', fn () => self::$database->asRole($role)->query("select * from `{$table}`"), "{$role} reading {$table}");
        }
    }

    // --------------------------------------------------- one test per policy

    public static function policies(): array
    {
        $policies = [
            // 0002_app_schema.sql, as changed by 0008_super_admin_staff_access.sql.
            'Admin viewers read AI quota settings' => ['read', 'ai_quota_settings', self::VIEWERS],
            'Admin viewers read AI usage' => ['read', 'ai_global_usage', self::VIEWERS],
            'Admin viewers read AI usage events' => ['read', 'ai_usage_events', self::VIEWERS],
            'Admin viewers read sales recipients' => ['read', 'sales_report_recipients', self::VIEWERS],
            'Admins can manage settings' => ['manage', 'settings', self::MANAGERS, 'description'],
            'Admins can read audit log' => ['read', 'audit_log', self::VIEWERS],
            'Admins delete sales recipients' => ['delete', 'sales_report_recipients', self::MANAGERS],
            'Admins insert sales recipients' => ['insert', 'sales_report_recipients', self::MANAGERS],
            'Admins manage ai prompts' => ['manage', 'ai_prompt_versions', self::MANAGERS, 'prompt_text'],
            'Admins manage dataset versions' => ['manage', 'dataset_versions', self::MANAGERS, 'notes'],
            'Admins manage hardware' => ['manage', 'hardware', self::MANAGERS, 'hardware_name'],
            'Admins manage hardware_categories' => ['manage', 'hardware_categories', self::MANAGERS, 'category_name'],
            'Admins manage laboratories' => ['manage', 'laboratories', self::MANAGERS, 'name'],
            'Admins manage parameter_groups' => ['manage', 'parameter_groups', self::MANAGERS, 'group_name'],
            'Admins manage parameters' => ['manage', 'parameters', self::MANAGERS, 'parameter_name'],
            'Admins manage sub_labs' => ['manage', 'sub_labs', self::MANAGERS, 'name'],
            'Admins manage uploaded files' => ['manage', 'uploaded_files', self::MANAGERS, 'filename'],
            'Admins update AI quota settings' => ['update', 'ai_quota_settings', self::MANAGERS, 'max_turns'],
            'Admins update sales recipients' => ['update', 'sales_report_recipients', self::MANAGERS, 'active'],
        ];
        // The auditor's read-only policies are the same views (staff_read_ admits every admin viewer).
        foreach ([
            'ai prompts' => 'ai_prompt_versions', 'audit log' => 'audit_log', 'dataset versions' => 'dataset_versions',
            'hardware' => 'hardware', 'hardware_categories' => 'hardware_categories', 'laboratories' => 'laboratories',
            'parameter_groups' => 'parameter_groups', 'parameters' => 'parameters', 'settings' => 'settings',
            'sub_labs' => 'sub_labs', 'uploaded files' => 'uploaded_files',
        ] as $name => $table) {
            $policies["Auditors read {$name}"] = ['read', $table, self::VIEWERS];
        }
        $policies += [
            'Service role can manage profiles' => ['service', 'profiles'],
            'Service role can manage roles' => ['service', 'user_roles'],
            'Service role manages calculator sessions' => ['service', 'calculator_sessions'],
            'Service role manages calculator submissions' => ['service', 'calculator_submissions'],
            'Super admins can read all profiles' => ['super_reads', 'profiles'],
            'Super admins can read all roles' => ['super_reads', 'user_roles'],
            'Users can manage own profile' => ['own_profile', 'profiles'],
            'Users can read own roles' => ['own_roles', 'user_roles'],
            // 0006_auth_library.sql
            'Auth library reads and updates identities' => ['auth_identities', 'auth_users'],
        ];
        foreach (['sessions', 'accounts', 'verifications', 'two_factors', 'rate_limits'] as $table) {
            $policies["Auth library only ({$table})"] = ['auth_only', "auth_{$table}"];
        }

        return array_map(fn (array $case) => [$case], $policies);
    }

    public function test_covers_all_44_original_policies(): void
    {
        $this->assertCount(44, self::policies());
        // The names match the CREATE POLICY statements of the original migrations.
        $original = implode("\n", array_map('file_get_contents', glob(dirname(__DIR__, 2).'/database/postgres-original/migrations/*.sql')));
        preg_match_all('/CREATE POLICY "([^"]+)"/', $original, $matches);
        $names = array_unique(array_map(fn ($name) => preg_replace('/ \(\w+\)$/', '', $name), array_keys(self::policies())));
        $this->assertEqualsCanonicalizing(array_values(array_unique($matches[1])), array_values($names));
    }

    #[DataProvider('policies')]
    public function test_policy(array $case): void
    {
        [$kind, $table] = $case;
        match ($kind) {
            'read' => $this->checkRead($table, $case[2]),
            'manage' => $this->checkManage($table, $case[3], $case[2]),
            'insert' => $this->checkInsert($table, $case[2]),
            'update' => $this->checkUpdate($table, $case[3], $case[2]),
            'delete' => $this->checkDelete($table, $case[2]),
            'service' => $this->checkService($table),
            'super_reads' => $this->checkSuperReads($table),
            'own_profile' => $this->checkOwnProfile(),
            'own_roles' => $this->checkOwnRoles(),
            'auth_identities' => $this->checkAuthIdentities(),
            'auth_only' => $this->checkAuthOnly($table),
        };
    }

    private function checkService(string $table): void
    {
        $user = Crypto::uuid();
        TestDatabase::insert(self::$owner, 'auth_users', ['id' => $user, 'email' => "{$user}@example.test"]);
        $session = Crypto::uuid();
        match ($table) {
            'profiles' => $this->checkServiceOnly('profiles', ['id' => $user, 'email' => "{$user}@example.test"]),
            // Roles are added by the service role; removing one goes through remove_user_role (see the trigger test).
            'user_roles' => $this->checkServiceOnly('user_roles', ['id' => Crypto::uuid(), 'user_id' => $user, 'role' => 'admin'], canDelete: false),
            'calculator_sessions' => $this->checkServiceOnly('calculator_sessions', ['id' => $session, 'full_name' => 'A', 'company' => 'B', 'phone' => '1', 'email' => 'a@example.test']),
            'calculator_submissions' => (function () use ($session) {
                TestDatabase::insert(self::$owner, 'calculator_sessions', ['id' => $session, 'full_name' => 'A', 'company' => 'B', 'phone' => '1', 'email' => 'a@example.test']);
                $this->checkServiceOnly('calculator_submissions', ['id' => Crypto::uuid(), 'reference_id' => 'OH-'.bin2hex(random_bytes(4)), 'calculator_session_id' => $session,
                    'idempotency_key' => 'k', 'full_name' => 'A', 'company' => 'B', 'phone' => '1', 'email' => 'a@example.test', 'calculation_version' => 'v1']);
            })(),
        };
        // Signed-in staff never reach these tables directly.
        foreach (self::STAFF as $role) {
            $this->assertRefused('/denied/', fn () => self::as($role, fn (Tx $tx) => $tx->select("select * from `{$table}`")), "{$role} reading {$table}");
        }
    }

    private function checkSuperReads(string $table): void
    {
        $column = $table === 'profiles' ? 'id' : 'user_id';
        $all = array_values(array_unique(self::$owner->query("select {$column} from `{$table}`")->fetchAll(PDO::FETCH_COLUMN)));
        $seen = fn (string $role) => array_values(array_unique(array_column(self::as($role, fn (Tx $tx) => $tx->select("select {$column} from staff_read_{$table}")), $column)));
        $this->assertEqualsCanonicalizing($all, $seen('super_admin'));
        foreach (['admin', 'security_auditor', 'sales', 'none'] as $role) {
            $this->assertSame($table === 'user_roles' && $role === 'none' ? [] : [self::$users[$role]], $seen($role), "{$role} reading {$table}");
        }
    }

    private function checkOwnProfile(): void
    {
        foreach (self::STAFF as $role) {
            $own = self::$users[$role];
            $other = self::$users[$role === 'none' ? 'admin' : 'none'];
            $this->assertSame([$own], array_column(self::as($role, fn (Tx $tx) => $tx->select('select id from staff_write_profiles')), 'id'));
            $this->assertSame(1, self::as($role, fn (Tx $tx) => $tx->execute('update staff_write_profiles set full_name = ? where id = ?', ["Name {$role}", $own])));
            $this->assertSame(0, self::as($role, fn (Tx $tx) => $tx->execute('update staff_write_profiles set full_name = ? where id = ?', ['Changed', $other])));
            $this->assertSame(0, self::as($role, fn (Tx $tx) => $tx->execute('delete from staff_write_profiles where id = ?', [$other])));
            // Moving the own row to another id fails the check, as WITH CHECK did.
            $this->assertRefused('/CHECK OPTION/', fn () => self::as($role, fn (Tx $tx) => $tx->execute('update staff_write_profiles set id = ? where id = ?', [Crypto::uuid(), $own])));
            $this->assertRefused('/CHECK OPTION/', fn () => self::as($role, fn (Tx $tx) => $tx->execute('insert into staff_write_profiles (id, email) values (?, ?)', [$other, 'x@example.test'])));
            $this->assertRefused('/denied/', fn () => self::as($role, fn (Tx $tx) => $tx->execute('update profiles set full_name = ? where id = ?', ['Changed', $other])));
        }
        $this->assertSame('Name admin', self::$owner->query("select full_name from profiles where id = '".self::$users['admin']."'")->fetchColumn());
        $this->assertNull(self::$owner->query("select full_name from profiles where id = '".self::$users['none']."' and full_name = 'Changed'")->fetchColumn() ?: null);
        // A user whose profile was removed may add it back, and only their own.
        $this->assertSame(1, self::as('none', fn (Tx $tx) => $tx->execute('delete from staff_write_profiles where id = ?', [self::$users['none']])));
        $this->assertSame(1, self::as('none', fn (Tx $tx) => $tx->execute('insert into staff_write_profiles (id, email) values (?, ?)', [self::$users['none'], 'none@example.test'])));
    }

    private function checkOwnRoles(): void
    {
        foreach (['admin', 'security_auditor', 'sales'] as $role) {
            $rows = self::as($role, fn (Tx $tx) => $tx->select('select user_id, role from staff_read_user_roles'));
            $this->assertSame([['user_id' => self::$users[$role], 'role' => $role]], $rows);
        }
        $this->assertSame([], self::as('none', fn (Tx $tx) => $tx->select('select user_id from staff_read_user_roles')));
        foreach (self::STAFF as $role) {
            $this->assertRefused('/denied/', fn () => self::as($role, fn (Tx $tx) => $tx->execute("update staff_read_user_roles set role = 'super_admin'")));
            $this->assertRefused('/denied/', fn () => self::as($role, fn (Tx $tx) => $tx->select('select * from user_roles')));
        }
    }

    private function checkAuthIdentities(): void
    {
        $auth = new Tx(self::$database->asRole('auth'));
        $user = self::$users['admin'];
        $this->assertSame(1, count($auth->select('select id from auth_users where id = ?', [$user])));
        $this->assertSame(1, $auth->execute('update auth_users set name = ?, email_verified = 1, two_factor_enabled = 0, updated_at = now(6) where id = ?', ['Admin', $user]));
        foreach (['email = email', 'disabled_at = now(6)', 'id = id'] as $set) {
            $this->assertRefused('/denied/', fn () => $auth->execute("update auth_users set {$set} where id = ?", [$user]), $set);
        }
        $this->assertRefused('/denied/', fn () => $auth->execute('insert into auth_users (id, email) values (?, ?)', [Crypto::uuid(), 'x@example.test']));
        $this->assertRefused('/denied/', fn () => $auth->execute('delete from auth_users where id = ?', [$user]));
        $this->assertRefused('/denied/', fn () => self::as('super_admin', fn (Tx $tx) => $tx->select('select * from auth_users')));
    }

    private function checkAuthOnly(string $table): void
    {
        $auth = new Tx(self::$database->asRole('auth'));
        $this->assertIsInt((int) $auth->value("select count(*) from `{$table}`"));
        $this->assertSame(0, $auth->execute("delete from `{$table}` where 1 = 0"));
        foreach (self::STAFF as $role) {
            $this->assertRefused('/denied/', fn () => self::as($role, fn (Tx $tx) => $tx->select("select * from `{$table}`")), "{$role} reading {$table}");
        }
        // The service role keeps only what account administration needs, never secrets.
        $service = self::$database->asRole('service');
        match ($table) {
            'auth_sessions' => $this->assertRefused('/denied/', fn () => $service->exec('update auth_sessions set expires_at = now(6)')),
            'auth_accounts' => $this->assertRefused('/denied/', fn () => $service->query('select password from auth_accounts')),
            'auth_verifications' => $this->assertRefused('/denied/', fn () => $service->exec('update auth_verifications set value = value')),
            'auth_two_factors', 'auth_rate_limits' => $this->assertRefused('/denied/', fn () => $service->query("select * from `{$table}`")),
        };
    }

    // ---------------------------------- trigger protect_last_super_admin

    public function test_the_last_super_admin_cannot_be_removed(): void
    {
        $service = self::$database->db();
        $super = self::$users['super_admin'];
        $refusal = fn (callable $fn) => self::refusal(fn () => $service->withServiceContext($fn));
        $this->assertSame('Cannot remove the last Super Admin', $refusal(fn (Tx $tx) => $tx->call('remove_user_role', [$super, 'super_admin'])));
        $this->assertSame('Cannot remove the last Super Admin', $refusal(fn (Tx $tx) => $tx->call('delete_auth_user', [$super])));
        $this->assertMatchesRegularExpression('/denied/', $refusal(fn (Tx $tx) => $tx->execute('delete from user_roles where user_id = ?', [$super])));
        $this->assertMatchesRegularExpression('/denied/', $refusal(fn (Tx $tx) => $tx->execute('delete from auth_users where id = ?', [$super])));

        // With a second Super Admin, one of them may go.
        $second = Crypto::uuid();
        $service->withServiceContext(function (Tx $tx) use ($second) {
            $tx->execute('insert into auth_users (id, email) values (?, ?)', [$second, 'second@example.test']);
            $tx->execute("insert into user_roles (user_id, role) values (?, 'super_admin')", [$second]);
        });
        $this->assertSame(1, (int) $service->withServiceContext(fn (Tx $tx) => $tx->call('remove_user_role', [$second, 'super_admin'])[0]['deleted']));
        $this->assertSame('Cannot remove the last Super Admin', $refusal(fn (Tx $tx) => $tx->call('remove_user_role', [$super, 'super_admin'])));
        $this->assertSame(1, (int) $service->withServiceContext(fn (Tx $tx) => $tx->call('delete_auth_user', [$second])[0]['deleted']));
        // Signed-in staff cannot call either procedure.
        $this->assertMatchesRegularExpression('/denied/', self::refusal(fn () => self::as('super_admin', fn (Tx $tx) => $tx->call('remove_user_role', [self::$users['admin'], 'admin']))));
    }
}
