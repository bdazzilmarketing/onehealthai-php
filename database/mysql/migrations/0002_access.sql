-- Access layer: the per-transaction user context, the role checks, the views
-- signed-in staff read and write through, and the stored procedures that
-- replace PostgreSQL's SECURITY DEFINER functions and the last-Super-Admin
-- trigger. Grants are in 0003_grants.sql.
--
-- No stored functions and no triggers: with binary logging on (as on most
-- managed servers) creating either needs SUPER or
-- log_bin_trust_function_creators, which a hosted database login does not
-- have. Views and procedures need neither. Every view and procedure runs with
-- the rights of the migration login that defines it (SQL SECURITY DEFINER), so
-- the runtime roles need privileges on the view or procedure only, never on
-- the tables behind it.

-- --------------------------------------------------------- user context

-- Replaces auth.uid() / app.user_id. App\Database\Db calls app_set_user()
-- inside each signed-in transaction and app_clear_user() before it ends, so
-- the row is never committed: it exists only inside that transaction, as
-- set_config('app.user_id', ..., true) did. The runtime roles cannot read or
-- write this table; only the two procedures can.
CREATE TABLE app_context (
  connection_id BIGINT UNSIGNED NOT NULL,
  user_id {{uuid}} NOT NULL,
  PRIMARY KEY (connection_id)
) {{table}};

-- Row locks that serialise the procedures below for the length of a
-- transaction (pg_advisory_xact_lock in the original).
CREATE TABLE app_locks (
  name VARCHAR(64) NOT NULL,
  PRIMARY KEY (name)
) {{table}};
INSERT INTO app_locks (name) VALUES ('activate_ai_prompt'), ('ai_reserve_quota'), ('super_admin_roles');

-- The runtime login can open the database only if it holds some privilege in
-- it; this one-row table is that privilege. It holds no data.
CREATE TABLE app_runtime_ping (
  ok TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (ok)
) {{table}};
INSERT INTO app_runtime_ping (ok) VALUES (1);

DELIMITER $$

CREATE PROCEDURE app_set_user(IN p_user_id CHAR(36))
  MODIFIES SQL DATA SQL SECURITY DEFINER
BEGIN
  -- Fail closed on anything that is not a UUID, as ::uuid did.
  IF p_user_id IS NULL OR p_user_id NOT REGEXP '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$' THEN
    SIGNAL SQLSTATE '22P02' SET MESSAGE_TEXT = 'invalid input syntax for type uuid';
  END IF;
  REPLACE INTO app_context (connection_id, user_id) VALUES (CONNECTION_ID(), LOWER(p_user_id));
END$$

CREATE PROCEDURE app_clear_user()
  MODIFIES SQL DATA SQL SECURITY DEFINER
BEGIN
  DELETE FROM app_context WHERE connection_id = CONNECTION_ID();
END$$

-- ----------------------------------------------------------- role checks
-- has_role, is_super_admin, is_security_auditor, can_view_admin: one row,
-- one column `v` (1 or 0).

CREATE PROCEDURE has_role(IN p_user_id CHAR(36), IN p_role VARCHAR(32))
  READS SQL DATA SQL SECURITY DEFINER
BEGIN
  SELECT EXISTS (SELECT 1 FROM user_roles WHERE user_id = p_user_id AND role = p_role) AS v;
END$$

CREATE PROCEDURE is_super_admin(IN p_user_id CHAR(36))
  READS SQL DATA SQL SECURITY DEFINER
BEGIN
  SELECT EXISTS (SELECT 1 FROM user_roles WHERE user_id = p_user_id AND role = 'super_admin') AS v;
END$$

CREATE PROCEDURE is_security_auditor(IN p_user_id CHAR(36))
  READS SQL DATA SQL SECURITY DEFINER
BEGIN
  SELECT EXISTS (SELECT 1 FROM user_roles WHERE user_id = p_user_id AND role = 'security_auditor') AS v;
END$$

CREATE PROCEDURE can_view_admin(IN p_user_id CHAR(36))
  READS SQL DATA SQL SECURITY DEFINER
