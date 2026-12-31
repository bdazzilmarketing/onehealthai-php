# Database access control on MariaDB / MySQL

One Health AI first ran on PostgreSQL, where row-level security (RLS)
decided, row by row, what each signed-in user could read or change. The
application now runs on **MariaDB 10.11** and also
works on **MySQL 8.0**. Neither has row-level security, so the same rules are
enforced by other database features. This document maps every PostgreSQL
policy, function and trigger to what replaces it, and names the automated
test that proves it.

The original PostgreSQL migrations are kept unchanged, for reference, in
`database/postgres-original/`. The MariaDB schema is in
`database/mysql/migrations/`.

## Summary

| PostgreSQL | MariaDB / MySQL |
| --- | --- |
| Row-level security policies (38 on application tables, 6 on sign-in tables) | One **view per table and access level** (`staff_read_<table>`, `staff_write_<table>`). Signed-in staff have privileges on these views only, never on the tables. Write views use `WITH CHECK OPTION`, which refuses a change whose result the view would not show, as `WITH CHECK` did. |
| `auth.uid()`, set per transaction with `set_config('app.user_id', …, true)` | Procedure `app_set_user()` writes the user into `app_context`, keyed by the connection, inside the transaction; `app_clear_user()` removes it before the transaction ends, so it is never committed. No runtime role can read or write `app_context` directly. |
| Roles `onehealth_service` (BYPASSRLS), `onehealth_authenticated`, `onehealth_auth` | Roles `<prefix>_service`, `<prefix>_authenticated`, `<prefix>_auth` with the same purpose. The prefix (`DB_ROLE_PREFIX`) keeps them apart on a server shared with other sites. |
| Runtime login `onehealth_app` with `NOINHERIT` (no privileges until `SET LOCAL ROLE`) | Runtime login holds the three roles with **no default role** (`SET DEFAULT ROLE NONE`), so a connection can do nothing until `App\Database\Db` runs `SET ROLE`. Its only own privilege is `SELECT` on the one-row table `app_runtime_ping`, so it can connect. `Db` always ends with `SET ROLE NONE`. |
| `SECURITY DEFINER` functions | `SQL SECURITY DEFINER` stored procedures with the same names, the same checks and the same error messages. |
| Trigger `protect_last_super_admin` | Nobody may delete from `user_roles` or `auth_users` directly any more. Procedures `remove_user_role()` and `delete_auth_user()` are the only way, and they refuse to remove the last Super Admin. |
| Triggers `update_*_updated_at` | `ON UPDATE CURRENT_TIMESTAMP(6)` on the column. |
| Owner role `onehealth_owner` | The migration login named in `MIGRATION_DATABASE_URL`. It owns (defines) every view and procedure and is never used by the web application. |

No stored functions and no triggers are used: on a server with binary logging
(common on hosted servers) creating them needs the `SUPER` privilege, which a hosted
database login does not have. Views and procedures need neither.

## How a request reaches data

1. The web application connects as the runtime login. With no role active,
   every table, view and procedure is refused.
2. `App\Database\Db` opens one transaction per unit of work and activates one
   role:
   - `withUserContext($userId, …)`: `<prefix>_authenticated`, then
     `app_set_user($userId)`. Only the staff views and a few procedures are
     available.
   - `withServiceContext(…)`: `<prefix>_service`, for trusted server work
     (public calculator, AI quota, reports, account administration).
   - `withAuthContext(…)`: `<prefix>_auth`, for the sign-in tables only.
3. At the end, success or failure, the transaction is committed or rolled
   back and `SET ROLE NONE` runs. Tests prove that no role and no user
   remain on the connection afterwards (`DatabaseTest`).

Application code never reaches the database any other way (no Eloquent, no
`DB` facade for application data).

## The 44 policies

"Admin viewers" means admin, super admin or security auditor. "Managers"
means admin or super admin (since 0008, a super admin needs no separate admin
role). Every row is proved by `tests/Database/SecurityPolicyTest.php`, data
set named after the policy: allowed users succeed, everyone else is refused
or sees nothing, and the table itself stays closed to signed-in staff.

