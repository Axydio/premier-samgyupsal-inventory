-- Full schema snapshot (generated from database/migrations/*.sql). The app applies the migrations; this file is for reference/manual setup.

-- >>> database/migrations/001_create_tables.sql
-- ============================================================================
-- Migration 001 - Core relational schema
-- Premier Samgyupsal Inventory Management and Stock Alert System (PostgreSQL)
-- Safe to re-run: every statement is idempotent. Never drops data.
-- ============================================================================

-- ---------------------------------------------------------------- users ----
CREATE TABLE IF NOT EXISTS users (
    id             BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    name           VARCHAR(80)  NOT NULL,
    username       VARCHAR(30)  NOT NULL,
    password_hash  TEXT         NOT NULL,
    role           VARCHAR(10)  NOT NULL,
    is_active      BOOLEAN      NOT NULL DEFAULT TRUE,
    last_login_at  TIMESTAMPTZ,
    created_at     TIMESTAMPTZ  NOT NULL DEFAULT now(),
    updated_at     TIMESTAMPTZ  NOT NULL DEFAULT now(),
    CONSTRAINT chk_users_name     CHECK (length(btrim(name)) > 0),
    CONSTRAINT chk_users_username CHECK (username ~ '^[A-Za-z0-9._-]{3,30}$'),
    CONSTRAINT chk_users_role     CHECK (role IN ('owner', 'staff'))
);
-- Usernames are unique regardless of letter case.
CREATE UNIQUE INDEX IF NOT EXISTS ux_users_username_lower ON users (lower(username));
CREATE INDEX IF NOT EXISTS ix_users_role_active ON users (role, is_active);

-- ------------------------------------------------------- inventory_items ----
CREATE TABLE IF NOT EXISTS inventory_items (
    id           BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    name         VARCHAR(60)   NOT NULL,
    category     VARCHAR(20)   NOT NULL,
    unit         VARCHAR(15)   NOT NULL,
    quantity     NUMERIC(12,3) NOT NULL DEFAULT 0,
    min_level    NUMERIC(12,3) NOT NULL DEFAULT 0,
    supplier     VARCHAR(80),
    expiry_date  DATE,
    is_active    BOOLEAN       NOT NULL DEFAULT TRUE,   -- soft delete / archive flag
    archived_at  TIMESTAMPTZ,
    created_by   BIGINT REFERENCES users(id) ON DELETE SET NULL,
    created_at   TIMESTAMPTZ   NOT NULL DEFAULT now(),
    updated_at   TIMESTAMPTZ   NOT NULL DEFAULT now(),
    CONSTRAINT chk_items_name     CHECK (length(btrim(name)) > 0),
    CONSTRAINT chk_items_category CHECK (category IN ('Meat', 'Side Dish', 'Sauce', 'Supplies', 'Beverage')),
    CONSTRAINT chk_items_unit     CHECK (length(btrim(unit)) > 0),
    CONSTRAINT chk_items_quantity CHECK (quantity >= 0),
    CONSTRAINT chk_items_min      CHECK (min_level >= 0),
    CONSTRAINT chk_items_archive  CHECK ((is_active AND archived_at IS NULL) OR (NOT is_active AND archived_at IS NOT NULL))
);
-- Duplicate names are rejected among active items (case/space-insensitive).
-- An archived item's name can be reused later.
CREATE UNIQUE INDEX IF NOT EXISTS ux_inventory_items_name_active
    ON inventory_items (lower(btrim(name))) WHERE is_active;
CREATE INDEX IF NOT EXISTS ix_inventory_items_category ON inventory_items (category) WHERE is_active;
CREATE INDEX IF NOT EXISTS ix_inventory_items_expiry   ON inventory_items (expiry_date) WHERE is_active AND expiry_date IS NOT NULL;
CREATE INDEX IF NOT EXISTS ix_inventory_items_low      ON inventory_items (quantity, min_level) WHERE is_active;

-- ----------------------------------------------------- stock_transactions ----
-- Append-only audit ledger. Corrections are made with ADJUSTMENT rows.
CREATE TABLE IF NOT EXISTS stock_transactions (
    id               BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    item_id          BIGINT        NOT NULL REFERENCES inventory_items(id) ON DELETE RESTRICT,
    movement_type    VARCHAR(3)    NOT NULL,
    reason_code      VARCHAR(12)   NOT NULL,
    quantity         NUMERIC(12,3) NOT NULL,
    quantity_before  NUMERIC(12,3) NOT NULL,
    quantity_after   NUMERIC(12,3) NOT NULL,
    supplier         VARCHAR(80),
    notes            VARCHAR(500),
    new_expiry_date  DATE,
    user_id          BIGINT        NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    transaction_date TIMESTAMPTZ   NOT NULL DEFAULT now(),
    created_at       TIMESTAMPTZ   NOT NULL DEFAULT now(),
    CONSTRAINT chk_txn_type     CHECK (movement_type IN ('IN', 'OUT')),
    CONSTRAINT chk_txn_reason   CHECK (reason_code IN ('DELIVERY', 'USAGE', 'SPOILAGE', 'ADJUSTMENT')),
    CONSTRAINT chk_txn_quantity CHECK (quantity > 0),
    CONSTRAINT chk_txn_before   CHECK (quantity_before >= 0),
    CONSTRAINT chk_txn_after    CHECK (quantity_after >= 0),
    CONSTRAINT chk_txn_reason_matches_type CHECK (
        (movement_type = 'IN'  AND reason_code IN ('DELIVERY', 'ADJUSTMENT')) OR
        (movement_type = 'OUT' AND reason_code IN ('USAGE', 'SPOILAGE', 'ADJUSTMENT'))),
    CONSTRAINT chk_txn_balance  CHECK (
        (movement_type = 'IN'  AND quantity_after = quantity_before + quantity) OR
        (movement_type = 'OUT' AND quantity_after = quantity_before - quantity))
);
CREATE INDEX IF NOT EXISTS ix_stock_txn_item_date ON stock_transactions (item_id, transaction_date DESC);
CREATE INDEX IF NOT EXISTS ix_stock_txn_date      ON stock_transactions (transaction_date DESC);
CREATE INDEX IF NOT EXISTS ix_stock_txn_user      ON stock_transactions (user_id);
CREATE INDEX IF NOT EXISTS ix_stock_txn_reason    ON stock_transactions (reason_code, transaction_date DESC);

-- ----------------------------------------------- inventory_reconciliations ----
-- Preserves every physical-count reconciliation, including counts that matched.
CREATE TABLE IF NOT EXISTS inventory_reconciliations (
    id                BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    item_id           BIGINT        NOT NULL REFERENCES inventory_items(id) ON DELETE RESTRICT,
    system_quantity   NUMERIC(12,3) NOT NULL,
    counted_quantity  NUMERIC(12,3) NOT NULL,
    difference        NUMERIC(12,3) NOT NULL,
    transaction_id    BIGINT REFERENCES stock_transactions(id) ON DELETE RESTRICT,
    notes             VARCHAR(500),
    user_id           BIGINT        NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    created_at        TIMESTAMPTZ   NOT NULL DEFAULT now(),
    CONSTRAINT chk_recon_counted CHECK (counted_quantity >= 0),
    CONSTRAINT chk_recon_diff    CHECK (difference = counted_quantity - system_quantity)
);
CREATE INDEX IF NOT EXISTS ix_recon_item ON inventory_reconciliations (item_id, created_at DESC);

-- ------------------------------------------------------------ activity_logs ----
CREATE TABLE IF NOT EXISTS activity_logs (
    id           BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id      BIGINT REFERENCES users(id) ON DELETE SET NULL,
    action       VARCHAR(40)  NOT NULL,
    entity_type  VARCHAR(30),
    entity_id    BIGINT,
    description  VARCHAR(300) NOT NULL,
    metadata     JSONB        NOT NULL DEFAULT '{}'::jsonb,
    ip_address   VARCHAR(45),
    created_at   TIMESTAMPTZ  NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS ix_activity_created ON activity_logs (created_at DESC);
CREATE INDEX IF NOT EXISTS ix_activity_user    ON activity_logs (user_id);
CREATE INDEX IF NOT EXISTS ix_activity_login   ON activity_logs (action, created_at DESC);

-- ---------------------------------------------------- inventory_audit_logs ----
-- Written automatically by trigger trg_inventory_items_audit.
-- item_id intentionally has no foreign key so the history survives a hard delete.
CREATE TABLE IF NOT EXISTS inventory_audit_logs (
    id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    item_id     BIGINT      NOT NULL,
    operation   VARCHAR(6)  NOT NULL,
    old_data    JSONB,
    new_data    JSONB,
    changed_by  BIGINT REFERENCES users(id) ON DELETE SET NULL,
    changed_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
    CONSTRAINT chk_audit_operation CHECK (operation IN ('INSERT', 'UPDATE', 'DELETE'))
);
CREATE INDEX IF NOT EXISTS ix_audit_item    ON inventory_audit_logs (item_id, changed_at DESC);
CREATE INDEX IF NOT EXISTS ix_audit_changed ON inventory_audit_logs (changed_at DESC);

-- --------------------------------------------------------------- app_settings ----
CREATE TABLE IF NOT EXISTS app_settings (
    key          VARCHAR(60)  PRIMARY KEY,
    value        TEXT         NOT NULL,
    description  VARCHAR(200),
    updated_by   BIGINT REFERENCES users(id) ON DELETE SET NULL,
    updated_at   TIMESTAMPTZ  NOT NULL DEFAULT now(),
    CONSTRAINT chk_setting_expiry_days CHECK (
        CASE WHEN key = 'expiry_warning_days'
             THEN (CASE WHEN value ~ '^[0-9]{1,3}$' THEN value::int BETWEEN 1 AND 365 ELSE FALSE END)
             ELSE TRUE END),
    CONSTRAINT chk_setting_block_expired CHECK (
        key <> 'block_expired_restock' OR value IN ('true', 'false'))
);

-- ------------------------------------------------------------- php_sessions ----
-- Server-side session storage so logins survive container restarts/redeploys.
CREATE TABLE IF NOT EXISTS php_sessions (
    id             VARCHAR(128) PRIMARY KEY,
    data           TEXT        NOT NULL,
    last_activity  TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS ix_php_sessions_activity ON php_sessions (last_activity);

-- >>> database/migrations/002_functions_triggers.sql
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

-- >>> database/migrations/003_stored_procedures.sql
-- ============================================================================
-- Migration 003 - Stored procedures (exactly 2, created with CREATE PROCEDURE)
--
--   sp_record_stock_transaction()   every stock IN / OUT / spoilage / adjustment
--   sp_reconcile_inventory_count()  physical count -> adjustment via procedure 1
--
-- Both run atomically: if anything fails the whole CALL is rolled back.
-- Custom SQLSTATE codes are used so the API can map errors to HTTP statuses:
--   PS422 validation, PS404 not found, PS409 conflict.
-- ============================================================================

-- ---------------------------------------------------------------------------
-- Procedure 1: sp_record_stock_transaction
-- ---------------------------------------------------------------------------
CREATE OR REPLACE PROCEDURE sp_record_stock_transaction(
    p_item_id          BIGINT,
    p_movement_type    VARCHAR,       -- 'IN' | 'OUT'
    p_quantity         NUMERIC,       -- always positive
    p_reason_code      VARCHAR,       -- DELIVERY | USAGE | SPOILAGE | ADJUSTMENT
    p_notes            TEXT,
    p_supplier         VARCHAR,
    p_new_expiry_date  DATE,          -- only for IN / DELIVERY
    p_user_id          BIGINT,
    p_transaction_date TIMESTAMPTZ,
    INOUT p_transaction_id BIGINT DEFAULT NULL
)
LANGUAGE plpgsql
AS $$
DECLARE
    v_item      inventory_items%ROWTYPE;
    v_after     NUMERIC(12,3);
    v_type      VARCHAR(3);
    v_reason    VARCHAR(12);
    v_when      TIMESTAMPTZ;
    v_block     BOOLEAN;
    v_action    VARCHAR(40);
    v_text      TEXT;
    v_qty_text  TEXT;
BEGIN
    v_type   := upper(btrim(COALESCE(p_movement_type, '')));
    v_reason := upper(btrim(COALESCE(p_reason_code, '')));
    v_when   := COALESCE(p_transaction_date, now());

    -- ---- validation -------------------------------------------------------
    IF v_type NOT IN ('IN', 'OUT') THEN
        RAISE EXCEPTION 'Invalid movement type "%". Use IN or OUT.', COALESCE(p_movement_type, 'NULL')
            USING ERRCODE = 'PS422';
    END IF;
    IF p_quantity IS NULL OR p_quantity <= 0 THEN
        RAISE EXCEPTION 'Quantity must be greater than zero.' USING ERRCODE = 'PS422';
    END IF;
    IF p_quantity <> round(p_quantity, 3) THEN
        RAISE EXCEPTION 'Quantity can have at most 3 decimal places.' USING ERRCODE = 'PS422';
    END IF;
    IF p_quantity >= 1000000000 THEN
        RAISE EXCEPTION 'Quantity is too large.' USING ERRCODE = 'PS422';
    END IF;
    IF v_reason = '' THEN
        v_reason := CASE WHEN v_type = 'IN' THEN 'DELIVERY' ELSE 'USAGE' END;
    END IF;
    IF NOT ((v_type = 'IN'  AND v_reason IN ('DELIVERY', 'ADJUSTMENT')) OR
            (v_type = 'OUT' AND v_reason IN ('USAGE', 'SPOILAGE', 'ADJUSTMENT'))) THEN
        RAISE EXCEPTION 'Reason % is not valid for stock %.', v_reason, v_type USING ERRCODE = 'PS422';
    END IF;
    IF v_when > now() + interval '5 minutes' THEN
        RAISE EXCEPTION 'Transaction date cannot be in the future.' USING ERRCODE = 'PS422';
    END IF;
    IF p_user_id IS NULL OR NOT EXISTS (SELECT 1 FROM users WHERE id = p_user_id AND is_active) THEN
        RAISE EXCEPTION 'A valid active user is required to record a transaction.' USING ERRCODE = 'PS422';
    END IF;

    -- Make the acting user visible to trigger trg_inventory_items_audit (transaction-local).
    PERFORM set_config('app.current_user_id', p_user_id::text, true);

    -- ---- lock the item row so concurrent transactions are serialised -------
    SELECT * INTO v_item FROM inventory_items WHERE id = p_item_id FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Inventory item % does not exist.', p_item_id USING ERRCODE = 'PS404';
    END IF;
    IF NOT v_item.is_active THEN
        RAISE EXCEPTION '% is archived and cannot receive new transactions.', v_item.name USING ERRCODE = 'PS422';
    END IF;

    -- ---- expiry rules for deliveries --------------------------------------
    IF p_new_expiry_date IS NOT NULL AND NOT (v_type = 'IN' AND v_reason = 'DELIVERY') THEN
        RAISE EXCEPTION 'An expiry date can only be set when receiving a delivery.' USING ERRCODE = 'PS422';
    END IF;
    IF v_type = 'IN' AND v_reason = 'DELIVERY' THEN
        IF p_new_expiry_date IS NOT NULL AND p_new_expiry_date < CURRENT_DATE THEN
            RAISE EXCEPTION 'The new delivery expiry date cannot be in the past.' USING ERRCODE = 'PS422';
        END IF;
        SELECT (value = 'true') INTO v_block FROM app_settings WHERE key = 'block_expired_restock';
        IF COALESCE(v_block, TRUE)
           AND v_item.expiry_date IS NOT NULL AND v_item.expiry_date < CURRENT_DATE
           AND p_new_expiry_date IS NULL THEN
            RAISE EXCEPTION '% is expired. Enter the new delivery''s expiry date before restocking.', v_item.name
                USING ERRCODE = 'PS422';
        END IF;
    END IF;

    -- ---- balance ----------------------------------------------------------
    IF v_type = 'OUT' AND p_quantity > v_item.quantity THEN
        RAISE EXCEPTION 'Not enough % in stock. Available: % %.', v_item.name,
            trim(trailing '.' FROM trim(trailing '0' FROM v_item.quantity::text)), v_item.unit
            USING ERRCODE = 'PS422';
    END IF;
    v_after := CASE WHEN v_type = 'IN' THEN v_item.quantity + p_quantity ELSE v_item.quantity - p_quantity END;

    -- ---- write the ledger row (trigger trg_stock_transactions_validate fires here)
    INSERT INTO stock_transactions
        (item_id, movement_type, reason_code, quantity, quantity_before, quantity_after,
         supplier, notes, new_expiry_date, user_id, transaction_date)
    VALUES
        (p_item_id, v_type, v_reason, p_quantity, v_item.quantity, v_after,
         NULLIF(btrim(p_supplier), ''), NULLIF(btrim(p_notes), ''), p_new_expiry_date, p_user_id, v_when)
    RETURNING id INTO p_transaction_id;

    -- ---- update inventory (triggers 1 and 3 fire here) ---------------------
    UPDATE inventory_items
       SET quantity    = v_after,
           expiry_date = CASE WHEN p_new_expiry_date IS NOT NULL THEN p_new_expiry_date ELSE expiry_date END
     WHERE id = p_item_id;

    -- ---- activity feed ------------------------------------------------------
    v_qty_text := trim(trailing '.' FROM trim(trailing '0' FROM p_quantity::numeric(12,3)::text)) || ' ' || v_item.unit;
    IF v_reason = 'SPOILAGE' THEN
        v_action := 'SPOILAGE';    v_text := format('Spoilage logged · %s (%s)', v_item.name, v_qty_text);
    ELSIF v_reason = 'ADJUSTMENT' THEN
        v_action := 'ADJUSTMENT';  v_text := format('Stock adjusted %s · %s (%s)', lower(v_type), v_item.name, v_qty_text);
    ELSIF v_type = 'IN' THEN
        v_action := 'STOCK_IN';    v_text := format('Stock received · %s (%s)', v_item.name, v_qty_text);
    ELSE
        v_action := 'STOCK_OUT';   v_text := format('Stock used · %s (%s)', v_item.name, v_qty_text);
    END IF;

    INSERT INTO activity_logs (user_id, action, entity_type, entity_id, description, metadata)
    VALUES (p_user_id, v_action, 'inventory_item', p_item_id, v_text,
            jsonb_build_object('transaction_id', p_transaction_id, 'movement_type', v_type,
                               'reason_code', v_reason, 'quantity', p_quantity,
                               'quantity_after', v_after));
END;
$$;

COMMENT ON PROCEDURE sp_record_stock_transaction(BIGINT, VARCHAR, NUMERIC, VARCHAR, TEXT, VARCHAR, DATE, BIGINT, TIMESTAMPTZ, BIGINT) IS
    'Validates and records one stock movement atomically: locks the item, inserts the ledger row, updates the quantity, logs activity. Never lets stock go negative.';

-- ---------------------------------------------------------------------------
-- Procedure 2: sp_reconcile_inventory_count
-- ---------------------------------------------------------------------------
CREATE OR REPLACE PROCEDURE sp_reconcile_inventory_count(
    p_item_id          BIGINT,
    p_counted_quantity NUMERIC,
    p_notes            TEXT,
    p_user_id          BIGINT,
    INOUT p_reconciliation_id BIGINT DEFAULT NULL
)
LANGUAGE plpgsql
AS $$
DECLARE
    v_item   inventory_items%ROWTYPE;
    v_diff   NUMERIC(12,3);
    v_txn_id BIGINT := NULL;
    v_note   TEXT;
BEGIN
    IF p_counted_quantity IS NULL OR p_counted_quantity < 0 THEN
        RAISE EXCEPTION 'The counted quantity must be zero or greater.' USING ERRCODE = 'PS422';
    END IF;
    IF p_counted_quantity <> round(p_counted_quantity, 3) THEN
        RAISE EXCEPTION 'The counted quantity can have at most 3 decimal places.' USING ERRCODE = 'PS422';
    END IF;
    IF p_counted_quantity >= 1000000000 THEN
        RAISE EXCEPTION 'The counted quantity is too large.' USING ERRCODE = 'PS422';
    END IF;

    PERFORM set_config('app.current_user_id', COALESCE(p_user_id::text, ''), true);

    SELECT * INTO v_item FROM inventory_items WHERE id = p_item_id FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Inventory item % does not exist.', p_item_id USING ERRCODE = 'PS404';
    END IF;
    IF NOT v_item.is_active THEN
        RAISE EXCEPTION '% is archived and cannot be reconciled.', v_item.name USING ERRCODE = 'PS422';
    END IF;

    v_diff := p_counted_quantity - v_item.quantity;
    v_note := 'Physical count reconciliation: system ' || v_item.quantity::text || ', counted '
              || p_counted_quantity::numeric(12,3)::text
              || COALESCE(' · ' || NULLIF(btrim(p_notes), ''), '');

    IF v_diff <> 0 THEN
        -- The stock change itself always goes through procedure 1.
        CALL sp_record_stock_transaction(
            p_item_id,
            CASE WHEN v_diff > 0 THEN 'IN' ELSE 'OUT' END,
            abs(v_diff),
            'ADJUSTMENT',
            left(v_note, 500),
            NULL::VARCHAR,
            NULL::DATE,
            p_user_id,
            now(),
            v_txn_id);
    END IF;

    INSERT INTO inventory_reconciliations
        (item_id, system_quantity, counted_quantity, difference, transaction_id, notes, user_id)
    VALUES
        (p_item_id, v_item.quantity, p_counted_quantity, v_diff, v_txn_id,
         NULLIF(btrim(p_notes), ''), p_user_id)
    RETURNING id INTO p_reconciliation_id;

    IF v_diff = 0 THEN
        INSERT INTO activity_logs (user_id, action, entity_type, entity_id, description, metadata)
        VALUES (p_user_id, 'RECONCILIATION', 'inventory_item', p_item_id,
                format('Count verified · %s matched the system quantity', v_item.name),
                jsonb_build_object('reconciliation_id', p_reconciliation_id, 'difference', 0));
    END IF;
END;
$$;

COMMENT ON PROCEDURE sp_reconcile_inventory_count(BIGINT, NUMERIC, TEXT, BIGINT, BIGINT) IS
    'Compares a physical count with the system quantity, records the difference as an ADJUSTMENT via sp_record_stock_transaction, and stores a reconciliation record.';

-- >>> database/migrations/004_default_settings.sql
-- ============================================================================
-- Migration 004 - Default application settings (never overwrites existing values)
-- ============================================================================
INSERT INTO app_settings (key, value, description) VALUES
    ('expiry_warning_days',   '7',    'Flag items that expire within this many days (1-365).'),
    ('block_expired_restock', 'true', 'Require a new expiry date when restocking an item that is already expired.')
ON CONFLICT (key) DO NOTHING;