BEGIN
  SELECT EXISTS (SELECT 1 FROM user_roles WHERE user_id = p_user_id
    AND role IN ('admin', 'super_admin', 'security_auditor')) AS v;
END$$

-- --------------------------------------------------- sensitive writes

-- publish_dataset_version(uuid) as amended by 0008: admin or super admin.
CREATE PROCEDURE publish_dataset_version(IN p_version_id CHAR(36))
  MODIFIES SQL DATA SQL SECURITY DEFINER
BEGIN
  DECLARE v_type VARCHAR(16) DEFAULT NULL;
  DECLARE v_status VARCHAR(32) DEFAULT NULL;
  DECLARE v_errors INT DEFAULT 0;
  DECLARE v_uid CHAR(36) DEFAULT NULL;

  SELECT user_id INTO v_uid FROM app_context WHERE connection_id = CONNECTION_ID();
  IF v_uid IS NULL OR NOT EXISTS (SELECT 1 FROM user_roles WHERE user_id = v_uid AND role IN ('admin', 'super_admin')) THEN
    SIGNAL SQLSTATE 'P0001' SET MESSAGE_TEXT = 'Forbidden: admin role required';
  END IF;

  SELECT workbook_type, status, COALESCE(CAST(JSON_VALUE(validation_summary, '$.criticalErrors') AS SIGNED), 0)
    INTO v_type, v_status, v_errors
    FROM dataset_versions WHERE id = p_version_id FOR UPDATE;

  IF v_type IS NULL THEN
    SIGNAL SQLSTATE 'P0001' SET MESSAGE_TEXT = 'Dataset version not found';
  END IF;
  IF v_status NOT IN ('validated', 'archived') THEN
    SIGNAL SQLSTATE 'P0001' SET MESSAGE_TEXT = 'Only validated or archived versions can be published';
  END IF;
  IF v_errors > 0 THEN
    SIGNAL SQLSTATE 'P0001' SET MESSAGE_TEXT = 'Dataset has critical validation errors';
  END IF;

  UPDATE dataset_versions
     SET status = 'archived', superseded_at = NOW(6), updated_at = NOW(6)
   WHERE workbook_type = v_type AND status = 'published';

  UPDATE dataset_versions
     SET status = 'published', published_at = NOW(6), published_by = v_uid, updated_at = NOW(6)
   WHERE id = p_version_id;
END$$

-- activate_ai_prompt(uuid): admin or super admin.
CREATE PROCEDURE activate_ai_prompt(IN p_prompt_id CHAR(36))
  MODIFIES SQL DATA SQL SECURITY DEFINER
BEGIN
  DECLARE v_uid CHAR(36) DEFAULT NULL;
  DECLARE v_found INT DEFAULT 0;
  DECLARE v_status VARCHAR(16);
  DECLARE v_text MEDIUMTEXT;
  DECLARE v_model VARCHAR(255);
  DECLARE v_active INT;
  DECLARE v_lock VARCHAR(64);

  SELECT user_id INTO v_uid FROM app_context WHERE connection_id = CONNECTION_ID();
  IF v_uid IS NULL OR NOT EXISTS (SELECT 1 FROM user_roles WHERE user_id = v_uid AND role IN ('admin', 'super_admin')) THEN
    SIGNAL SQLSTATE '42501' SET MESSAGE_TEXT = 'Forbidden: admin role required';
  END IF;

  -- Serialise concurrent activations so two requests can never interleave.
  SELECT name INTO v_lock FROM app_locks WHERE name = 'activate_ai_prompt' FOR UPDATE;

  SELECT COUNT(*), MAX(status), MAX(prompt_text), MAX(model) INTO v_found, v_status, v_text, v_model
    FROM ai_prompt_versions WHERE id = p_prompt_id FOR UPDATE;
  IF v_found = 0 THEN
    SIGNAL SQLSTATE 'P0002' SET MESSAGE_TEXT = 'PROMPT_NOT_FOUND';
  END IF;
  IF v_status <> 'active' THEN
    IF v_status NOT IN ('draft', 'archived') THEN
      SIGNAL SQLSTATE '22023' SET MESSAGE_TEXT = 'PROMPT_NOT_ELIGIBLE';
    END IF;
    IF TRIM(COALESCE(v_text, '')) = '' OR TRIM(COALESCE(v_model, '')) = '' THEN
      SIGNAL SQLSTATE '22023' SET MESSAGE_TEXT = 'PROMPT_INVALID';
    END IF;

    UPDATE ai_prompt_versions SET status = 'archived' WHERE status = 'active' AND id <> p_prompt_id;
    UPDATE ai_prompt_versions SET status = 'active', activated_at = NOW(6), activated_by = v_uid WHERE id = p_prompt_id;

    SELECT COUNT(*) INTO v_active FROM ai_prompt_versions WHERE status = 'active';
    IF v_active <> 1 THEN
      SIGNAL SQLSTATE 'P0001' SET MESSAGE_TEXT = 'PROMPT_ACTIVATION_FAILED';
    END IF;
  END IF;
