-- Append-only protection for audit tables.
-- Normally created by migration 2026_12_18_000500_create_audit_tables.
-- Apply manually (as a DBA account) only when AUDIT_DB_TRIGGERS=false.
DROP TRIGGER IF EXISTS trg_audit_logs_no_update;
DROP TRIGGER IF EXISTS trg_audit_logs_no_delete;
DROP TRIGGER IF EXISTS trg_activity_events_no_update;
DROP TRIGGER IF EXISTS trg_activity_events_no_delete;

CREATE TRIGGER trg_audit_logs_no_update BEFORE UPDATE ON audit_logs
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only';
CREATE TRIGGER trg_audit_logs_no_delete BEFORE DELETE ON audit_logs
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only';
CREATE TRIGGER trg_activity_events_no_update BEFORE UPDATE ON activity_events
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'activity_events is append-only';
CREATE TRIGGER trg_activity_events_no_delete BEFORE DELETE ON activity_events
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'activity_events is append-only';

-- Append-only protection for the stock ledger (Inventory module).
-- Normally created by migration 2026_12_20_000100_create_inventory_tables.
DROP TRIGGER IF EXISTS trg_stock_postings_no_update;
DROP TRIGGER IF EXISTS trg_stock_postings_no_delete;
DROP TRIGGER IF EXISTS trg_stock_movements_no_update;
DROP TRIGGER IF EXISTS trg_stock_movements_no_delete;

CREATE TRIGGER trg_stock_postings_no_update BEFORE UPDATE ON stock_postings
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_postings is append-only';
CREATE TRIGGER trg_stock_postings_no_delete BEFORE DELETE ON stock_postings
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_postings is append-only';
CREATE TRIGGER trg_stock_movements_no_update BEFORE UPDATE ON stock_movements
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_movements is append-only';
CREATE TRIGGER trg_stock_movements_no_delete BEFORE DELETE ON stock_movements
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_movements is append-only';
