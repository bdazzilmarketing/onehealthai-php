-- One Health schema for MariaDB 10.11 (also runs on MySQL 8.0).
-- Port of database/postgres-original/migrations 0001, 0002, 0006, 0007 and
-- 0008: same tables, columns (in the same order), constraints and indexes.
-- docs/security/mysql-access-control.md maps every PostgreSQL object to its
-- replacement here.
--
-- Written for the migration runner (App\Database\SqlMigrator), which replaces
-- these placeholders before running a statement:
--   {{uuid}}          CHAR(36) CHARACTER SET ascii COLLATE ascii_general_ci
--                     (PostgreSQL's uuid: 36 characters, compared without
--                     regard to letter case)
--   {{uuid_default}}  DEFAULT (<random version 4 UUID>), like gen_random_uuid()
--   {{collation}}     utf8mb4_nopad_bin (MariaDB) or utf8mb4_0900_bin (MySQL)
--   {{table}}         ENGINE=InnoDB with utf8mb4 and the binary, no-pad
--                     collation of the server (byte order and exact
--                     comparison, as PostgreSQL text in the C locale)
--
-- PostgreSQL schemas become prefixes: auth.users is auth_users and public.x is
-- x. timestamptz is DATETIME(6) holding UTC (every connection runs with
-- time_zone '+00:00'); jsonb is JSON; boolean is TINYINT(1); enum types are
-- ENUM columns. Tables keyed by a uuid get an invisible auto-increment `seq`
-- as their clustered key, so rows are stored and scanned in insertion order
-- (PostgreSQL heap order) and SELECT * still returns exactly the original
-- columns. Partial unique indexes become unique indexes on invisible
-- generated columns that are NULL outside the indexed rows; the expression
-- index parameter_groups_unique_norm becomes a unique index on an invisible
-- column whose value a CHECK constraint fixes.

-- Procedure parameters and variables take the database's default collation,
-- so it must match the tables'.
ALTER DATABASE CHARACTER SET utf8mb4 COLLATE {{collation}};

-- ---------------------------------------------------------------- identity

CREATE TABLE auth_users (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  email VARCHAR(320) NOT NULL,
  disabled_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  name TEXT NOT NULL DEFAULT (''),
  email_verified TINYINT(1) NOT NULL DEFAULT 0,
  image TEXT NULL,
  two_factor_enabled TINYINT(1) NULL DEFAULT 0,
  PRIMARY KEY (seq),
  UNIQUE KEY auth_users_id_key (id),
  UNIQUE KEY users_email_key (email),
  CONSTRAINT users_email_normalized CHECK (CAST(email AS BINARY) = CAST(LOWER(TRIM(email)) AS BINARY) AND email <> '')
) {{table}};

CREATE TABLE auth_sessions (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  user_id {{uuid}} NOT NULL,
  token VARCHAR(255) NOT NULL,
  expires_at DATETIME(6) NOT NULL,
  ip_address TEXT NULL,
  user_agent TEXT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (seq),
  UNIQUE KEY auth_sessions_id_key (id),
  UNIQUE KEY sessions_token_key (token),
  KEY sessions_user_id_idx (user_id),
  CONSTRAINT sessions_user_id_fkey FOREIGN KEY (user_id) REFERENCES auth_users (id) ON DELETE CASCADE
) {{table}};

CREATE TABLE auth_accounts (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  user_id {{uuid}} NOT NULL,
  account_id VARCHAR(255) NOT NULL,
  provider_id VARCHAR(255) NOT NULL,
  access_token TEXT NULL,
  refresh_token TEXT NULL,
  id_token TEXT NULL,
  access_token_expires_at DATETIME(6) NULL,
  refresh_token_expires_at DATETIME(6) NULL,
  scope TEXT NULL,
  password TEXT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (seq),
  UNIQUE KEY auth_accounts_id_key (id),
  KEY accounts_user_id_idx (user_id),
  UNIQUE KEY accounts_provider_account_key (provider_id, account_id),
  CONSTRAINT accounts_user_id_fkey FOREIGN KEY (user_id) REFERENCES auth_users (id) ON DELETE CASCADE
) {{table}};

