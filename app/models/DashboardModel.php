<?php
declare(strict_types=1);

namespace App\Models;

use App\Database\Database;

final class DashboardModel
{
    /**
     * Summary counters. "Low stock" comes from the database function fn_low_stock_count().
     * @return array{total:int,low_stock:int,out_of_stock:int,near_expiry:int,expired:int}
     */
    public static function counts(int $warningDays): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) AS total,
                    COUNT(*) FILTER (WHERE quantity <= 0) AS out_of_stock,
                    COUNT(*) FILTER (WHERE quantity > 0 AND days_to_expiry BETWEEN 0 AND ?) AS near_expiry,
                    COUNT(*) FILTER (WHERE quantity > 0 AND days_to_expiry < 0) AS expired,
                    fn_low_stock_count() AS low_stock
             FROM v_inventory_status'
        );
        $stmt->bindValue(1, $warningDays, \PDO::PARAM_INT);
        $stmt->execute();
        $r = $stmt->fetch();
        return array_map('intval', $r);
    }

    /** Stock in/out quantities per day for the last 7 days (business timezone). @return list<array<string,mixed>> */
    public static function movement(): array
    {
        $rows = Database::pdo()->query(
            "SELECT d.day::date AS day, to_char(d.day, 'Dy') AS label,
                    COALESCE(SUM(t.quantity) FILTER (WHERE t.movement_type = 'IN'), 0) AS qty_in,
                    COALESCE(SUM(t.quantity) FILTER (WHERE t.movement_type = 'OUT'), 0) AS qty_out
             FROM (SELECT (CURRENT_DATE - 6 + g) AS day FROM generate_series(0, 6) g) d
             LEFT JOIN stock_transactions t ON t.transaction_date::date = d.day
                  AND t.transaction_date >= CURRENT_DATE - 6
             GROUP BY d.day ORDER BY d.day"
        )->fetchAll();
        return array_map(static fn ($r) => [
            'day' => $r['day'], 'label' => $r['label'], 'in' => (float) $r['qty_in'], 'out' => (float) $r['qty_out'],
        ], $rows);
    }

    /** @return list<array{category:string,count:int}> */
    public static function categories(): array
    {
        $map = [];
        foreach (Database::pdo()->query('SELECT category, COUNT(*) AS c FROM inventory_items WHERE is_active GROUP BY category')->fetchAll() as $r) {
            $map[$r['category']] = (int) $r['c'];
        }
        return array_map(static fn ($c) => ['category' => $c, 'count' => $map[$c] ?? 0], InventoryModel::CATEGORIES);
    }

    /** @return array<string,mixed> */
    public static function dbStatus(): array
    {
        $t = microtime(true);
        Database::pdo()->query('SELECT 1')->fetchColumn();
        return ['connected' => true, 'engine' => 'PostgreSQL', 'latency_ms' => (int) round((microtime(true) - $t) * 1000)];
    }

    /** Detailed status for the owner's Settings page, including the required database objects. @return array<string,mixed> */
    public static function dbDetails(): array
    {
        $pdo = Database::pdo();
        $row = $pdo->query('SELECT current_database() AS db, current_setting(\'server_version\') AS version, current_setting(\'TimeZone\') AS tz')->fetch();
        $objects = $pdo->query(
            "SELECT
               (SELECT COUNT(*) FROM pg_trigger t WHERE NOT t.tgisinternal) AS triggers,
               (SELECT COUNT(*) FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
                 WHERE n.nspname = 'public' AND p.prokind = 'f') AS functions,
               (SELECT COUNT(*) FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
                 WHERE n.nspname = 'public' AND p.prokind = 'p') AS procedures"
        )->fetch();
        $migrations = $pdo->query('SELECT version, applied_at FROM schema_migrations ORDER BY version')->fetchAll();
        return DashboardModel::dbStatus() + [
            'database' => $row['db'], 'version' => $row['version'], 'timezone' => $row['tz'],
            'objects' => array_map('intval', $objects), 'migrations' => $migrations,
        ];
    }
}
