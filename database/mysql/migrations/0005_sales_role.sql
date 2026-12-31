-- Sales team role (2026-12-31). A Sales user signs in to the Admin Portal and
-- sees only the calculator submissions and their internal reports. It has no
-- access to the catalog, settings, prompts, AI quotas, notifications, audit log
-- or users, and cannot change anything.
--
-- The role is not added to any staff_read_* or staff_write_* view, so the
-- database refuses every staff table to a Sales-only user. Submissions are read
-- in the service context after App\Auth\Roles::requireSubmissionViewer.

ALTER TABLE user_roles
  MODIFY role ENUM('admin', 'moderator', 'user', 'super_admin', 'security_auditor', 'sales') NOT NULL;
