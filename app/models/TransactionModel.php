<?php
declare(strict_types=1);

namespace App\Models;

use App\Database\Database;
use App\Services\Format;

final class TransactionModel
{
    /** Filters accepted by the history list. */
    public const TYPES = ['in', 'out', 'spoilage', 'adjustment'];

    /**
     * Calls stored procedure sp_record_stock_transaction (procedure 1). Returns the new transaction id.
     * Throws PDOException with SQLSTATE PS422/PS404/PS409 on business-rule violations.
     */
    public static function callRecord(int $itemId, string $type, string $qty, string $reason, ?string $notes, ?string $supplier, ?string $newExpiry, int $userId, ?string $when): int
    {
        $stmt = Database::pdo()->prepare(
            'CALL sp_record_stock_transaction(
                CAST(? AS bigint), CAST(? AS varchar), CAST(? AS numeric), CAST(? AS varchar), CAST(? AS text),
                CAST(? AS varchar), CAST(? AS date), CAST(? AS bigint), CAST(? AS timestamptz), NULL)'
        );
        $stmt->execute([$itemId, $type, $qty, $reason, $notes, $supplier, $newExpiry, $userId, $when]);
        return (int) $stmt->fetchColumn();
    }

    /** Calls sp_reconcile_inventory_count (procedure 2). Returns the reconciliation id. */
    public static function callReconcile(int $itemId, string $counted, ?string $notes, int $userId): int
    {
        $stmt = Database::pdo()->prepare(
            'CALL sp_reconcile_inventory_count(CAST(? AS bigint), CAST(? AS numeric), CAST(? AS text), CAST(? AS bigint), NULL)'
        );
        $stmt->execute([$itemId, $counted, $notes, $userId]);
        return (int) $stmt->fetchColumn();
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        $rows = self::query(['id' => $id], 1, 0)['rows'];
        return $rows[0] ?? null;
    }

    /**
     * @param array{id?:int,type?:?string,item_id?:?int,from?:?string,to?:?string} $f
     * @return array{rows:list<array<string,mixed>>,total:int}
     */
    public static function query(array $f, int $limit, int $offset): array
    {
        $where = [];
        $params = [];
        if (!empty($f['id'])) {
            $where[] = 't.id = ?';
            $params[] = $f['id'];
        }
        if (!empty($f['item_id'])) {
            $where[] = 't.item_id = ?';
            $params[] = $f['item_id'];
        }
        switch ($f['type'] ?? null) {
            case 'in':         $where[] = "t.movement_type = 'IN' AND t.reason_code = 'DELIVERY'"; break;
            case 'out':        $where[] = "t.movement_type = 'OUT' AND t.reason_code = 'USAGE'"; break;
            case 'spoilage':   $where[] = "t.reason_code = 'SPOILAGE'"; break;
            case 'adjustment': $where[] = "t.reason_code = 'ADJUSTMENT'"; break;
        }
        if (!empty($f['from'])) {
            $where[] = 't.transaction_date >= CAST(? AS date)';
            $params[] = $f['from'];
        }
        if (!empty($f['to'])) {
            $where[] = 't.transaction_date < CAST(? AS date) + 1';
            $params[] = $f['to'];
        }
        $w = $where ? ' WHERE ' . implode(' AND ', $where) : '';

        $count = Database::pdo()->prepare("SELECT COUNT(*) FROM stock_transactions t$w");
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $stmt = Database::pdo()->prepare(
            "SELECT t.id, t.item_id, i.name AS item_name, i.unit, t.movement_type, t.reason_code, t.quantity,
                    t.quantity_before, t.quantity_after, t.supplier, t.notes, t.new_expiry_date,
                    t.transaction_date, u.name AS user_name
             FROM stock_transactions t
             JOIN inventory_items i ON i.id = t.item_id
             JOIN users u ON u.id = t.user_id$w
             ORDER BY t.transaction_date DESC, t.id DESC LIMIT " . (int) $limit . ' OFFSET ' . (int) $offset
        );
        $stmt->execute($params);
        $rows = array_map(
            static fn ($r) => Format::row($r, ['quantity', 'quantity_before', 'quantity_after'], ['id', 'item_id']),
            $stmt->fetchAll()
        );
        return ['rows' => $rows, 'total' => $total];
    }
}
