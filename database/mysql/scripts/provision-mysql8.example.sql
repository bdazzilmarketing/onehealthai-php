-- Run once as the database administrator. Replace CHANGE_ME_APP_PASSWORD with
-- DB_PASSWORD from the environment's secret store (never commit it).
-- MySQL: activate_all_roles_on_login must be OFF (the default) and
-- mandatory_roles must not name these roles.
CREATE ROLE IF NOT EXISTS `onehealth_service`;
CREATE ROLE IF NOT EXISTS `onehealth_authenticated`;
CREATE ROLE IF NOT EXISTS `onehealth_auth`;
CREATE USER IF NOT EXISTS 'onehealth_app'@'%' IDENTIFIED BY 'CHANGE_ME_APP_PASSWORD';
ALTER USER 'onehealth_app'@'%' IDENTIFIED BY 'CHANGE_ME_APP_PASSWORD';
GRANT `onehealth_service` TO 'onehealth_app'@'%';
GRANT `onehealth_authenticated` TO 'onehealth_app'@'%';
GRANT `onehealth_auth` TO 'onehealth_app'@'%';
SET DEFAULT ROLE NONE TO 'onehealth_app'@'%';
GRANT ALL PRIVILEGES ON `onehealth`.* TO 'onehealth_owner'@'%' WITH GRANT OPTION;