CREATE TABLE auth_verifications (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  identifier VARCHAR(255) NOT NULL,
  value TEXT NOT NULL,
  expires_at DATETIME(6) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (seq),
  UNIQUE KEY auth_verifications_id_key (id),
  KEY verifications_identifier_idx (identifier)
) {{table}};

CREATE TABLE auth_two_factors (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  user_id {{uuid}} NOT NULL,
  secret VARCHAR(1024) NOT NULL,
  backup_codes TEXT NOT NULL,
  verified TINYINT(1) NULL DEFAULT 1,
  failed_verification_count INT NULL DEFAULT 0,
  locked_until DATETIME(6) NULL,
  PRIMARY KEY (seq),
  UNIQUE KEY auth_two_factors_id_key (id),
  KEY two_factors_user_id_idx (user_id),
  KEY two_factors_secret_idx (secret(255)),
  CONSTRAINT two_factors_user_id_fkey FOREIGN KEY (user_id) REFERENCES auth_users (id) ON DELETE CASCADE
) {{table}};

CREATE TABLE auth_rate_limits (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  `key` VARCHAR(512) NOT NULL,
  count INT NOT NULL,
  last_request BIGINT NOT NULL,
  PRIMARY KEY (seq),
  UNIQUE KEY auth_rate_limits_id_key (id),
  UNIQUE KEY rate_limits_key_key (`key`)
) {{table}};

-- ------------------------------------------------------------- application

CREATE TABLE ai_conversations (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  visitor_hash VARCHAR(255) NOT NULL,
  turns INT NOT NULL DEFAULT 0,
  history JSON NOT NULL DEFAULT ('[]'),
  proposed JSON NOT NULL DEFAULT ('{"labs": []}'),
  expanded_section_keys JSON NOT NULL DEFAULT ('[]'),
  prompt_version_id {{uuid}} NULL,
  prompt_version_number INT NULL,
  model TEXT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (seq),
  UNIQUE KEY ai_conversations_pkey (id),
  KEY ai_conversations_updated_idx (updated_at)
) {{table}};

CREATE TABLE ai_global_usage (
  day DATE NOT NULL,
  requests INT NOT NULL DEFAULT 0,
  reserved_tokens BIGINT NOT NULL DEFAULT 0,
  actual_tokens BIGINT NOT NULL DEFAULT 0,
  rejected INT NOT NULL DEFAULT 0,
  PRIMARY KEY (day)
) {{table}};

CREATE TABLE ai_inflight (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  visitor_hash VARCHAR(255) NOT NULL,
  ip_hash VARCHAR(255) NOT NULL,
  day DATE NOT NULL,
  reserved_tokens INT NOT NULL,
  actual_tokens INT NULL,
  reconciled TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  released_at DATETIME(6) NULL,
  PRIMARY KEY (seq),
  UNIQUE KEY ai_inflight_pkey (id),
  KEY ai_inflight_created_idx (created_at),
  KEY ai_inflight_ip_created_all_idx (ip_hash, created_at),
  KEY ai_inflight_ip_idx (ip_hash, released_at, created_at),
  KEY ai_inflight_visitor_created_all_idx (visitor_hash, created_at),
  KEY ai_inflight_visitor_idx (visitor_hash, released_at, created_at)
) {{table}};

