<?php

namespace App\Database;

use InvalidArgumentException;

/**
 * Names of the database roles and the runtime login of one environment.
 * MariaDB and MySQL roles belong to the whole server, not to one database, so
 * every environment on a shared server uses its own prefix (DB_ROLE_PREFIX).
 *
 *   <prefix>_service         trusted server work
 *   <prefix>_authenticated   a signed-in staff request (views and procedures only)
 *   <prefix>_auth            the sign-in tables only
 */
final class DbRoles
{
    public readonly string $service;

    public readonly string $authenticated;

    public readonly string $auth;

    public function __construct(string $prefix = 'onehealth', public readonly string $appLogin = 'onehealth_app', public readonly string $appLoginHost = '%')
    {
        // 32 characters is MySQL's limit for an account name; '_authenticated' is 14.
        if (preg_match('/^[a-z][a-z0-9_]{0,17}$/', $prefix) !== 1) {
            throw new InvalidArgumentException('DB_ROLE_PREFIX must be 1 to 18 lowercase letters, digits or underscores, starting with a letter');
        }
        if (preg_match('/^[A-Za-z0-9_]{1,32}$/', $appLogin) !== 1 || preg_match('/^[A-Za-z0-9_.%:-]{1,255}$/', $appLoginHost) !== 1) {
            throw new InvalidArgumentException('Invalid runtime login name or host');
        }
        $this->service = "{$prefix}_service";
        $this->authenticated = "{$prefix}_authenticated";
        $this->auth = "{$prefix}_auth";
    }

    public static function fromConfig(): self
    {
        $env = config('onehealth.env');
        $connection = config('database.connections.onehealth');
        $login = $connection['url'] ? urldecode((string) (parse_url($connection['url'], PHP_URL_USER) ?? '')) : '';

        return new self(
            $env['DB_ROLE_PREFIX'] ?: 'onehealth',
            $login !== '' ? $login : (string) ($connection['username'] ?: 'onehealth_app'),
            $env['DB_APP_LOGIN_HOST'] ?: '%',
        );
    }

    /** The account name as written in GRANT and SET DEFAULT ROLE statements. */
    public function quotedLogin(): string
    {
        return "'{$this->appLogin}'@'{$this->appLoginHost}'";
    }
}
