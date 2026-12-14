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