CREATE TABLE ai_prompt_versions (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  prompt_name TEXT NOT NULL DEFAULT ('One Health AI Lab Assistant'),
  prompt_text MEDIUMTEXT NOT NULL,
  model VARCHAR(255) NOT NULL DEFAULT 'gpt-4o-mini',
  version_number INT NOT NULL,
  status ENUM('draft', 'active', 'archived') NOT NULL DEFAULT 'draft',
  created_by {{uuid}} NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  activated_by {{uuid}} NULL,
  activated_at DATETIME(6) NULL,
  -- one_active_prompt: UNIQUE (status) WHERE status = 'active'
  active_marker TINYINT AS (IF(status = 'active', 1, NULL)) VIRTUAL INVISIBLE,
  PRIMARY KEY (seq),
  UNIQUE KEY ai_prompt_versions_pkey (id),
  UNIQUE KEY ai_prompt_versions_version_number_key (version_number),
  UNIQUE KEY one_active_prompt (active_marker),
  CONSTRAINT ai_prompt_versions_activated_by_fkey FOREIGN KEY (activated_by) REFERENCES auth_users (id),
  CONSTRAINT ai_prompt_versions_created_by_fkey FOREIGN KEY (created_by) REFERENCES auth_users (id)
) {{table}};

CREATE TABLE ai_quota_settings (
  id TINYINT(1) NOT NULL DEFAULT 1,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  visitor_per_minute INT NOT NULL DEFAULT 6,
  visitor_per_hour INT NOT NULL DEFAULT 40,
  visitor_per_day INT NOT NULL DEFAULT 120,
  ip_per_minute INT NOT NULL DEFAULT 15,
  ip_per_hour INT NOT NULL DEFAULT 120,
  ip_per_day INT NOT NULL DEFAULT 400,
  concurrent_per_visitor INT NOT NULL DEFAULT 1,
  concurrent_per_ip INT NOT NULL DEFAULT 4,
  global_requests_per_day INT NOT NULL DEFAULT 2000,
  global_tokens_per_day BIGINT NOT NULL DEFAULT 3000000,
  alert_threshold_1 INT NOT NULL DEFAULT 75,
  alert_threshold_2 INT NOT NULL DEFAULT 90,
  max_input_chars INT NOT NULL DEFAULT 2000,
  max_output_tokens INT NOT NULL DEFAULT 4000,
  max_turns INT NOT NULL DEFAULT 40,
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_by {{uuid}} NULL,
  ip_rolling_limit INT NULL,
  ip_rolling_window_seconds INT NULL,
  visitor_min_interval_seconds INT NULL,
  PRIMARY KEY (id),
  CONSTRAINT ai_quota_settings_alert_threshold_1_check CHECK (alert_threshold_1 >= 1 AND alert_threshold_1 <= 100),
  CONSTRAINT ai_quota_settings_alert_threshold_2_check CHECK (alert_threshold_2 >= 1 AND alert_threshold_2 <= 100),
  CONSTRAINT ai_quota_settings_concurrent_per_ip_check CHECK (concurrent_per_ip >= 1 AND concurrent_per_ip <= 100),
  CONSTRAINT ai_quota_settings_concurrent_per_visitor_check CHECK (concurrent_per_visitor >= 1 AND concurrent_per_visitor <= 20),
  CONSTRAINT ai_quota_settings_global_requests_per_day_check CHECK (global_requests_per_day >= 1 AND global_requests_per_day <= 10000000),
  CONSTRAINT ai_quota_settings_global_tokens_per_day_check CHECK (global_tokens_per_day >= 1000 AND global_tokens_per_day <= 10000000000),
  CONSTRAINT ai_quota_settings_id_check CHECK (id = 1),
  CONSTRAINT ai_quota_settings_ip_per_day_check CHECK (ip_per_day >= 1 AND ip_per_day <= 1000000),
  CONSTRAINT ai_quota_settings_ip_per_hour_check CHECK (ip_per_hour >= 1 AND ip_per_hour <= 100000),
  CONSTRAINT ai_quota_settings_ip_per_minute_check CHECK (ip_per_minute >= 1 AND ip_per_minute <= 10000),
  CONSTRAINT ai_quota_settings_ip_rolling_limit_check CHECK (ip_rolling_limit >= 1 AND ip_rolling_limit <= 10000),
  CONSTRAINT ai_quota_settings_ip_rolling_window_seconds_check CHECK (ip_rolling_window_seconds >= 10 AND ip_rolling_window_seconds <= 3600),
  CONSTRAINT ai_quota_settings_max_input_chars_check CHECK (max_input_chars >= 50 AND max_input_chars <= 20000),
  CONSTRAINT ai_quota_settings_max_output_tokens_check CHECK (max_output_tokens >= 256 AND max_output_tokens <= 32000),
  CONSTRAINT ai_quota_settings_max_turns_check CHECK (max_turns >= 1 AND max_turns <= 500),
  CONSTRAINT ai_quota_settings_visitor_min_interval_seconds_check CHECK (visitor_min_interval_seconds >= 1 AND visitor_min_interval_seconds <= 300),
  CONSTRAINT ai_quota_settings_visitor_per_day_check CHECK (visitor_per_day >= 1 AND visitor_per_day <= 100000),
  CONSTRAINT ai_quota_settings_visitor_per_hour_check CHECK (visitor_per_hour >= 1 AND visitor_per_hour <= 10000),
  CONSTRAINT ai_quota_settings_visitor_per_minute_check CHECK (visitor_per_minute >= 1 AND visitor_per_minute <= 1000)
) {{table}};

