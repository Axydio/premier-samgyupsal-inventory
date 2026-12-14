-- ============================================================================
-- Migration 002 - Functions, triggers, view, ledger protection
--
-- User-defined FUNCTIONS (exactly 2):
--   fn_handle_db_trigger()  shared trigger function used by all three triggers
--   fn_low_stock_count()    business function used by the dashboard/alerts API
--
-- User-defined TRIGGERS (exactly 3):
--   trg_inventory_items_updated_at   BEFORE UPDATE          ON inventory_items
--   trg_stock_transactions_validate  BEFORE INSERT          ON stock_transactions
--   trg_inventory_items_audit        AFTER INSERT/UPDATE/DELETE ON inventory_items
--
-- A view and two rules are also created. They are NOT functions or triggers.
-- ============================================================================

-- ---------------------------------------------------------------------------
-- fn_handle_db_trigger()
-- One handler for all three triggers. It branches on the table, timing and
-- operation that fired it (TG_TABLE_NAME / TG_WHEN / TG_OP).
-- ---------------------------------------------------------------------------
CREATE OR REPLACE FUNCTION fn_handle_db_trigger()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
DECLARE
    v_current  NUMERIC(12,3);
    v_actor    BIGINT;
    v_old      JSONB;
    v_new      JSONB;
BEGIN
    ---------------------------------------------------------------------
    -- Trigger 1: trg_inventory_items_updated_at (BEFORE UPDATE)
    ---------------------------------------------------------------------
    IF TG_TABLE_NAME = 'inventory_items' AND TG_WHEN = 'BEFORE' AND TG_OP = 'UPDATE' THEN
        NEW.updated_at := now();
        RETURN NEW;
    END IF;

    ---------------------------------------------------------------------
    -- Trigger 2: trg_stock_transactions_validate (BEFORE INSERT)
    ---------------------------------------------------------------------
    IF TG_TABLE_NAME = 'stock_transactions' AND TG_WHEN = 'BEFORE' AND TG_OP = 'INSERT' THEN
        IF NEW.movement_type IS NULL OR NEW.movement_type NOT IN ('IN', 'OUT') THEN
            RAISE EXCEPTION 'Invalid movement type "%". Use IN or OUT.', COALESCE(NEW.movement_type, 'NULL')
                USING ERRCODE = 'PS422';
        END IF;

        IF NEW.quantity IS NULL OR NEW.quantity <= 0 THEN
            RAISE EXCEPTION 'Transaction quantity must be greater than zero.'
                USING ERRCODE = 'PS422';
        END IF;

        SELECT quantity INTO v_current FROM inventory_items WHERE id = NEW.item_id;
        IF NOT FOUND THEN
            RAISE EXCEPTION 'Inventory item % does not exist.', NEW.item_id
                USING ERRCODE = 'PS404';
        END IF;

        IF NEW.quantity_before IS DISTINCT FROM v_current THEN
            RAISE EXCEPTION 'Stock changed while saving. Reload the item and try again.'
                USING ERRCODE = 'PS409';
        END IF;

        IF NEW.movement_type = 'OUT' AND NEW.quantity > v_current THEN
            RAISE EXCEPTION 'Insufficient stock: requested %, available %.',
                trim(trailing '.' FROM trim(trailing '0' FROM NEW.quantity::text)),
                trim(trailing '.' FROM trim(trailing '0' FROM v_current::text))
                USING ERRCODE = 'PS422';
        END IF;

        RETURN NEW;
    END IF;

    ---------------------------------------------------------------------
    -- Trigger 3: trg_inventory_items_audit (AFTER INSERT / UPDATE / DELETE)
    ---------------------------------------------------------------------
    IF TG_TABLE_NAME = 'inventory_items' AND TG_WHEN = 'AFTER' THEN
        -- The application sets this per database transaction (SET LOCAL semantics).
        v_actor := NULLIF(current_setting('app.current_user_id', true), '')::BIGINT;

        IF TG_OP = 'INSERT' THEN
            INSERT INTO inventory_audit_logs (item_id, operation, old_data, new_data, changed_by)
            VALUES (NEW.id, 'INSERT', NULL, to_jsonb(NEW), v_actor);

        ELSIF TG_OP = 'UPDATE' THEN
            v_old := to_jsonb(OLD);
            v_new := to_jsonb(NEW);
            -- Ignore updates that change nothing except the auto-maintained timestamp.
            IF (v_old - 'updated_at') = (v_new - 'updated_at') THEN
                RETURN NULL;
            END IF;
            INSERT INTO inventory_audit_logs (item_id, operation, old_data, new_data, changed_by)
            VALUES (NEW.id, 'UPDATE', v_old, v_new, v_actor);

        ELSIF TG_OP = 'DELETE' THEN
            INSERT INTO inventory_audit_logs (item_id, operation, old_data, new_data, changed_by)
            VALUES (OLD.id, 'DELETE', to_jsonb(OLD), NULL, v_actor);
        END IF;

        RETURN NULL;   -- return value of an AFTER row trigger is ignored
    END IF;

    RAISE EXCEPTION 'fn_handle_db_trigger() is not configured for % % % on %',
        TG_WHEN, TG_OP, TG_NAME, TG_TABLE_NAME;