END$$

-- protect_last_super_admin(): PostgreSQL ran it as a BEFORE DELETE trigger
-- on user_roles. Here nobody may delete from user_roles or auth_users
-- directly (0003 grants neither); these procedures are the only way, and
-- they refuse to remove the last Super Admin. They also cover the cascade
-- from auth_users to user_roles, which would bypass a trigger in MySQL.
CREATE PROCEDURE remove_user_role(IN p_user_id CHAR(36), IN p_role VARCHAR(32))
  MODIFIES SQL DATA SQL SECURITY DEFINER
BEGIN
  DECLARE v_lock VARCHAR(64);
  SELECT name INTO v_lock FROM app_locks WHERE name = 'super_admin_roles' FOR UPDATE;
  IF p_role = 'super_admin' AND NOT EXISTS (
    SELECT 1 FROM user_roles WHERE role = 'super_admin' AND NOT (user_id = p_user_id)
  ) AND EXISTS (SELECT 1 FROM user_roles WHERE role = 'super_admin' AND user_id = p_user_id) THEN
    SIGNAL SQLSTATE 'P0001' SET MESSAGE_TEXT = 'Cannot remove the last Super Admin';
  END IF;
  DELETE FROM user_roles WHERE user_id = p_user_id AND role = p_role;
  SELECT ROW_COUNT() AS deleted;
END$$

CREATE PROCEDURE delete_auth_user(IN p_user_id CHAR(36))
  MODIFIES SQL DATA SQL SECURITY DEFINER
BEGIN
  DECLARE v_lock VARCHAR(64);
  SELECT name INTO v_lock FROM app_locks WHERE name = 'super_admin_roles' FOR UPDATE;
  IF EXISTS (SELECT 1 FROM user_roles WHERE role = 'super_admin' AND user_id = p_user_id)
     AND NOT EXISTS (SELECT 1 FROM user_roles WHERE role = 'super_admin' AND NOT (user_id = p_user_id)) THEN
    SIGNAL SQLSTATE 'P0001' SET MESSAGE_TEXT = 'Cannot remove the last Super Admin';
  END IF;
  DELETE FROM auth_users WHERE id = p_user_id;
  SELECT ROW_COUNT() AS deleted;
END$$

-- ------------------------------------------------------------ AI quota

-- ai_reserve_quota(text, text, integer, text, text). The three-argument form
-- of the original is this procedure with NULL rollover identifiers. Answers
-- one row, column `result`, holding the same JSON text as the original.
CREATE PROCEDURE ai_reserve_quota(
  IN p_visitor VARCHAR(255), IN p_ip VARCHAR(255), IN p_est_tokens INT,
  IN p_ip_previous VARCHAR(255), IN p_ip_next VARCHAR(255))
  MODIFIES SQL DATA SQL SECURITY DEFINER