CREATE TABLE ai_rate_buckets (
  scope VARCHAR(16) NOT NULL,
  key_hash VARCHAR(255) NOT NULL,
  window_kind VARCHAR(1) NOT NULL,
  window_start DATETIME(6) NOT NULL,
  count INT NOT NULL DEFAULT 0,
  PRIMARY KEY (scope, key_hash, window_kind, window_start),
  KEY ai_rate_buckets_window_idx (window_start),
  CONSTRAINT ai_rate_buckets_scope_check CHECK (scope IN ('visitor', 'ip')),
  CONSTRAINT ai_rate_buckets_window_kind_check CHECK (window_kind IN ('m', 'h', 'd'))
) {{table}};

CREATE TABLE ai_usage_events (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  visitor_hash TEXT NULL,
  ip_hash TEXT NULL,
  outcome VARCHAR(255) NOT NULL,
  limit_triggered TEXT NULL,
  estimated_tokens INT NULL,
  input_tokens INT NULL,
  output_tokens INT NULL,
  latency_ms INT NULL,
  error_category TEXT NULL,
  ip_source TEXT NULL,
  PRIMARY KEY (seq),
  UNIQUE KEY ai_usage_events_pkey (id),
  KEY ai_usage_events_created_idx (created_at DESC)
) {{table}};

CREATE TABLE audit_log (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  event_type VARCHAR(255) NOT NULL,
  actor_id {{uuid}} NULL,
  actor_email TEXT NULL,
  details JSON NOT NULL DEFAULT ('{}'),
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (seq),
  UNIQUE KEY audit_log_pkey (id),
  KEY audit_log_created_idx (created_at),
  CONSTRAINT audit_log_actor_id_fkey FOREIGN KEY (actor_id) REFERENCES auth_users (id) ON DELETE SET NULL
) {{table}};

CREATE TABLE calculator_sessions (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  full_name TEXT NOT NULL,
  company TEXT NOT NULL,
  phone TEXT NOT NULL,
  phone_normalized TEXT NULL,
  email TEXT NOT NULL,
  selected_mode VARCHAR(16) NOT NULL DEFAULT 'manual',
  last_seen_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  -- update_calculator_sessions_updated_at trigger
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (seq),
  UNIQUE KEY calculator_sessions_pkey (id),
  KEY idx_calculator_sessions_created_at (created_at DESC),
  CONSTRAINT calculator_sessions_selected_mode_check CHECK (selected_mode IN ('ai', 'manual'))
) {{table}};