| # | Original policy | Table | Command | Who | Replacement |
| --- | --- | --- | --- | --- | --- |
| 1 | Admin viewers read AI quota settings | ai_quota_settings | SELECT | Admin viewers | `staff_read_ai_quota_settings` |
| 2 | Admin viewers read AI usage | ai_global_usage | SELECT | Admin viewers | `staff_read_ai_global_usage` |
| 3 | Admin viewers read AI usage events | ai_usage_events | SELECT | Admin viewers | `staff_read_ai_usage_events` |
| 4 | Admin viewers read sales recipients | sales_report_recipients | SELECT | Admin viewers | `staff_read_sales_report_recipients` |
| 5 | Admins can manage settings | settings | ALL | Managers | `staff_write_settings` |
| 6 | Admins can read audit log | audit_log | SELECT | Managers | `staff_read_audit_log` (with 21) |
| 7 | Admins delete sales recipients | sales_report_recipients | DELETE | Managers | `staff_write_sales_report_recipients` |
| 8 | Admins insert sales recipients | sales_report_recipients | INSERT | Managers | `staff_write_sales_report_recipients` |
| 9 | Admins manage ai prompts | ai_prompt_versions | ALL | Managers | `staff_write_ai_prompt_versions` |
| 10 | Admins manage dataset versions | dataset_versions | ALL | Managers | `staff_write_dataset_versions` |
| 11 | Admins manage hardware | hardware | ALL | Managers | `staff_write_hardware` |
| 12 | Admins manage hardware_categories | hardware_categories | ALL | Managers | `staff_write_hardware_categories` |
| 13 | Admins manage laboratories | laboratories | ALL | Managers | `staff_write_laboratories` |
| 14 | Admins manage parameter_groups | parameter_groups | ALL | Managers | `staff_write_parameter_groups` |
| 15 | Admins manage parameters | parameters | ALL | Managers | `staff_write_parameters` |
| 16 | Admins manage sub_labs | sub_labs | ALL | Managers | `staff_write_sub_labs` |
| 17 | Admins manage uploaded files | uploaded_files | ALL | Managers | `staff_write_uploaded_files` |
| 18 | Admins update AI quota settings | ai_quota_settings | UPDATE | Managers | `staff_write_ai_quota_settings` (SELECT and UPDATE granted only) |
| 19 | Admins update sales recipients | sales_report_recipients | UPDATE | Managers | `staff_write_sales_report_recipients` |
| 20 | Auditors read ai prompts | ai_prompt_versions | SELECT | Auditor | `staff_read_ai_prompt_versions` |
| 21 | Auditors read audit log | audit_log | SELECT | Auditor | `staff_read_audit_log` |
| 22 | Auditors read dataset versions | dataset_versions | SELECT | Auditor | `staff_read_dataset_versions` |
| 23 | Auditors read hardware | hardware | SELECT | Auditor | `staff_read_hardware` |
| 24 | Auditors read hardware_categories | hardware_categories | SELECT | Auditor | `staff_read_hardware_categories` |
| 25 | Auditors read laboratories | laboratories | SELECT | Auditor | `staff_read_laboratories` |
| 26 | Auditors read parameter_groups | parameter_groups | SELECT | Auditor | `staff_read_parameter_groups` |
| 27 | Auditors read parameters | parameters | SELECT | Auditor | `staff_read_parameters` |
| 28 | Auditors read settings | settings | SELECT | Auditor | `staff_read_settings` |
| 29 | Auditors read sub_labs | sub_labs | SELECT | Auditor | `staff_read_sub_labs` |
| 30 | Auditors read uploaded files | uploaded_files | SELECT | Auditor | `staff_read_uploaded_files` |
| 31 | Service role can manage profiles | profiles | ALL | Service | Table grants to `<prefix>_service` |
| 32 | Service role can manage roles | user_roles | ALL | Service | `SELECT, INSERT` to `<prefix>_service`; removal only through `remove_user_role()` (tighter, see below) |
| 33 | Service role manages calculator sessions | calculator_sessions | ALL | Service | Table grants to `<prefix>_service` |
| 34 | Service role manages calculator submissions | calculator_submissions | ALL | Service | Table grants to `<prefix>_service` |
| 35 | Super admins can read all profiles | profiles | SELECT | Super admin | `staff_read_profiles` (with 37) |
| 36 | Super admins can read all roles | user_roles | SELECT | Super admin | `staff_read_user_roles` (with 38) |
| 37 | Users can manage own profile | profiles | ALL | The user, own row | `staff_write_profiles` |
| 38 | Users can read own roles | user_roles | SELECT | The user, own rows | `staff_read_user_roles` |
| 39 | Auth library reads and updates identities | auth.users → auth_users | SELECT, UPDATE (identity columns) | Auth | Table and column grants to `<prefix>_auth` |
| 40–44 | Auth library only | auth.sessions, accounts, verifications, two_factors, rate_limits → auth_* | ALL | Auth | Table grants to `<prefix>_auth` |

Where PostgreSQL combined several SELECT policies on one table (for example
6 and 21 on the audit log), one read view admits the union of their users,
exactly as PostgreSQL combined permissive policies.

## Sales role (added after the port)

