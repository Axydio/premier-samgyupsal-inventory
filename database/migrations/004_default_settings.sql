-- ============================================================================
-- Migration 004 - Default application settings (never overwrites existing values)
-- ============================================================================
INSERT INTO app_settings (key, value, description) VALUES
    ('expiry_warning_days',   '7',    'Flag items that expire within this many days (1-365).'),
    ('block_expired_restock', 'true', 'Require a new expiry date when restocking an item that is already expired.')
ON CONFLICT (key) DO NOTHING;