proc: BEGIN
  DECLARE v_lock VARCHAR(64);
  DECLARE v_now DATETIME(6);
  DECLARE v_day DATE;
  DECLARE v_m DATETIME(6);
  DECLARE v_h DATETIME(6);
  DECLARE v_d DATETIME(6);
  DECLARE s_m INT;
  DECLARE s_h INT;
  DECLARE s_d INT;
  DECLARE v_limit VARCHAR(32) DEFAULT NULL;
  DECLARE v_retry INT DEFAULT 0;
  DECLARE v_count INT;
  DECLARE v_id CHAR(36);
  DECLARE v_last DATETIME(6);
  DECLARE v_oldest DATETIME(6);
  DECLARE v_ip1 VARCHAR(255);
  DECLARE v_ip2 VARCHAR(255);
  DECLARE v_ip3 VARCHAR(255);
  -- settings
  DECLARE s_found INT DEFAULT 0;
  DECLARE s_enabled TINYINT;
  DECLARE s_vpm INT; DECLARE s_vph INT; DECLARE s_vpd INT;
  DECLARE s_ipm INT; DECLARE s_iph INT; DECLARE s_ipd INT;
  DECLARE s_cv INT; DECLARE s_ci INT;
  DECLARE s_grpd INT; DECLARE s_gtpd BIGINT;
  DECLARE s_roll_limit INT; DECLARE s_roll_window INT; DECLARE s_min_interval INT;
  -- today's usage
  DECLARE g_requests INT;
  DECLARE g_reserved BIGINT;

  IF p_visitor IS NULL OR CHAR_LENGTH(p_visitor) < 16 OR p_ip IS NULL OR CHAR_LENGTH(p_ip) < 16
     OR p_est_tokens IS NULL OR p_est_tokens < 1 OR p_est_tokens > 2000000 THEN
    SIGNAL SQLSTATE 'P0001' SET MESSAGE_TEXT = 'invalid quota request';
  END IF;
  -- One transaction-scoped lock across ALL days, not an identifier-derived lock.
  SELECT name INTO v_lock FROM app_locks WHERE name = 'ai_reserve_quota' FOR UPDATE;
  -- Read real time AFTER waiting (SYSDATE, not the statement's start time).
  SET v_now = SYSDATE(6);
  SET v_day = DATE(v_now);
  SET v_m = CAST(DATE_FORMAT(v_now, '%Y-%m-%d %H:%i:00') AS DATETIME(6));
  SET v_h = CAST(DATE_FORMAT(v_now, '%Y-%m-%d %H:00:00') AS DATETIME(6));
  SET v_d = CAST(v_day AS DATETIME(6));
  SET s_m = GREATEST(1, CEIL(TIMESTAMPDIFF(MICROSECOND, v_now, v_m + INTERVAL 1 MINUTE) / 1000000));
  SET s_h = GREATEST(1, CEIL(TIMESTAMPDIFF(MICROSECOND, v_now, v_h + INTERVAL 1 HOUR) / 1000000));
  SET s_d = GREATEST(1, CEIL(TIMESTAMPDIFF(MICROSECOND, v_now, v_d + INTERVAL 1 DAY) / 1000000));

  SELECT COUNT(*), MAX(enabled), MAX(visitor_per_minute), MAX(visitor_per_hour), MAX(visitor_per_day),
         MAX(ip_per_minute), MAX(ip_per_hour), MAX(ip_per_day), MAX(concurrent_per_visitor), MAX(concurrent_per_ip),
         MAX(global_requests_per_day), MAX(global_tokens_per_day),
         MAX(ip_rolling_limit), MAX(ip_rolling_window_seconds), MAX(visitor_min_interval_seconds)
    INTO s_found, s_enabled, s_vpm, s_vph, s_vpd, s_ipm, s_iph, s_ipd, s_cv, s_ci, s_grpd, s_gtpd,
         s_roll_limit, s_roll_window, s_min_interval
    FROM ai_quota_settings WHERE id = 1;
  IF s_found = 0 THEN
    SIGNAL SQLSTATE 'P0001' SET MESSAGE_TEXT = 'quota settings missing';
  END IF;
  IF (s_roll_limit IS NULL) <> (s_roll_window IS NULL) THEN
    SIGNAL SQLSTATE 'P0001' SET MESSAGE_TEXT = 'incomplete rolling quota settings';
  END IF;
  IF p_ip_previous IS NULL AND p_ip_next IS NULL AND s_roll_limit IS NULL THEN
    -- Legacy callers allowed only while rolling limits are off.
    SET v_ip1 = p_ip; SET v_ip2 = p_ip; SET v_ip3 = p_ip;
  ELSE
    IF p_ip_previous IS NULL OR CHAR_LENGTH(p_ip_previous) < 16
       OR p_ip_next IS NULL OR CHAR_LENGTH(p_ip_next) < 16
       OR p_ip_previous = p_ip OR p_ip_next = p_ip OR p_ip_previous = p_ip_next THEN
      SIGNAL SQLSTATE 'P0001' SET MESSAGE_TEXT = 'network rollover identifiers missing or invalid';
    END IF;
    SET v_ip1 = p_ip_previous; SET v_ip2 = p_ip; SET v_ip3 = p_ip_next;
  END IF;

  INSERT INTO ai_global_usage (day) VALUES (v_day) ON DUPLICATE KEY UPDATE day = day;
  SELECT requests, reserved_tokens INTO g_requests, g_reserved FROM ai_global_usage WHERE day = v_day FOR UPDATE;

  IF NOT s_enabled THEN
    SET v_limit = 'disabled'; SET v_retry = 3600;
  END IF;

  IF v_limit IS NULL THEN
    SELECT COUNT(*) INTO v_count FROM ai_inflight
     WHERE visitor_hash = p_visitor AND released_at IS NULL AND created_at > v_now - INTERVAL 120 SECOND;
    IF v_count >= s_cv THEN SET v_limit = 'concurrent_visitor'; SET v_retry = 5; END IF;
  END IF;
  IF v_limit IS NULL THEN
    SELECT COUNT(*) INTO v_count FROM ai_inflight
     WHERE ip_hash IN (v_ip1, v_ip2, v_ip3) AND released_at IS NULL AND created_at > v_now - INTERVAL 120 SECOND;
    IF v_count >= s_ci THEN SET v_limit = 'concurrent_ip'; SET v_retry = 5; END IF;
  END IF;
  -- Minimum spacing between admitted turns for one visitor (NULL = off).
  IF v_limit IS NULL AND s_min_interval IS NOT NULL THEN
    SELECT MAX(created_at) INTO v_last FROM ai_inflight WHERE visitor_hash = p_visitor;
    IF v_last IS NOT NULL AND v_last > v_now - INTERVAL s_min_interval SECOND THEN
      SET v_limit = 'visitor_interval';
      SET v_retry = GREATEST(1, CEIL(TIMESTAMPDIFF(MICROSECOND, v_now, v_last + INTERVAL s_min_interval SECOND) / 1000000));
    END IF;
  END IF;
  -- Rolling (sliding) network window, independent of browser cookies (NULL = off).
  IF v_limit IS NULL AND s_roll_limit IS NOT NULL AND s_roll_window IS NOT NULL THEN
    SELECT COUNT(*), MIN(created_at) INTO v_count, v_oldest FROM ai_inflight
     WHERE ip_hash IN (v_ip1, v_ip2, v_ip3) AND created_at > v_now - INTERVAL s_roll_window SECOND;
    IF v_count >= s_roll_limit THEN
      SET v_limit = 'ip_rolling';
      SET v_retry = GREATEST(1, CEIL(TIMESTAMPDIFF(MICROSECOND, v_now, v_oldest + INTERVAL s_roll_window SECOND) / 1000000));
    END IF;
  END IF;
  IF v_limit IS NULL AND g_requests >= s_grpd THEN
    SET v_limit = 'global_requests'; SET v_retry = s_d;
  END IF;
  IF v_limit IS NULL AND g_reserved + p_est_tokens > s_gtpd THEN
    SET v_limit = 'global_budget'; SET v_retry = s_d;
  END IF;

  IF v_limit IS NULL THEN
    SELECT COALESCE(MAX(count), 0) INTO v_count FROM ai_rate_buckets WHERE scope = 'visitor' AND key_hash = p_visitor AND window_kind = 'm' AND window_start = v_m;
    IF v_count >= s_vpm THEN SET v_limit = 'visitor_minute'; SET v_retry = s_m; END IF;
  END IF;
  IF v_limit IS NULL THEN
    SELECT COALESCE(MAX(count), 0) INTO v_count FROM ai_rate_buckets WHERE scope = 'visitor' AND key_hash = p_visitor AND window_kind = 'h' AND window_start = v_h;
    IF v_count >= s_vph THEN SET v_limit = 'visitor_hour'; SET v_retry = s_h; END IF;
  END IF;
  IF v_limit IS NULL THEN
    SELECT COALESCE(MAX(count), 0) INTO v_count FROM ai_rate_buckets WHERE scope = 'visitor' AND key_hash = p_visitor AND window_kind = 'd' AND window_start = v_d;
    IF v_count >= s_vpd THEN SET v_limit = 'visitor_day'; SET v_retry = s_d; END IF;
  END IF;
  IF v_limit IS NULL THEN
    SELECT COALESCE(MAX(count), 0) INTO v_count FROM ai_rate_buckets WHERE scope = 'ip' AND key_hash = p_ip AND window_kind = 'm' AND window_start = v_m;
    IF v_count >= s_ipm THEN SET v_limit = 'ip_minute'; SET v_retry = s_m; END IF;
  END IF;
  IF v_limit IS NULL THEN
    SELECT COALESCE(MAX(count), 0) INTO v_count FROM ai_rate_buckets WHERE scope = 'ip' AND key_hash = p_ip AND window_kind = 'h' AND window_start = v_h;
    IF v_count >= s_iph THEN SET v_limit = 'ip_hour'; SET v_retry = s_h; END IF;
  END IF;
  IF v_limit IS NULL THEN
    SELECT COALESCE(MAX(count), 0) INTO v_count FROM ai_rate_buckets WHERE scope = 'ip' AND key_hash = p_ip AND window_kind = 'd' AND window_start = v_d;
    IF v_count >= s_ipd THEN SET v_limit = 'ip_day'; SET v_retry = s_d; END IF;
  END IF;

  IF v_limit IS NOT NULL THEN
    UPDATE ai_global_usage SET rejected = rejected + 1 WHERE day = v_day;
    -- jsonb key order: shorter keys first.
    SELECT CONCAT('{"ok": false, "limit": "', v_limit, '", "retry_after": ', v_retry, '}') AS result;
    LEAVE proc;
  END IF;

  INSERT INTO ai_rate_buckets (scope, key_hash, window_kind, window_start, count) VALUES
    ('visitor', p_visitor, 'm', v_m, 1), ('visitor', p_visitor, 'h', v_h, 1), ('visitor', p_visitor, 'd', v_d, 1),
    ('ip', p_ip, 'm', v_m, 1), ('ip', p_ip, 'h', v_h, 1), ('ip', p_ip, 'd', v_d, 1)
  ON DUPLICATE KEY UPDATE count = count + 1;

  UPDATE ai_global_usage
     SET requests = requests + 1, reserved_tokens = reserved_tokens + p_est_tokens
   WHERE day = v_day;

  SET v_id = LOWER(CONCAT(HEX(RANDOM_BYTES(4)), '-', HEX(RANDOM_BYTES(2)), '-4', SUBSTR(HEX(RANDOM_BYTES(2)), 2), '-',
    HEX(8 | (ASCII(RANDOM_BYTES(1)) & 3)), SUBSTR(HEX(RANDOM_BYTES(2)), 2), '-', HEX(RANDOM_BYTES(6))));
  INSERT INTO ai_inflight (id, visitor_hash, ip_hash, day, reserved_tokens, created_at)
  VALUES (v_id, p_visitor, p_ip, v_day, p_est_tokens, v_now);

  SELECT CONCAT('{"ok": true, "reservation_id": "', v_id, '"}') AS result;
END$$

CREATE PROCEDURE ai_release_quota(IN p_reservation CHAR(36), IN p_actual_tokens INT)
  MODIFIES SQL DATA SQL SECURITY DEFINER
proc: BEGIN
  DECLARE v_day DATE DEFAULT NULL;
  DECLARE v_reserved INT;
  SELECT day, reserved_tokens INTO v_day, v_reserved FROM ai_inflight
   WHERE id = p_reservation AND NOT reconciled FOR UPDATE;
  IF v_day IS NULL THEN LEAVE proc; END IF;
  UPDATE ai_inflight
     SET released_at = COALESCE(released_at, NOW(6)), actual_tokens = p_actual_tokens, reconciled = 1
   WHERE id = p_reservation;
  IF p_actual_tokens IS NOT NULL AND p_actual_tokens >= 0 THEN
    UPDATE ai_global_usage
       SET reserved_tokens = GREATEST(0, reserved_tokens - v_reserved + p_actual_tokens),
           actual_tokens = actual_tokens + p_actual_tokens
     WHERE day = v_day;
  END IF;
END$$

CREATE PROCEDURE ai_quota_cleanup()
  MODIFIES SQL DATA SQL SECURITY DEFINER
BEGIN
  DELETE FROM ai_rate_buckets WHERE window_start < NOW(6) - INTERVAL 2 DAY;
  DELETE FROM ai_inflight WHERE created_at < NOW(6) - INTERVAL 2 DAY;
  DELETE FROM ai_conversations WHERE updated_at < NOW(6) - INTERVAL 2 HOUR;
  DELETE FROM ai_usage_events WHERE created_at < NOW(6) - INTERVAL 30 DAY;
  DELETE FROM ai_global_usage WHERE day < UTC_DATE() - INTERVAL 400 DAY;
END$$

DELIMITER ;

-- ----------------------------------------------------------- staff views
-- The row-level security policies for signed-in staff, one view per access
-- level. The signed-in role has no privilege on the tables themselves.
--
--   staff_read_<table>   SELECT only. Rows the PostgreSQL SELECT policies
--                        admitted: for catalog, settings, prompts, audit, AI
--                        usage and recipients, any admin viewer (admin, super
--                        admin or security auditor); for profiles and
--                        user_roles, the user's own rows or a super admin.
--   staff_write_<table>  The rows the ALL/INSERT/UPDATE/DELETE policies
--                        admitted (admin or super admin; for profiles, the
--                        user's own row). WITH CHECK OPTION refuses an INSERT
--                        or UPDATE whose result the view would not show, as
--                        WITH CHECK did.
--
-- The conditions read the user from app_context, so they hold only inside a
-- transaction that App\Database\Db opened for that user.

CREATE SQL SECURITY DEFINER VIEW staff_read_ai_quota_settings AS
  SELECT * FROM ai_quota_settings WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin', 'security_auditor'));
CREATE SQL SECURITY DEFINER VIEW staff_read_ai_global_usage AS
  SELECT * FROM ai_global_usage WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin', 'security_auditor'));
CREATE SQL SECURITY DEFINER VIEW staff_read_ai_usage_events AS
  SELECT * FROM ai_usage_events WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin', 'security_auditor'));
CREATE SQL SECURITY DEFINER VIEW staff_read_sales_report_recipients AS
  SELECT * FROM sales_report_recipients WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin', 'security_auditor'));
CREATE SQL SECURITY DEFINER VIEW staff_read_settings AS
  SELECT * FROM settings WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin', 'security_auditor'));
CREATE SQL SECURITY DEFINER VIEW staff_read_audit_log AS
  SELECT * FROM audit_log WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin', 'security_auditor'));
CREATE SQL SECURITY DEFINER VIEW staff_read_ai_prompt_versions AS
  SELECT * FROM ai_prompt_versions WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin', 'security_auditor'));
CREATE SQL SECURITY DEFINER VIEW staff_read_dataset_versions AS
  SELECT * FROM dataset_versions WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin', 'security_auditor'));
CREATE SQL SECURITY DEFINER VIEW staff_read_hardware AS
  SELECT * FROM hardware WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin', 'security_auditor'));
CREATE SQL SECURITY DEFINER VIEW staff_read_hardware_categories AS
  SELECT * FROM hardware_categories WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin', 'security_auditor'));
CREATE SQL SECURITY DEFINER VIEW staff_read_laboratories AS
  SELECT * FROM laboratories WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin', 'security_auditor'));
CREATE SQL SECURITY DEFINER VIEW staff_read_parameter_groups AS
  SELECT * FROM parameter_groups WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin', 'security_auditor'));
CREATE SQL SECURITY DEFINER VIEW staff_read_parameters AS
  SELECT * FROM parameters WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin', 'security_auditor'));
CREATE SQL SECURITY DEFINER VIEW staff_read_sub_labs AS
  SELECT * FROM sub_labs WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin', 'security_auditor'));
CREATE SQL SECURITY DEFINER VIEW staff_read_uploaded_files AS
  SELECT * FROM uploaded_files WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin', 'security_auditor'));
CREATE SQL SECURITY DEFINER VIEW staff_read_profiles AS
  SELECT * FROM profiles p
   WHERE p.id = (SELECT c.user_id FROM app_context c WHERE c.connection_id = CONNECTION_ID())
      OR EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
                  WHERE c.connection_id = CONNECTION_ID() AND r.role = 'super_admin');
CREATE SQL SECURITY DEFINER VIEW staff_read_user_roles AS
  SELECT ur.* FROM user_roles ur
   WHERE ur.user_id = (SELECT c.user_id FROM app_context c WHERE c.connection_id = CONNECTION_ID())
      OR EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
                  WHERE c.connection_id = CONNECTION_ID() AND r.role = 'super_admin');

