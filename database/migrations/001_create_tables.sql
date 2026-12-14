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
