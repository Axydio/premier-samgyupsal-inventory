<?php
declare(strict_types=1);

namespace App\Models;

use App\Database\Database;
use App\Services\Format;
use App\Services\HttpException;
use PDO;

final class InventoryModel
{
    public const CATEGORIES = ['Meat', 'Side Dish', 'Sauce', 'Supplies', 'Beverage'];
    public const STATUSES = ['In stock', 'Low stock', 'Out of stock', 'Expiring soon', 'Expired'];

    private const SORTS = [
        'name'        => 'lower(name)',
        'category'    => 'category',
        'quantity'    => 'quantity',
        'min_level'   => 'min_level',
        'supplier'    => "lower(COALESCE(supplier, ''))",
        'expiry_date' => 'expiry_date',
        'status'      => "CASE stock_status WHEN 'Out of stock' THEN 1 WHEN 'Expired' THEN 2 WHEN 'Low stock' THEN 3 WHEN 'Expiring soon' THEN 4 ELSE 5 END",
    ];

    /**
     * Search / filter / sort, all executed by PostgreSQL.
     * @param array{q?:?string,category?:?string,status?:?string,sort?:?string,dir?:?string} $f
     * @return list<array<string,mixed>>
     */
    public static function list(array $f): array
    {
        $where = [];
        $params = [];
        if (!empty($f['q'])) {
            $where[] = '(name ILIKE ? OR category ILIKE ? OR COALESCE(supplier, \'\') ILIKE ?)';
            $like = Format::like($f['q']);
            array_push($params, $like, $like, $like);
        }
        if (!empty($f['category'])) {
            $where[] = 'category = ?';
            $params[] = $f['category'];
        }
        if (!empty($f['status'])) {
            $where[] = 'stock_status = ?';
            $params[] = $f['status'];
        }
        $sort = self::SORTS[$f['sort'] ?? 'name'] ?? self::SORTS['name'];
        $dir = strtolower($f['dir'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';
        $nulls = ($f['sort'] ?? '') === 'expiry_date' ? ' NULLS LAST' : '';

        $sql = 'SELECT id, name, category, unit, quantity, min_level, supplier, expiry_date, days_to_expiry, stock_status, created_at, updated_at
                FROM v_inventory_status' . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
             . " ORDER BY $sort $dir$nulls, lower(name) ASC LIMIT 1000";
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);
        return array_map([Format::class, 'item'], $stmt->fetchAll());
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT id, name, category, unit, quantity, min_level, supplier, expiry_date, days_to_expiry, stock_status, created_at, updated_at
             FROM v_inventory_status WHERE id = ?'
        );
        $stmt->execute([$id]);
        $r = $stmt->fetch();
        return $r ? Format::item($r) : null;
    }

    /**
     * Create an item. A non-zero starting quantity is booked as an opening-stock delivery through
     * sp_record_stock_transaction so the ledger always explains the on-hand quantity.
     * @param array<string,mixed> $d
     */
    public static function create(array $d, int $userId): int
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            self::setActor($userId);
            $stmt = $pdo->prepare(
                'INSERT INTO inventory_items (name, category, unit, quantity, min_level, supplier, expiry_date, created_by)
                 VALUES (?, ?, ?, 0, ?, ?, ?, ?) RETURNING id'
            );
            $stmt->execute([$d['name'], $d['category'], $d['unit'], $d['min_level'], $d['supplier'], $d['expiry_date'], $userId]);
            $id = (int) $stmt->fetchColumn();

