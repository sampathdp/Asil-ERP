-- Auto Diag ERP - database and least-privilege accounts (run once as an admin).
-- Replace every CHANGE_ME with a long random secret from your password manager.
-- Never commit real passwords.

CREATE DATABASE IF NOT EXISTS auto_diag_erp
  CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;

-- Application account: data access only (no GRANT, no FILE, no SUPER).
CREATE USER IF NOT EXISTS 'auto_diag'@'localhost' IDENTIFIED BY 'CHANGE_ME_APP';
GRANT SELECT, INSERT, UPDATE, DELETE ON auto_diag_erp.* TO 'auto_diag'@'localhost';

-- Migration account: used only by deployments (php artisan migrate).
CREATE USER IF NOT EXISTS 'auto_diag_migrate'@'localhost' IDENTIFIED BY 'CHANGE_ME_MIGRATE';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES, TRIGGER
  ON auto_diag_erp.* TO 'auto_diag_migrate'@'localhost';

-- Backup account (mysqldump --single-transaction).
CREATE USER IF NOT EXISTS 'auto_diag_backup'@'localhost' IDENTIFIED BY 'CHANGE_ME_BACKUP';
GRANT SELECT, SHOW VIEW, TRIGGER, LOCK TABLES, PROCESS ON *.* TO 'auto_diag_backup'@'localhost';

-- Audit immutability triggers with binary logging enabled need either
-- log_bin_trust_function_creators = 1 for the migration run, or the triggers
-- installed by a DBA from backend/database/sql/audit_immutability.sql.
FLUSH PRIVILEGES;
