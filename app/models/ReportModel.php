<?php
declare(strict_types=1);

namespace App\Models;

use App\Database\Database;
use App\Services\Format;

/**
 * The four reports. Every figure is calculated by PostgreSQL.
 * Each report returns: title, kpis, columns (key,label,type,[unit],[csv_only]) and rows.
 */
final class ReportModel
{
    public const TYPES = ['inventory', 'usage', 'waste', 'alerts'];

    /** @return array<string,mixed> */
    public static function build(string $type, ?string $from, ?string $to): array
    {
        $report = match ($type) {
            'inventory' => self::inventory($from, $to),
            'usage'     => self::usage($from, $to),
            'waste'     => self::waste($from, $to),
            'alerts'    => self::alerts(),
        };
        return ['type' => $type, 'from' => $from, 'to' => $to] + $report;
    }

    /** @return array{0:string,1:list<mixed>} SQL fragment + params restricting t.transaction_date */
    private static function range(?string $from, ?string $to): array
    {
        $sql = '';
        $params = [];
        if ($from) {
            $sql .= ' AND t.transaction_date >= CAST(? AS date)';
            $params[] = $from;
        }
        if ($to) {
            $sql .= ' AND t.transaction_date < CAST(? AS date) + 1';
            $params[] = $to;
        }
        return [$sql, $params];
    }

    /** @return array<string,mixed> */
    private static function inventory(?string $from, ?string $to): array
    {
        [$rangeSql, $params] = self::range($from, $to);
        $stmt = Database::pdo()->prepare(
            "SELECT v.name, v.category, v.unit, v.quantity, v.min_level, v.supplier, v.expiry_date, v.stock_status,
                    COALESCE(m.received, 0) AS received, COALESCE(m.used, 0) AS used
             FROM v_inventory_status v
             LEFT JOIN (
                 SELECT t.item_id,
                        SUM(t.quantity) FILTER (WHERE t.movement_type = 'IN')  AS received,
                        SUM(t.quantity) FILTER (WHERE t.movement_type = 'OUT') AS used
                 FROM stock_transactions t WHERE TRUE$rangeSql GROUP BY t.item_id
             ) m ON m.item_id = v.id
             ORDER BY v.category, lower(v.name)"
        );
        $stmt->execute($params);
        $rows = array_map(static fn ($r) => Format::row($r, ['quantity', 'min_level', 'received', 'used']), $stmt->fetchAll());
        $attention = count(array_filter($rows, static fn ($r) => in_array($r['stock_status'], ['Low stock', 'Out of stock'], true)));
        return [
            'title' => 'Current Inventory Report',
            'note'  => 'Quantities on hand are current. "Received" and "Used" cover the selected date range.',
            'kpis'  => [
                ['label' => 'Inventory items', 'value' => count($rows)],
                ['label' => 'Needs restocking', 'value' => $attention],
                ['label' => 'Expired or expiring', 'value' => count(array_filter($rows, static fn ($r) => in_array($r['stock_status'], ['Expired', 'Expiring soon'], true)))],
            ],
            'columns' => [
                ['key' => 'name', 'label' => 'Item', 'type' => 'text'],
                ['key' => 'category', 'label' => 'Category', 'type' => 'text'],
                ['key' => 'quantity', 'label' => 'On hand', 'type' => 'qty', 'unit' => 'unit'],
                ['key' => 'min_level', 'label' => 'Minimum', 'type' => 'qty', 'unit' => 'unit'],
                ['key' => 'received', 'label' => 'Received (range)', 'type' => 'qty', 'unit' => 'unit'],
                ['key' => 'used', 'label' => 'Out (range)', 'type' => 'qty', 'unit' => 'unit'],
                ['key' => 'supplier', 'label' => 'Supplier', 'type' => 'text'],
                ['key' => 'expiry_date', 'label' => 'Expiry', 'type' => 'date'],
                ['key' => 'stock_status', 'label' => 'Status', 'type' => 'status'],
                ['key' => 'unit', 'label' => 'Unit', 'type' => 'text', 'csv_only' => true],
            ],
            'rows' => $rows,
        ];
    }

    /** @return array<string,mixed> */
    private static function usage(?string $from, ?string $to): array
    {
        [$rangeSql, $params] = self::range($from, $to);
        $stmt = Database::pdo()->prepare(
            "SELECT i.name, i.category, i.unit, SUM(t.quantity) AS used, COUNT(*) AS transactions,
                    MAX(t.transaction_date) AS last_used
             FROM stock_transactions t JOIN inventory_items i ON i.id = t.item_id
             WHERE t.movement_type = 'OUT' AND t.reason_code = 'USAGE'$rangeSql
             GROUP BY i.id, i.name, i.category, i.unit
             ORDER BY SUM(t.quantity) DESC, lower(i.name)"
        );
        $stmt->execute($params);
        $rows = array_map(static fn ($r) => Format::row($r, ['used'], ['transactions']), $stmt->fetchAll());
        return [
            'title' => 'Stock Usage Report',
            'note'  => 'Kitchen usage (stock out) per item. Spoilage and count adjustments are excluded.',
            'kpis'  => [
                ['label' => 'Items used', 'value' => count($rows)],
                ['label' => 'Usage records', 'value' => array_sum(array_column($rows, 'transactions'))],
                ['label' => 'Top item', 'value' => $rows[0]['name'] ?? '—'],
            ],
            'columns' => [
                ['key' => 'name', 'label' => 'Item', 'type' => 'text'],
                ['key' => 'category', 'label' => 'Category', 'type' => 'text'],
                ['key' => 'used', 'label' => 'Total used', 'type' => 'qty', 'unit' => 'unit'],
                ['key' => 'transactions', 'label' => 'Records', 'type' => 'number'],
                ['key' => 'last_used', 'label' => 'Last used', 'type' => 'datetime'],
                ['key' => 'unit', 'label' => 'Unit', 'type' => 'text', 'csv_only' => true],
            ],
            'rows' => $rows,
        ];
    }