Migration `0005_sales_role.sql` adds `sales` to `user_roles.role`. It is not
part of the original 44 policies and is deliberately left out of every
`staff_read_*` and `staff_write_*` view, so the database refuses all staff
tables to a Sales-only user (`SecurityPolicyTest` runs every policy for it).
In the Admin Portal, `Roles::requireSubmissionViewer` lets Sales list and open
calculator submissions and open or download their internal reports; those reads
run in the service context, as they do for the other portal roles. Every other
endpoint, and every change, is refused (`AdminTest`). Only a Super Admin can
create a Sales user. By default Sales must use two-step sign-in
(`AUTH_MFA_REQUIRED_ROLES` defaults to `super_admin,admin,sales`).

## Functions and triggers

| Original | Replacement | Who may run it | Tests |
| --- | --- | --- | --- |
| `auth.uid()` | `app_context` row written by `app_set_user()`, read by the views | Signed-in context only | `DatabaseTest` (isolation across 12 overlapping transactions, nothing left after commit or rollback, context cannot be read or forged) |
| `has_role`, `is_super_admin`, `is_security_auditor`, `can_view_admin` | Procedures of the same names answering one column `v` | Authenticated, service | `AdminTest`, `AuthHttpTest` |
| `publish_dataset_version` | Procedure, same checks and messages (`Forbidden: …`) | Authenticated (managers only, checked inside), service | `DatabaseTest`, `AdminTest` |
| `activate_ai_prompt` | Procedure, same checks, messages and error codes; a row lock on `app_locks` replaces `pg_advisory_xact_lock` | Authenticated (managers only), service | `AdminTest` |
| `ai_reserve_quota` (5 arguments; the old 3-argument form is the same call with no rollover identifiers), `ai_release_quota`, `ai_quota_cleanup` | Procedures; a row lock on `app_locks` held until commit replaces `pg_advisory_xact_lock` | **Service only** (finding 4301) | `DatabaseTest`, `AiTest` |
| Trigger `protect_last_super_admin` | Procedures `remove_user_role`, `delete_auth_user` (direct deletes not granted) | Service only | `SecurityPolicyTest::test_the_last_super_admin_cannot_be_removed` |
| Triggers `update_calculator_*_updated_at` | `ON UPDATE CURRENT_TIMESTAMP(6)` | Automatic | Schema (`0001_schema.sql`) |

## Grants that hold for every role

Checked by `DatabaseTest`:

- `<prefix>_authenticated` has **no privilege on any table**, only on the
  staff views and the procedures listed above.
- No runtime role has `DROP` (so no `TRUNCATE`), `ALTER`, `CREATE`, `INDEX`,
  `TRIGGER`, `REFERENCES`, `GRANT OPTION` or any server-wide privilege.
- The runtime login has no privilege of its own beyond connecting.
- The service role reads only non-secret columns of `auth_accounts` (never
  password hashes) and nothing of `auth_two_factors` (never TOTP secrets).

## Differences from PostgreSQL

Stricter than before:

- The service role can no longer delete or change roles, or delete accounts,
  with plain SQL. Both go through procedures that protect the last Super
  Admin. In MySQL a cascading foreign-key delete would also bypass a trigger;
  the procedure covers that path too.
- Signed-in staff cannot even name the tables; in PostgreSQL they could query
  a table and RLS filtered the rows.

Behaviour that differs slightly:

- **Schema changes are not transactional.** MariaDB commits each `CREATE` or
  `ALTER` immediately, so a migration that fails halfway is not rolled back.
  The runner does not record a failed file. Take a database backup before
  running `php artisan onehealth:migrate` in production.
- `updated_at` on calculator sessions and submissions changes only when
  another column's value changes (PostgreSQL's trigger also changed it for an
  update that changed nothing). The application always changes a value.
- Text comparisons use binary collation (`utf8mb4_nopad_bin` on MariaDB,
  `utf8mb4_0900_bin` on MySQL), which compares exactly as PostgreSQL's default
  did; UUID columns compare case-insensitively, as the PostgreSQL `uuid` type
  did.

## Requirement on the database server

The roles and the runtime login are created once per environment by a
database administrator (`php artisan onehealth:db-provision` prints the SQL;
examples in `database/mysql/scripts/`). The migration login needs all
privileges on the application's database `WITH GRANT OPTION`, so the
migrations can grant the roles their privileges. Without separate roles the
views and procedures still apply inside the application, but the database
would no longer refuse access by itself; that set-up is not equivalent to the
original and is not supported.

## Verifying

```sh
ONEHEALTH_TEST_DB_URL=mysql://root:<password>@127.0.0.1:3306 vendor/bin/phpunit --testsuite Database
```

runs every database test, including the 44 policy tests, against a throwaway
database with its own roles and logins, which it removes afterwards.