CREATE TABLE calculator_submissions (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  reference_id VARCHAR(255) NOT NULL,
  calculator_session_id {{uuid}} NOT NULL,
  idempotency_key VARCHAR(255) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  -- update_calculator_submissions_updated_at trigger
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  selected_mode VARCHAR(16) NOT NULL DEFAULT 'manual',
  full_name TEXT NOT NULL,
  company TEXT NOT NULL,
  phone TEXT NOT NULL,
  email TEXT NOT NULL,
  calculation_version TEXT NOT NULL,
  calculation_id TEXT NULL,
  currency VARCHAR(16) NOT NULL DEFAULT 'AED',
  -- numeric without a declared scale: 30 decimal places, trailing zeros
  -- removed when read (App\Database\Tx), so values read back as written.
  internal_total DECIMAL(65,30) NOT NULL DEFAULT 0,
  public_low DECIMAL(65,30) NOT NULL DEFAULT 0,
  public_high DECIMAL(65,30) NOT NULL DEFAULT 0,
  dataset_versions JSON NOT NULL DEFAULT ('{}'),
  configuration_snapshot JSON NOT NULL DEFAULT ('{}'),
  internal_calculation_snapshot JSON NOT NULL DEFAULT ('{}'),
  make_payload_snapshot JSON NOT NULL DEFAULT ('{}'),
  make_delivery_status ENUM('pending', 'sent', 'failed', 'disabled') NOT NULL DEFAULT 'pending',
  make_delivery_attempted_at DATETIME(6) NULL,
  make_delivery_completed_at DATETIME(6) NULL,
  make_http_status INT NULL,
  make_error_summary TEXT NULL,
  make_attempt_count INT NOT NULL DEFAULT 0,
  make_response_summary JSON NULL,
  report_status VARCHAR(16) NULL,
  report_storage_path TEXT NULL,
  report_generated_at DATETIME(6) NULL,
  report_version INT NOT NULL DEFAULT 0,
  report_error TEXT NULL,
  email_status VARCHAR(16) NULL,
  email_sent_at DATETIME(6) NULL,
  email_error TEXT NULL,
  email_attempt_count INT NOT NULL DEFAULT 0,
  email_recipients JSON NULL,
  report_auto_attempts INT NOT NULL DEFAULT 0,
  report_claimed_at DATETIME(6) NULL,
  email_claimed_at DATETIME(6) NULL,
  PRIMARY KEY (seq),
  UNIQUE KEY calculator_submissions_pkey (id),
  UNIQUE KEY calculator_submissions_idempotency_unique (calculator_session_id, idempotency_key),
  UNIQUE KEY calculator_submissions_reference_id_key (reference_id),
  KEY calculator_submissions_created_at_idx (created_at DESC),
  KEY calculator_submissions_report_recovery_idx (report_status, email_status, created_at),
  CONSTRAINT calculator_submissions_email_status_check CHECK (email_status IS NULL OR email_status IN ('pending', 'sending', 'sent', 'failed')),
  CONSTRAINT calculator_submissions_report_status_check CHECK (report_status IS NULL OR report_status IN ('pending', 'generating', 'generated', 'failed')),
  CONSTRAINT calculator_submissions_calculator_session_id_fkey FOREIGN KEY (calculator_session_id) REFERENCES calculator_sessions (id) ON DELETE CASCADE
) {{table}};

CREATE TABLE dataset_versions (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  workbook_type ENUM('core_lab', 'poct', 'molecular', 'microbiology', 'genetics') NOT NULL,
  version_number INT NOT NULL,
  status ENUM('uploaded', 'validating', 'validation_failed', 'validated', 'published', 'archived') NOT NULL DEFAULT 'uploaded',
  original_filename TEXT NOT NULL,
  storage_path TEXT NULL,
  file_size BIGINT NULL,
  checksum TEXT NULL,
  uploaded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  uploaded_by {{uuid}} NULL,
  validated_at DATETIME(6) NULL,
  validation_summary JSON NOT NULL DEFAULT ('{}'),
  validation_issues JSON NOT NULL DEFAULT ('[]'),
  published_at DATETIME(6) NULL,
  published_by {{uuid}} NULL,
  superseded_at DATETIME(6) NULL,
  notes TEXT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  -- one_published_per_workbook: UNIQUE (workbook_type) WHERE status = 'published'
  published_workbook VARCHAR(16) AS (IF(status = 'published', workbook_type, NULL)) VIRTUAL INVISIBLE,
  PRIMARY KEY (seq),
  UNIQUE KEY dataset_versions_pkey (id),
  UNIQUE KEY dataset_versions_workbook_type_version_number_key (workbook_type, version_number),
  UNIQUE KEY one_published_per_workbook (published_workbook),
  CONSTRAINT dataset_versions_published_by_fkey FOREIGN KEY (published_by) REFERENCES auth_users (id),
  CONSTRAINT dataset_versions_uploaded_by_fkey FOREIGN KEY (uploaded_by) REFERENCES auth_users (id)
) {{table}};