CREATE SQL SECURITY DEFINER VIEW staff_write_settings AS
  SELECT * FROM settings WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin')) WITH CHECK OPTION;
CREATE SQL SECURITY DEFINER VIEW staff_write_ai_prompt_versions AS
  SELECT * FROM ai_prompt_versions WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin')) WITH CHECK OPTION;
CREATE SQL SECURITY DEFINER VIEW staff_write_dataset_versions AS
  SELECT * FROM dataset_versions WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin')) WITH CHECK OPTION;
CREATE SQL SECURITY DEFINER VIEW staff_write_hardware AS
  SELECT * FROM hardware WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin')) WITH CHECK OPTION;
CREATE SQL SECURITY DEFINER VIEW staff_write_hardware_categories AS
  SELECT * FROM hardware_categories WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin')) WITH CHECK OPTION;
CREATE SQL SECURITY DEFINER VIEW staff_write_laboratories AS
  SELECT * FROM laboratories WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin')) WITH CHECK OPTION;
CREATE SQL SECURITY DEFINER VIEW staff_write_parameter_groups AS
  SELECT parameter_groups.*, sub_lab_key FROM parameter_groups WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin')) WITH CHECK OPTION;
CREATE SQL SECURITY DEFINER VIEW staff_write_parameters AS
  SELECT * FROM parameters WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin')) WITH CHECK OPTION;
CREATE SQL SECURITY DEFINER VIEW staff_write_sub_labs AS
  SELECT * FROM sub_labs WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin')) WITH CHECK OPTION;
CREATE SQL SECURITY DEFINER VIEW staff_write_uploaded_files AS
  SELECT * FROM uploaded_files WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin')) WITH CHECK OPTION;
CREATE SQL SECURITY DEFINER VIEW staff_write_sales_report_recipients AS
  SELECT * FROM sales_report_recipients WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin')) WITH CHECK OPTION;
CREATE SQL SECURITY DEFINER VIEW staff_write_ai_quota_settings AS
  SELECT * FROM ai_quota_settings WHERE EXISTS (SELECT 1 FROM app_context c JOIN user_roles r ON r.user_id = c.user_id
    WHERE c.connection_id = CONNECTION_ID() AND r.role IN ('admin', 'super_admin')) WITH CHECK OPTION;
CREATE SQL SECURITY DEFINER VIEW staff_write_profiles AS
  SELECT * FROM profiles
   WHERE id = (SELECT c.user_id FROM app_context c WHERE c.connection_id = CONNECTION_ID()) WITH CHECK OPTION;