    /** @return array<string,mixed> */
    private static function waste(?string $from, ?string $to): array
    {
        [$rangeSql, $params] = self::range($from, $to);
        $stmt = Database::pdo()->prepare(
            "SELECT t.transaction_date, i.name, i.category, i.unit, t.quantity, t.notes, u.name AS recorded_by
             FROM stock_transactions t
             JOIN inventory_items i ON i.id = t.item_id JOIN users u ON u.id = t.user_id
             WHERE t.reason_code = 'SPOILAGE'$rangeSql
             ORDER BY t.transaction_date DESC, t.id DESC"
        );
        $stmt->execute($params);
        $rows = array_map(static fn ($r) => Format::row($r, ['quantity']), $stmt->fetchAll());
        $byItem = [];
        foreach ($rows as $r) {
            $byItem[$r['name']] = ($byItem[$r['name']] ?? 0) + $r['quantity'];
        }
        arsort($byItem);
        return [
            'title' => 'Spoilage and Waste Report',
            'note'  => 'Every spoilage / waste record logged in the date range.',
            'kpis'  => [
                ['label' => 'Spoilage records', 'value' => count($rows)],
                ['label' => 'Items affected', 'value' => count($byItem)],
                ['label' => 'Most wasted item', 'value' => $byItem ? array_key_first($byItem) : '—'],
            ],
            'columns' => [
                ['key' => 'transaction_date', 'label' => 'Date', 'type' => 'datetime'],
                ['key' => 'name', 'label' => 'Item', 'type' => 'text'],
                ['key' => 'category', 'label' => 'Category', 'type' => 'text'],
                ['key' => 'quantity', 'label' => 'Quantity', 'type' => 'qty', 'unit' => 'unit'],
                ['key' => 'notes', 'label' => 'Notes', 'type' => 'text'],
                ['key' => 'recorded_by', 'label' => 'Recorded by', 'type' => 'text'],
                ['key' => 'unit', 'label' => 'Unit', 'type' => 'text', 'csv_only' => true],
            ],
            'rows' => $rows,
        ];
    }

    /** @return array<string,mixed> */
    private static function alerts(): array
    {
        $rows = array_map([Format::class, 'item'], Database::pdo()->query(
            "SELECT id, name, category, unit, quantity, min_level, supplier, expiry_date, days_to_expiry, stock_status
             FROM v_inventory_status WHERE stock_status <> 'In stock'
             ORDER BY CASE stock_status WHEN 'Out of stock' THEN 1 WHEN 'Expired' THEN 2 WHEN 'Low stock' THEN 3 ELSE 4 END, lower(name)"
        )->fetchAll());
        $count = static fn (string $s) => count(array_filter($rows, static fn ($r) => $r['stock_status'] === $s));
        return [
            'title' => 'Low-Stock and Expiry Report',
            'note'  => 'Snapshot of items needing attention today; the date range does not apply to this report.',
            'kpis'  => [
                ['label' => 'Low / out of stock', 'value' => $count('Low stock') + $count('Out of stock')],
                ['label' => 'Expiring soon', 'value' => $count('Expiring soon')],
                ['label' => 'Expired', 'value' => $count('Expired')],
            ],
            'columns' => [
                ['key' => 'name', 'label' => 'Item', 'type' => 'text'],
                ['key' => 'category', 'label' => 'Category', 'type' => 'text'],
                ['key' => 'quantity', 'label' => 'On hand', 'type' => 'qty', 'unit' => 'unit'],
                ['key' => 'min_level', 'label' => 'Minimum', 'type' => 'qty', 'unit' => 'unit'],
                ['key' => 'supplier', 'label' => 'Supplier', 'type' => 'text'],
                ['key' => 'expiry_date', 'label' => 'Expiry', 'type' => 'date'],
                ['key' => 'days_to_expiry', 'label' => 'Days to expiry', 'type' => 'number'],
                ['key' => 'stock_status', 'label' => 'Status', 'type' => 'status'],
                ['key' => 'unit', 'label' => 'Unit', 'type' => 'text', 'csv_only' => true],
            ],
            'rows' => $rows,
        ];
    }
}