CREATE TABLE laboratories (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  dataset_version_id {{uuid}} NOT NULL,
  code VARCHAR(255) NOT NULL,
  name TEXT NOT NULL,
  display_order INT NOT NULL DEFAULT 0,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (seq),
  UNIQUE KEY laboratories_pkey (id),
  UNIQUE KEY laboratories_dataset_version_id_code_key (dataset_version_id, code),
  KEY laboratories_dataset_version_id_idx (dataset_version_id),
  CONSTRAINT laboratories_dataset_version_id_fkey FOREIGN KEY (dataset_version_id) REFERENCES dataset_versions (id) ON DELETE CASCADE
) {{table}};

CREATE TABLE sub_labs (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  dataset_version_id {{uuid}} NOT NULL,
  laboratory_id {{uuid}} NOT NULL,
  code VARCHAR(255) NOT NULL,
  name TEXT NOT NULL,
  source_sheet_name TEXT NULL,
  display_order INT NOT NULL DEFAULT 0,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (seq),
  UNIQUE KEY sub_labs_pkey (id),
  UNIQUE KEY sub_labs_dataset_version_id_laboratory_id_code_key (dataset_version_id, laboratory_id, code),
  KEY sub_labs_dataset_version_id_idx (dataset_version_id),
  CONSTRAINT sub_labs_dataset_version_id_fkey FOREIGN KEY (dataset_version_id) REFERENCES dataset_versions (id) ON DELETE CASCADE,
  CONSTRAINT sub_labs_laboratory_id_fkey FOREIGN KEY (laboratory_id) REFERENCES laboratories (id) ON DELETE CASCADE
) {{table}};

CREATE TABLE parameter_groups (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  dataset_version_id {{uuid}} NOT NULL,
  laboratory_id {{uuid}} NOT NULL,
  sub_lab_id {{uuid}} NULL,
  group_name TEXT NOT NULL,
  normalized_group_name VARCHAR(500) NOT NULL,
  display_order INT NOT NULL DEFAULT 0,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  -- parameter_groups_unique_norm: UNIQUE over COALESCE(sub_lab_id, the zero
  -- UUID). A generated column cannot depend on a column with an ON DELETE
  -- CASCADE foreign key, so the writer fills sub_lab_key and the CHECK below
  -- proves it equals that expression.
  sub_lab_key {{uuid}} NOT NULL DEFAULT '00000000-0000-0000-0000-000000000000' INVISIBLE,
  PRIMARY KEY (seq),
  UNIQUE KEY parameter_groups_pkey (id),
  UNIQUE KEY parameter_groups_unique_norm (dataset_version_id, laboratory_id, sub_lab_key, normalized_group_name),
  KEY parameter_groups_dataset_version_id_idx (dataset_version_id),
  CONSTRAINT parameter_groups_sub_lab_key_check CHECK (sub_lab_key = COALESCE(sub_lab_id, '00000000-0000-0000-0000-000000000000')),
  CONSTRAINT parameter_groups_dataset_version_id_fkey FOREIGN KEY (dataset_version_id) REFERENCES dataset_versions (id) ON DELETE CASCADE,
  CONSTRAINT parameter_groups_laboratory_id_fkey FOREIGN KEY (laboratory_id) REFERENCES laboratories (id) ON DELETE CASCADE,
  CONSTRAINT parameter_groups_sub_lab_id_fkey FOREIGN KEY (sub_lab_id) REFERENCES sub_labs (id) ON DELETE CASCADE
) {{table}};

