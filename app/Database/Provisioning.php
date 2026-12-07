<?php

namespace App\Database;

use InvalidArgumentException;

/**
 * The one-time setup a database administrator (root, or the hosting
 * provider's support) runs per environment before the first migration
 * (replaces 0000_roles.bootstrap.sql, 0005_auth_role.bootstrap.sql and
 * create-app-login.sql of the PostgreSQL version):
 *
 *   - the three runtime roles;
 *   - the runtime login, holding the roles with none active by default, and
 *     no privilege of its own (0003 later grants it one empty table so it can
 *     open the database);
 *   - for the migration login (the owner), every privilege on this one
 *     database with GRANT OPTION, so the migrations can create the tables,
 *     views and procedures and grant the roles their rights.
 *
 * Nothing here grants anything on other databases or server-wide.
 */
final class Provisioning
{
    /** @return list<string> */
    public static function statements(bool $mariaDb, string $database, DbRoles $roles, string $owner, string $ownerHost, string $appPassword): array
    {
        if (preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $database) !== 1) {
            throw new InvalidArgumentException('Invalid database name');
        }
        if (preg_match('/^[A-Za-z0-9_.-]{1,80}$/', $owner) !== 1 || preg_match('/^[A-Za-z0-9_.%:-]{1,255}$/', $ownerHost) !== 1) {
            throw new InvalidArgumentException('Invalid migration login');
        }
        $login = $roles->quotedLogin();
        $password = "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $appPassword)."'";
        $out = [];
        foreach ([$roles->service, $roles->authenticated, $roles->auth] as $role) {
            $out[] = "CREATE ROLE IF NOT EXISTS `{$role}`";
        }
        $out[] = "CREATE USER IF NOT EXISTS {$login} IDENTIFIED BY {$password}";
        $out[] = "ALTER USER {$login} IDENTIFIED BY {$password}";
        foreach ([$roles->service, $roles->authenticated, $roles->auth] as $role) {
            $out[] = "GRANT `{$role}` TO {$login}";
        }
        $out[] = 'SET DEFAULT ROLE NONE '.($mariaDb ? 'FOR' : 'TO')." {$login}";
        $out[] = "GRANT ALL PRIVILEGES ON `{$database}`.* TO '{$owner}'@'{$ownerHost}' WITH GRANT OPTION";

        return $out;
    }
}
