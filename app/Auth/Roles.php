<?php

namespace App\Auth;

use App\Database\Tx;
use App\Database\UserScope;
use App\Support\AppError;

/**
 * Role gates for the Admin Portal (port of the auth/roles part of
 * src/lib/admin.server.ts). The checks run in the caller's own database
 * context and are decided by the SQL functions of the original schema.
 */
final class Roles
{
    public static function isSuperAdmin(UserScope $db, string $userId): bool
    {
        return self::check($db, 'is_super_admin', [$userId]);
    }

    public static function isUserAdmin(UserScope $db, string $userId): bool
    {
        return self::check($db, 'has_role', [$userId, 'admin'])
            || self::isSuperAdmin($db, $userId);
    }

    public static function isSecurityAuditor(UserScope $db, string $userId): bool
    {
        return self::check($db, 'is_security_auditor', [$userId]);
    }

    public static function isSales(UserScope $db, string $userId): bool
    {
        return self::check($db, 'has_role', [$userId, 'sales']);
    }

    public static function requireAdmin(UserScope $db, string $userId): void
    {
        if (! self::isUserAdmin($db, $userId)) {
            throw new AppError('Forbidden: administrator role required');
        }
    }

    /** Read-only access: admin, super admin or security auditor. Never use for mutations. */
    public static function requireAdminViewer(UserScope $db, string $userId): void
    {
        if (self::isUserAdmin($db, $userId)) {
            return;
        }
        if (! self::isSecurityAuditor($db, $userId)) {
            throw new AppError('Forbidden: administrator role required');
        }
    }

    /**
     * Read-only access to calculator submissions and their reports: any admin
     * viewer or the Sales team. Never use for mutations.
     */
    public static function requireSubmissionViewer(UserScope $db, string $userId): void
    {
        if (self::isUserAdmin($db, $userId) || self::isSecurityAuditor($db, $userId)) {
            return;
        }
        if (! self::isSales($db, $userId)) {
            throw new AppError('Forbidden: administrator role required');
        }
    }

    /** Read-only user listing: super admin or security auditor. */
    public static function requireUserListViewer(UserScope $db, string $userId): void
    {
        if (self::isSuperAdmin($db, $userId)) {
            return;
        }
        if (! self::isSecurityAuditor($db, $userId)) {
            throw new AppError('Forbidden: super administrator role required');
        }
    }

    public static function requireSuperAdmin(UserScope $db, string $userId): void
    {
        if (! self::isSuperAdmin($db, $userId)) {
            throw new AppError('Forbidden: super administrator role required');
        }
    }

    private static function check(UserScope $db, string $procedure, array $params): bool
    {
        try {
            return (bool) ($db->run(fn (Tx $tx) => $tx->call($procedure, $params))[0]['v'] ?? false);
        } catch (\Throwable) {
            throw new AppError('Unable to verify administrator role');
        }
    }
}
