<?php
declare(strict_types=1);

/**
 * Load sample inventory (only when there are no inventory items yet).
 *   SEED_SAMPLE_DATA=true php scripts/migrate.php      or      php scripts/seed.php
 * Every starting quantity and usage record goes through sp_record_stock_transaction,
 * so the ledger, activity feed and audit trail are populated exactly like real use.
 */

if (!defined('APP_ROOT')) {
    require dirname(__DIR__) . '/app/bootstrap.php';
}

use App\Database\Database;
use App\Models\InventoryModel;
use App\Models\TransactionModel;

$pdo = Database::pdo();
if ((int) $pdo->query('SELECT COUNT(*) FROM inventory_items')->fetchColumn() > 0) {
    fwrite(STDOUT, "Sample data skipped: inventory already has items.\n");
    return;
}
$ownerId = (int) $pdo->query("SELECT id FROM users WHERE role = 'owner' AND is_active ORDER BY id LIMIT 1")->fetchColumn();
if (!$ownerId) {
    fwrite(STDOUT, "Sample data skipped: create the owner account first.\n");
    return;
}

$items = require APP_ROOT . '/database/seeders/sample_inventory.php';
foreach ($items as $it) {
    try {
        // Create without expiry (opening stock goes through the procedure), then set the real expiry date.
        $id = InventoryModel::create([
            'name' => $it['name'], 'category' => $it['category'], 'unit' => $it['unit'],
            'quantity' => number_format($it['quantity'] + array_sum(array_column($it['usage'], 1)), 3, '.', ''),
            'min_level' => number_format($it['min_level'], 3, '.', ''), 'supplier' => $it['supplier'], 'expiry_date' => null,
        ], $ownerId);
        foreach ($it['usage'] as [$daysAgo, $qty]) {
            $when = (new DateTimeImmutable("-$daysAgo days -2 hours"))->format('Y-m-d H:i:sP');
            TransactionModel::callRecord($id, 'OUT', number_format($qty, 3, '.', ''), 'USAGE', 'Kitchen usage', null, null, $ownerId, $when);
        }
        if ($it['expiry'] !== null) {
            $pdo->beginTransaction();
            InventoryModel::setActor($ownerId);
            $pdo->prepare('UPDATE inventory_items SET expiry_date = CURRENT_DATE + CAST(? AS int) WHERE id = ?')->execute([$it['expiry'], $id]);
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, "Seeding {$it['name']} failed: " . $e->getMessage() . "\n");
        exit(1);
    }
}
fwrite(STDOUT, 'Loaded ' . count($items) . " sample inventory items.\n");
