<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Models\InventoryModel;
use App\Models\TransactionModel;
use App\Services\HttpException;
use App\Services\Request;
use App\Services\Response;
use App\Services\Validator;

final class TransactionController
{
    /** GET /api/transactions?type=&item_id=&from=&to=&page=&per_page= */
    public static function index(Request $r, ?array $user): never
    {
        $type = $r->q('type');
        if ($type !== null && !in_array($type, TransactionModel::TYPES, true)) {
            throw HttpException::invalid('Unknown transaction type filter.');
        }
        $from = $r->q('from');
        $to = $r->q('to');
        foreach (['from' => $from, 'to' => $to] as $k => $v) {
            if ($v !== null && !Validator::isDate($v)) {
                throw HttpException::invalid("Enter a valid $k date (YYYY-MM-DD).");
            }
        }
        if ($from && $to && $from > $to) {
            throw HttpException::invalid('The From date must be on or before the To date.');
        }
        $perPage = max(5, min((int) $r->q('per_page', '25'), 100));
        $page = max(1, (int) $r->q('page', '1'));
        $result = TransactionModel::query([
            'type' => $type, 'item_id' => $r->q('item_id') ? (int) $r->q('item_id') : null, 'from' => $from, 'to' => $to,
        ], $perPage, ($page - 1) * $perPage);

        Response::json([
            'transactions' => $result['rows'], 'total' => $result['total'],
            'page' => $page, 'per_page' => $perPage, 'pages' => max(1, (int) ceil($result['total'] / $perPage)),
        ]);
    }

    /**
     * POST /api/transactions  Stock IN / OUT / spoilage. Calls stored procedure sp_record_stock_transaction.
     * Body: item_id, movement_type (IN|OUT), quantity, reason (usage|spoilage; OUT only), notes, supplier,
     *       new_expiry_date (IN only), transaction_date (optional, not in the future).
     */
    public static function store(Request $r, ?array $user): never
    {
        $d = (new Validator($r->body()))
            ->integer('item_id', 'Inventory item', 1, PHP_INT_MAX)
            ->enum('movement_type', 'Movement', ['IN', 'OUT'])
            ->number('quantity', 'Quantity', 0, 999999999.999, true, 3, true)
            ->enum('reason', 'Reason', ['usage', 'spoilage'], false)
            ->string('notes', 'Notes', 0, 500, false)
            ->string('supplier', 'Supplier / delivery notes', 0, 80, false)
            ->date('new_expiry_date', 'Expiry date', false)
            ->dateTime('transaction_date', 'Transaction date')
            ->validated();

        $isIn = $d['movement_type'] === 'IN';
        if (!$isIn && $d['new_expiry_date'] !== null) {
            throw HttpException::invalid('An expiry date can only be updated during stock in.', ['new_expiry_date' => 'Only for stock in.']);
        }
        if ($isIn && $d['reason'] === 'spoilage') {
            throw HttpException::invalid('Spoilage can only be recorded as stock out.', ['reason' => 'Invalid for stock in.']);
        }
        $reason = $isIn ? 'DELIVERY' : ($d['reason'] === 'spoilage' ? 'SPOILAGE' : 'USAGE');

        $txnId = TransactionModel::callRecord(
            (int) $d['item_id'], $d['movement_type'], $d['quantity'], $reason,
            $d['notes'], $d['supplier'], $d['new_expiry_date'], (int) $user['id'], $d['transaction_date']
        );

        Response::json([
            'transaction' => TransactionModel::find($txnId),
            'item'        => InventoryModel::find((int) $d['item_id']),   // updated quantity, shown immediately
        ], 201);
    }

    /**
     * POST /api/transactions/reconcile (owner). Calls stored procedure sp_reconcile_inventory_count.
     * Body: item_id, counted_quantity, notes
     */
    public static function reconcile(Request $r, ?array $user): never
    {
        $d = (new Validator($r->body()))
            ->integer('item_id', 'Inventory item', 1, PHP_INT_MAX)
            ->number('counted_quantity', 'Counted quantity', 0, 999999999.999)
            ->string('notes', 'Notes', 0, 400, false)
            ->validated();

        $before = InventoryModel::find((int) $d['item_id']);
        $reconId = TransactionModel::callReconcile((int) $d['item_id'], $d['counted_quantity'], $d['notes'], (int) $user['id']);
        $after = InventoryModel::find((int) $d['item_id']);

        Response::json([
            'reconciliation_id' => $reconId,
            'previous_quantity' => $before['quantity'] ?? null,
            'difference'        => $after && $before ? round($after['quantity'] - $before['quantity'], 3) : 0,
            'item'              => $after,
        ], 201);
    }
}