END;
$$;

COMMENT ON FUNCTION fn_handle_db_trigger() IS
    'Shared trigger function: maintains inventory_items.updated_at, validates stock_transactions inserts, and audits inventory_items changes.';

-- ---------------------------------------------------------------------------
-- fn_low_stock_count()
-- Number of active items at or below their minimum stock level.
-- ---------------------------------------------------------------------------
CREATE OR REPLACE FUNCTION fn_low_stock_count()
RETURNS BIGINT
LANGUAGE sql
STABLE
AS $$
    SELECT COUNT(*)::BIGINT
    FROM inventory_items
    WHERE is_active AND quantity <= min_level;
$$;

COMMENT ON FUNCTION fn_low_stock_count() IS
    'Counts active inventory items whose quantity is at or below min_level. Used by the dashboard and alert badge.';

-- ---------------------------------------------------------------------------
-- Triggers (all three execute the shared function above)
-- ---------------------------------------------------------------------------
DROP TRIGGER IF EXISTS trg_inventory_items_updated_at ON inventory_items;
CREATE TRIGGER trg_inventory_items_updated_at
    BEFORE UPDATE ON inventory_items
    FOR EACH ROW EXECUTE FUNCTION fn_handle_db_trigger();

DROP TRIGGER IF EXISTS trg_stock_transactions_validate ON stock_transactions;
CREATE TRIGGER trg_stock_transactions_validate
    BEFORE INSERT ON stock_transactions
    FOR EACH ROW EXECUTE FUNCTION fn_handle_db_trigger();

DROP TRIGGER IF EXISTS trg_inventory_items_audit ON inventory_items;
CREATE TRIGGER trg_inventory_items_audit
    AFTER INSERT OR UPDATE OR DELETE ON inventory_items
    FOR EACH ROW EXECUTE FUNCTION fn_handle_db_trigger();

-- ---------------------------------------------------------------------------
-- Ledger protection (rules, not triggers): completed stock transactions can
-- never be edited or removed. Corrections must be new ADJUSTMENT rows.
-- ---------------------------------------------------------------------------
CREATE OR REPLACE RULE rule_stock_transactions_no_update AS
    ON UPDATE TO stock_transactions DO INSTEAD NOTHING;
CREATE OR REPLACE RULE rule_stock_transactions_no_delete AS
    ON DELETE TO stock_transactions DO INSTEAD NOTHING;

-- ---------------------------------------------------------------------------
-- v_inventory_status: single source of truth for an item's displayed status.
-- Precedence: Out of stock > Expired > Low stock > Expiring soon > In stock
-- ---------------------------------------------------------------------------
CREATE OR REPLACE VIEW v_inventory_status AS
SELECT
    i.id, i.name, i.category, i.unit, i.quantity, i.min_level, i.supplier, i.expiry_date,
    i.created_at, i.updated_at,
    (i.expiry_date - CURRENT_DATE) AS days_to_expiry,
    CASE
        WHEN i.quantity <= 0 THEN 'Out of stock'
        WHEN i.expiry_date IS NOT NULL AND i.expiry_date < CURRENT_DATE THEN 'Expired'
        WHEN i.quantity <= i.min_level THEN 'Low stock'
        WHEN i.expiry_date IS NOT NULL
             AND (i.expiry_date - CURRENT_DATE) <= COALESCE(
                    (SELECT s.value::int FROM app_settings s WHERE s.key = 'expiry_warning_days'), 7)
            THEN 'Expiring soon'
        ELSE 'In stock'
    END AS stock_status
FROM inventory_items i
WHERE i.is_active;