CREATE TABLE hardware_categories (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  dataset_version_id {{uuid}} NOT NULL,
  laboratory_id {{uuid}} NOT NULL,
  sub_lab_id {{uuid}} NULL,
  category_name TEXT NOT NULL,
  normalized_category_name TEXT NOT NULL,
  display_order INT NOT NULL DEFAULT 0,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (seq),
  UNIQUE KEY hardware_categories_pkey (id),
  KEY hardware_categories_dataset_version_id_idx (dataset_version_id),
  CONSTRAINT hardware_categories_dataset_version_id_fkey FOREIGN KEY (dataset_version_id) REFERENCES dataset_versions (id) ON DELETE CASCADE,
  CONSTRAINT hardware_categories_laboratory_id_fkey FOREIGN KEY (laboratory_id) REFERENCES laboratories (id) ON DELETE CASCADE,
  CONSTRAINT hardware_categories_sub_lab_id_fkey FOREIGN KEY (sub_lab_id) REFERENCES sub_labs (id) ON DELETE CASCADE
) {{table}};

CREATE TABLE parameters (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  dataset_version_id {{uuid}} NOT NULL,
  laboratory_id {{uuid}} NOT NULL,
  sub_lab_id {{uuid}} NULL,
  parameter_group_id {{uuid}} NULL,
  parameter_name TEXT NOT NULL,
  price_per_test DECIMAL(14,2) NULL,
  optional_notes TEXT NULL,
  source_sheet TEXT NULL,
  source_row INT NULL,
  display_order INT NOT NULL DEFAULT 0,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (seq),
  UNIQUE KEY parameters_pkey (id),
  KEY parameters_dataset_version_id_idx (dataset_version_id),
  KEY parameters_parameter_group_id_idx (parameter_group_id),
  CONSTRAINT parameters_dataset_version_id_fkey FOREIGN KEY (dataset_version_id) REFERENCES dataset_versions (id) ON DELETE CASCADE,
  CONSTRAINT parameters_laboratory_id_fkey FOREIGN KEY (laboratory_id) REFERENCES laboratories (id) ON DELETE CASCADE,
  CONSTRAINT parameters_parameter_group_id_fkey FOREIGN KEY (parameter_group_id) REFERENCES parameter_groups (id) ON DELETE CASCADE,
  CONSTRAINT parameters_sub_lab_id_fkey FOREIGN KEY (sub_lab_id) REFERENCES sub_labs (id) ON DELETE CASCADE
) {{table}};

CREATE TABLE hardware (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  dataset_version_id {{uuid}} NOT NULL,
  laboratory_id {{uuid}} NOT NULL,
  sub_lab_id {{uuid}} NULL,
  parameter_group_id {{uuid}} NULL,
  hardware_category_id {{uuid}} NULL,
  hardware_name TEXT NOT NULL,
  price DECIMAL(14,2) NULL,
  currency VARCHAR(16) NOT NULL DEFAULT 'AED',
  source_sheet TEXT NULL,
  source_row INT NULL,
  display_order INT NOT NULL DEFAULT 0,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (seq),
  UNIQUE KEY hardware_pkey (id),
  KEY hardware_dataset_version_id_idx (dataset_version_id),
  KEY hardware_parameter_group_id_idx (parameter_group_id),
  CONSTRAINT hardware_dataset_version_id_fkey FOREIGN KEY (dataset_version_id) REFERENCES dataset_versions (id) ON DELETE CASCADE,
  CONSTRAINT hardware_hardware_category_id_fkey FOREIGN KEY (hardware_category_id) REFERENCES hardware_categories (id) ON DELETE SET NULL,
  CONSTRAINT hardware_laboratory_id_fkey FOREIGN KEY (laboratory_id) REFERENCES laboratories (id) ON DELETE CASCADE,
  CONSTRAINT hardware_parameter_group_id_fkey FOREIGN KEY (parameter_group_id) REFERENCES parameter_groups (id) ON DELETE SET NULL,
  CONSTRAINT hardware_sub_lab_id_fkey FOREIGN KEY (sub_lab_id) REFERENCES sub_labs (id) ON DELETE CASCADE
) {{table}};

