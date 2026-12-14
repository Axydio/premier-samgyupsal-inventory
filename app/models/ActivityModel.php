<?php
declare(strict_types=1);

namespace App\Models;

use App\Database\Database;

final class ActivityModel
{
    /** Actions staff members may see in the activity feed (no logins/user/settings events). */
    public const STAFF_ACTIONS = ['STOCK_IN', 'STOCK_OUT', 'SPOILAGE', 'ADJUSTMENT', 'RECONCILIATION',
        'ITEM_CREATED', 'ITEM_UPDATED', 'ITEM_ARCHIVED', 'ITEM_DELETED'];

    /** @param array<string,mixed> $meta */
    public static function log(?int $userId, string $action, ?string $entityType, ?int $entityId, string $description, array $meta = [], ?string $ip = null): void
    {
        $stmt = Database::pdo()->prepare(
            'INSERT INTO activity_logs (user_id, action, entity_type, entity_id, description, metadata, ip_address)
             VALUES (?, ?, ?, ?, ?, CAST(? AS jsonb), ?)'
        );
        $stmt->execute([$userId, $action, $entityType, $entityId, mb_substr($description, 0, 300),
            json_encode($meta ?: new \stdClass(), JSON_UNESCAPED_UNICODE), $ip]);
    }

    /** @return list<array<string,mixed>> */
    public static function recent(int $limit, bool $ownerView): array
    {
        $sql = 'SELECT a.id, a.action, a.description, a.created_at, COALESCE(u.name, \'System\') AS user_name,
                       a.metadata->>\'movement_type\' AS movement_type
                FROM activity_logs a LEFT JOIN users u ON u.id = a.user_id';
        $params = [];
        if (!$ownerView) {
            $in = implode(',', array_fill(0, count(self::STAFF_ACTIONS), '?'));
            $sql .= " WHERE a.action IN ($in)";
            $params = self::STAFF_ACTIONS;
        }
        $sql .= ' ORDER BY a.created_at DESC, a.id DESC LIMIT ' . max(1, min($limit, 200));
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /** Inventory audit trail written by trigger trg_inventory_items_audit. @return list<array<string,mixed>> */
    public static function audit(int $limit): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT l.id, l.item_id, l.operation, l.changed_at, COALESCE(u.name, 'System') AS user_name,
                    COALESCE(l.new_data->>'name', l.old_data->>'name') AS item_name,
                    l.old_data, l.new_data
             FROM inventory_audit_logs l LEFT JOIN users u ON u.id = l.changed_by
             ORDER BY l.changed_at DESC, l.id DESC LIMIT " . max(1, min($limit, 200))
        );
        $stmt->execute();
        $rows = [];
        foreach ($stmt->fetchAll() as $r) {
            $old = json_decode((string) $r['old_data'], true) ?: [];
            $new = json_decode((string) $r['new_data'], true) ?: [];
            $changed = [];
            if ($r['operation'] === 'UPDATE') {
                foreach ($new as $k => $v) {
                    if ($k !== 'updated_at' && ($old[$k] ?? null) != $v) {
                        $changed[] = ['field' => $k, 'old' => $old[$k] ?? null, 'new' => $v];
                    }
                }
            }
            $rows[] = ['id' => (int) $r['id'], 'item_id' => (int) $r['item_id'], 'operation' => $r['operation'],
                'item_name' => $r['item_name'], 'user_name' => $r['user_name'], 'changed_at' => $r['changed_at'],
                'changes' => $changed];
        }
        return $rows;
    }

    /** Failed sign-ins in the last 15 minutes, by username and by IP. @return array{user:int,ip:int} */
    public static function recentFailedLogins(string $username, string $ip): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT
                COUNT(*) FILTER (WHERE lower(metadata->>'username') = lower(?)) AS by_user,
                COUNT(*) FILTER (WHERE ip_address = ?) AS by_ip
             FROM activity_logs
             WHERE action = 'LOGIN_FAILED' AND created_at > now() - interval '15 minutes'"
        );
        $stmt->execute([$username, $ip]);
        $r = $stmt->fetch();
        return ['user' => (int) $r['by_user'], 'ip' => (int) $r['by_ip']];
    }
}
