-- Least-privilege grants for the three runtime roles (port of
-- database/postgres-original/migrations 0003, 0006 and 0007). The roles and
-- the runtime login are created once per environment by
-- database/mysql/scripts/provision-*.sql (php artisan onehealth:db-provision);
-- the runner fills in their names:
--
--   {{role_service}}        trusted server work (was onehealth_service)
--   {{role_authenticated}}  a signed-in staff request (was onehealth_authenticated)
--   {{role_auth}}           the sign-in tables only (was onehealth_auth)
--   {{login_app}}           the runtime login; no default role, so outside
--                           App\Database\Db it can do nothing (was NOINHERIT)
--
-- Nothing is granted on app_context or app_locks, and nobody gets DROP (so
-- no TRUNCATE), ALTER, CREATE or GRANT OPTION.

GRANT SELECT ON app_runtime_ping TO {{login_app}};

-- ------------------------------------------------------------------ service
-- Full row access, as BYPASSRLS gave, except where a procedure enforces a rule:
-- deleting roles or accounts goes through remove_user_role / delete_auth_user.
GRANT SELECT, INSERT, UPDATE, DELETE ON ai_conversations TO {{role_service}};
GRANT SELECT, INSERT, UPDATE, DELETE ON ai_global_usage TO {{role_service}};
GRANT SELECT, INSERT, UPDATE, DELETE ON ai_inflight TO {{role_service}};
GRANT SELECT, INSERT, UPDATE, DELETE ON ai_prompt_versions TO {{role_service}};
GRANT SELECT, INSERT, UPDATE, DELETE ON ai_quota_settings TO {{role_service}};
GRANT SELECT, INSERT, UPDATE, DELETE ON ai_rate_buckets TO {{role_service}};
GRANT SELECT, INSERT, UPDATE, DELETE ON ai_usage_events TO {{role_service}};
GRANT SELECT, INSERT, UPDATE, DELETE ON audit_log TO {{role_service}};
GRANT SELECT, INSERT, UPDATE, DELETE ON calculator_sessions TO {{role_service}};
GRANT SELECT, INSERT, UPDATE, DELETE ON calculator_submissions TO {{role_service}};
GRANT SELECT, INSERT, UPDATE, DELETE ON dataset_versions TO {{role_service}};
GRANT SELECT, INSERT, UPDATE, DELETE ON hardware TO {{role_service}};
GRANT SELECT, INSERT, UPDATE, DELETE ON hardware_categories TO {{role_service}};
GRANT SELECT, INSERT, UPDATE, DELETE ON laboratories TO {{role_service}};
GRANT SELECT, INSERT, UPDATE, DELETE ON parameter_groups TO {{role_service}};
GRANT SELECT, INSERT, UPDATE, DELETE ON parameters TO {{role_service}};
GRANT SELECT, INSERT, UPDATE, DELETE ON profiles TO {{role_service}};
GRANT SELECT, INSERT, UPDATE, DELETE ON sales_report_recipients TO {{role_service}};
GRANT SELECT, INSERT, UPDATE, DELETE ON settings TO {{role_service}};
GRANT SELECT, INSERT, UPDATE, DELETE ON sub_labs TO {{role_service}};
GRANT SELECT, INSERT, UPDATE, DELETE ON uploaded_files TO {{role_service}};
GRANT SELECT, INSERT, UPDATE, DELETE ON email_deliveries TO {{role_service}};
GRANT SELECT, INSERT ON user_roles TO {{role_service}};
GRANT SELECT, INSERT, UPDATE ON auth_users TO {{role_service}};
-- Account administration: disable accounts and revoke their sessions, issue
-- activation and reset tokens, see whether an account has a password. Never
-- password hashes or two-step secrets.
GRANT SELECT, DELETE ON auth_sessions TO {{role_service}};
GRANT SELECT (id, user_id, provider_id, created_at) ON auth_accounts TO {{role_service}};
GRANT SELECT, INSERT, DELETE ON auth_verifications TO {{role_service}};

GRANT EXECUTE ON PROCEDURE has_role TO {{role_service}};
GRANT EXECUTE ON PROCEDURE is_super_admin TO {{role_service}};
GRANT EXECUTE ON PROCEDURE is_security_auditor TO {{role_service}};
GRANT EXECUTE ON PROCEDURE can_view_admin TO {{role_service}};
GRANT EXECUTE ON PROCEDURE publish_dataset_version TO {{role_service}};
GRANT EXECUTE ON PROCEDURE activate_ai_prompt TO {{role_service}};
GRANT EXECUTE ON PROCEDURE remove_user_role TO {{role_service}};
GRANT EXECUTE ON PROCEDURE delete_auth_user TO {{role_service}};
-- Finding 4301: quota reservation is server-only, never callable from a user context.
GRANT EXECUTE ON PROCEDURE ai_reserve_quota TO {{role_service}};
GRANT EXECUTE ON PROCEDURE ai_release_quota TO {{role_service}};
GRANT EXECUTE ON PROCEDURE ai_quota_cleanup TO {{role_service}};

