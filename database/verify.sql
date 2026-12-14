-- ============================================================================
-- Verification queries. Run with:  psql "$DATABASE_URL" -f database/verify.sql
-- ============================================================================

-- 1) Exactly 3 user-defined triggers (internal FK triggers are excluded)
SELECT tgname AS trigger_name, tgrelid::regclass AS on_table,
       CASE WHEN tgtype & 2 = 2 THEN 'BEFORE' ELSE 'AFTER' END AS timing,
       concat_ws(' OR ', CASE WHEN tgtype & 4 = 4 THEN 'INSERT' END,
                         CASE WHEN tgtype & 16 = 16 THEN 'UPDATE' END,
                         CASE WHEN tgtype & 8 = 8 THEN 'DELETE' END) AS events,
       tgfoid::regproc AS function
FROM pg_trigger WHERE NOT tgisinternal ORDER BY tgname;

-- 2) Exactly 2 user-defined functions
SELECT p.proname AS function_name, pg_get_function_result(p.oid) AS returns
FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
WHERE n.nspname = 'public' AND p.prokind = 'f' ORDER BY 1;

-- 3) Exactly 2 stored procedures
SELECT p.proname AS procedure_name, pg_get_function_arguments(p.oid) AS arguments
FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
WHERE n.nspname = 'public' AND p.prokind = 'p' ORDER BY 1;

-- 4) One-line summary: expect 3 | 2 | 2
SELECT (SELECT count(*) FROM pg_trigger WHERE NOT tgisinternal) AS triggers,
       (SELECT count(*) FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname='public' AND p.prokind='f') AS functions,
       (SELECT count(*) FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname='public' AND p.prokind='p') AS procedures;

-- 5) Proof that the objects are used by the application (counts grow as the app is used)
SELECT 'ledger rows written by sp_record_stock_transaction' AS evidence, count(*) FROM stock_transactions
UNION ALL SELECT 'reconciliations (sp_reconcile_inventory_count)', count(*) FROM inventory_reconciliations
UNION ALL SELECT 'audit rows written by trg_inventory_items_audit', count(*) FROM inventory_audit_logs
UNION ALL SELECT 'current low-stock items (fn_low_stock_count)', fn_low_stock_count();