CREATE TABLE profiles (
  id {{uuid}} NOT NULL,
  email VARCHAR(320) NULL,
  full_name TEXT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  status VARCHAR(16) NOT NULL DEFAULT 'active',
  last_login_at DATETIME(6) NULL,
  PRIMARY KEY (id),
  CONSTRAINT profiles_status_check CHECK (status IN ('active', 'disabled')),
  CONSTRAINT profiles_id_fkey FOREIGN KEY (id) REFERENCES auth_users (id) ON DELETE CASCADE
) {{table}};

CREATE TABLE sales_report_recipients (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  email VARCHAR(320) NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  created_by {{uuid}} NULL,
  PRIMARY KEY (seq),
  UNIQUE KEY sales_report_recipients_pkey (id),
  UNIQUE KEY sales_report_recipients_email_key (email),
  CONSTRAINT sales_report_recipients_email_format CHECK (email REGEXP '^[^@[:space:]]+@[^@[:space:]]+[.][^@[:space:]]+$'),
  CONSTRAINT sales_report_recipients_email_lower CHECK (CAST(email AS BINARY) = CAST(LOWER(email) AS BINARY)),
  CONSTRAINT sales_report_recipients_created_by_fkey FOREIGN KEY (created_by) REFERENCES auth_users (id) ON DELETE SET NULL
) {{table}};

CREATE TABLE settings (
  `key` VARCHAR(255) NOT NULL,
  value JSON NOT NULL,
  description TEXT NULL,
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_by {{uuid}} NULL,
  PRIMARY KEY (`key`),
  CONSTRAINT settings_updated_by_fkey FOREIGN KEY (updated_by) REFERENCES auth_users (id) ON DELETE SET NULL
) {{table}};

CREATE TABLE uploaded_files (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  dataset_version_id {{uuid}} NULL,
  workbook_type ENUM('core_lab', 'poct', 'molecular', 'microbiology', 'genetics') NULL,
  filename TEXT NOT NULL,
  storage_path TEXT NOT NULL,
  file_size BIGINT NULL,
  file_type TEXT NULL,
  checksum TEXT NULL,
  uploaded_by {{uuid}} NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (seq),
  UNIQUE KEY uploaded_files_pkey (id),
  CONSTRAINT uploaded_files_dataset_version_id_fkey FOREIGN KEY (dataset_version_id) REFERENCES dataset_versions (id) ON DELETE CASCADE,
  CONSTRAINT uploaded_files_uploaded_by_fkey FOREIGN KEY (uploaded_by) REFERENCES auth_users (id)
) {{table}};

CREATE TABLE user_roles (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE,
  id {{uuid}} NOT NULL {{uuid_default}},
  user_id {{uuid}} NOT NULL,
  role ENUM('admin', 'moderator', 'user', 'super_admin', 'security_auditor') NOT NULL,
  PRIMARY KEY (seq),
  UNIQUE KEY user_roles_pkey (id),
  UNIQUE KEY user_roles_user_id_role_key (user_id, role),
  KEY user_roles_role_idx (role),
  CONSTRAINT user_roles_user_id_fkey FOREIGN KEY (user_id) REFERENCES auth_users (id) ON DELETE CASCADE
) {{table}};

CREATE TABLE email_deliveries (
  idempotency_key VARCHAR(512) NOT NULL,
  template VARCHAR(255) NOT NULL,
  recipient_hash VARCHAR(255) NOT NULL,
  status VARCHAR(16) NOT NULL,
  attempts INT NOT NULL DEFAULT 1,
  claimed_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  sent_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (idempotency_key),
  CONSTRAINT email_deliveries_status_check CHECK (status IN ('sending', 'sent', 'failed'))
) {{table}};