-- ------------------------------------------------------------ authenticated
-- Only the staff views and procedures; no table privilege at all.
GRANT EXECUTE ON PROCEDURE app_set_user TO {{role_authenticated}};
GRANT EXECUTE ON PROCEDURE app_clear_user TO {{role_authenticated}};
GRANT EXECUTE ON PROCEDURE has_role TO {{role_authenticated}};
GRANT EXECUTE ON PROCEDURE is_super_admin TO {{role_authenticated}};
GRANT EXECUTE ON PROCEDURE is_security_auditor TO {{role_authenticated}};
GRANT EXECUTE ON PROCEDURE can_view_admin TO {{role_authenticated}};
GRANT EXECUTE ON PROCEDURE publish_dataset_version TO {{role_authenticated}};
GRANT EXECUTE ON PROCEDURE activate_ai_prompt TO {{role_authenticated}};

GRANT SELECT ON staff_read_ai_quota_settings TO {{role_authenticated}};
GRANT SELECT ON staff_read_ai_global_usage TO {{role_authenticated}};
GRANT SELECT ON staff_read_ai_usage_events TO {{role_authenticated}};
GRANT SELECT ON staff_read_sales_report_recipients TO {{role_authenticated}};
GRANT SELECT ON staff_read_settings TO {{role_authenticated}};
GRANT SELECT ON staff_read_audit_log TO {{role_authenticated}};
GRANT SELECT ON staff_read_ai_prompt_versions TO {{role_authenticated}};
GRANT SELECT ON staff_read_dataset_versions TO {{role_authenticated}};
GRANT SELECT ON staff_read_hardware TO {{role_authenticated}};
GRANT SELECT ON staff_read_hardware_categories TO {{role_authenticated}};
GRANT SELECT ON staff_read_laboratories TO {{role_authenticated}};
GRANT SELECT ON staff_read_parameter_groups TO {{role_authenticated}};
GRANT SELECT ON staff_read_parameters TO {{role_authenticated}};
GRANT SELECT ON staff_read_sub_labs TO {{role_authenticated}};
GRANT SELECT ON staff_read_uploaded_files TO {{role_authenticated}};
GRANT SELECT ON staff_read_profiles TO {{role_authenticated}};
GRANT SELECT ON staff_read_user_roles TO {{role_authenticated}};

GRANT SELECT, INSERT, UPDATE, DELETE ON staff_write_settings TO {{role_authenticated}};
GRANT SELECT, INSERT, UPDATE, DELETE ON staff_write_ai_prompt_versions TO {{role_authenticated}};
GRANT SELECT, INSERT, UPDATE, DELETE ON staff_write_dataset_versions TO {{role_authenticated}};
GRANT SELECT, INSERT, UPDATE, DELETE ON staff_write_hardware TO {{role_authenticated}};
GRANT SELECT, INSERT, UPDATE, DELETE ON staff_write_hardware_categories TO {{role_authenticated}};
GRANT SELECT, INSERT, UPDATE, DELETE ON staff_write_laboratories TO {{role_authenticated}};
GRANT SELECT, INSERT, UPDATE, DELETE ON staff_write_parameter_groups TO {{role_authenticated}};
GRANT SELECT, INSERT, UPDATE, DELETE ON staff_write_parameters TO {{role_authenticated}};
GRANT SELECT, INSERT, UPDATE, DELETE ON staff_write_sub_labs TO {{role_authenticated}};
GRANT SELECT, INSERT, UPDATE, DELETE ON staff_write_uploaded_files TO {{role_authenticated}};
GRANT SELECT, INSERT, UPDATE, DELETE ON staff_write_sales_report_recipients TO {{role_authenticated}};
GRANT SELECT, UPDATE ON staff_write_ai_quota_settings TO {{role_authenticated}};
GRANT SELECT, INSERT, UPDATE, DELETE ON staff_write_profiles TO {{role_authenticated}};

-- --------------------------------------------------------------------- auth
-- The sign-in tables, and the identity columns of auth_users. It cannot
-- create users, change ids, emails or the disabled flag, and sees no
-- application data.
GRANT SELECT ON auth_users TO {{role_auth}};
GRANT UPDATE (name, email_verified, image, two_factor_enabled, updated_at) ON auth_users TO {{role_auth}};
GRANT SELECT, INSERT, UPDATE, DELETE ON auth_sessions TO {{role_auth}};
GRANT SELECT, INSERT, UPDATE, DELETE ON auth_accounts TO {{role_auth}};
GRANT SELECT, INSERT, UPDATE, DELETE ON auth_verifications TO {{role_auth}};
GRANT SELECT, INSERT, UPDATE, DELETE ON auth_two_factors TO {{role_auth}};
GRANT SELECT, INSERT, UPDATE, DELETE ON auth_rate_limits TO {{role_auth}};