            if ((float) $d['quantity'] > 0) {
                TransactionModel::callRecord($id, 'IN', $d['quantity'], 'DELIVERY', 'Opening stock', $d['supplier'], null, $userId, null);
            }
            ActivityModel::log($userId, 'ITEM_CREATED', 'inventory_item', $id, 'Item added · ' . $d['name']);
            $pdo->commit();
            return $id;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Update an item. Descriptive fields are updated directly (audited by trigger 3).
     * A changed quantity is NOT written directly: it becomes a count reconciliation, i.e. an
     * ADJUSTMENT ledger entry created by sp_reconcile_inventory_count.
     * @param array<string,mixed> $d
     */
    public static function update(int $id, array $d, int $userId): void
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            self::setActor($userId);
            $cur = $pdo->prepare('SELECT quantity, name FROM inventory_items WHERE id = ? AND is_active FOR UPDATE');
            $cur->execute([$id]);
            $row = $cur->fetch();
            if (!$row) {
                throw HttpException::notFound('That inventory item was not found (it may have been archived).');
            }
            $upd = $pdo->prepare(
                'UPDATE inventory_items SET name = ?, category = ?, unit = ?, min_level = ?, supplier = ?, expiry_date = ? WHERE id = ?'
            );
            $upd->execute([$d['name'], $d['category'], $d['unit'], $d['min_level'], $d['supplier'], $d['expiry_date'], $id]);

            if (abs((float) $d['quantity'] - (float) $row['quantity']) > 0.0000001) {
                $r = $pdo->prepare('CALL sp_reconcile_inventory_count(CAST(? AS bigint), CAST(? AS numeric), CAST(? AS text), CAST(? AS bigint), NULL)');
                $r->execute([$id, $d['quantity'], 'Quantity corrected from the item edit form', $userId]);
            }
            ActivityModel::log($userId, 'ITEM_UPDATED', 'inventory_item', $id, 'Item updated · ' . $d['name']);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Remove an item. Items with no history are deleted outright; items that have transactions or
     * reconciliations are archived (soft delete) so the ledger is preserved.
     * @return 'deleted'|'archived'
     */
    public static function remove(int $id, int $userId): string
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            self::setActor($userId);
            $cur = $pdo->prepare('SELECT name FROM inventory_items WHERE id = ? AND is_active FOR UPDATE');
            $cur->execute([$id]);
            $name = $cur->fetchColumn();
            if ($name === false) {
                throw HttpException::notFound('That inventory item was not found.');
            }
            $hist = $pdo->prepare('SELECT (SELECT COUNT(*) FROM stock_transactions WHERE item_id = ?) + (SELECT COUNT(*) FROM inventory_reconciliations WHERE item_id = ?)');
            $hist->execute([$id, $id]);
            if ((int) $hist->fetchColumn() === 0) {
                $pdo->prepare('DELETE FROM inventory_items WHERE id = ?')->execute([$id]);
                $mode = 'deleted';
                ActivityModel::log($userId, 'ITEM_DELETED', 'inventory_item', $id, 'Item deleted · ' . $name);
            } else {
                $pdo->prepare('UPDATE inventory_items SET is_active = FALSE, archived_at = now() WHERE id = ?')->execute([$id]);
                $mode = 'archived';
                ActivityModel::log($userId, 'ITEM_ARCHIVED', 'inventory_item', $id, 'Item archived · ' . $name . ' (history kept)');
            }
            $pdo->commit();
            return $mode;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Tell trigger trg_inventory_items_audit who is making the change (transaction-local). */
    public static function setActor(int $userId): void
    {
        Database::pdo()->prepare("SELECT set_config('app.current_user_id', ?, true)")->execute([(string) $userId]);
    }

    /** @return list<array<string,mixed>> */
    public static function lowStock(): array
    {
        $rows = Database::pdo()->query(
            'SELECT id, name, category, unit, quantity, min_level, supplier, expiry_date, days_to_expiry, stock_status
             FROM v_inventory_status WHERE quantity <= min_level
             ORDER BY (quantity - min_level) ASC, lower(name)'
        )->fetchAll();
        return array_map([Format::class, 'item'], $rows);
    }

    /** Items with stock on hand that are expired or expire within $days. @return list<array<string,mixed>> */
    public static function expiring(int $days): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT id, name, category, unit, quantity, min_level, supplier, expiry_date, days_to_expiry, stock_status
             FROM v_inventory_status
             WHERE expiry_date IS NOT NULL AND quantity > 0 AND days_to_expiry <= ?
             ORDER BY days_to_expiry ASC, lower(name)'
        );
        $stmt->bindValue(1, $days, PDO::PARAM_INT);
        $stmt->execute();
        return array_map([Format::class, 'item'], $stmt->fetchAll());
    }
}
