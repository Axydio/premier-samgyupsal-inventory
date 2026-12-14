<?php
declare(strict_types=1);

namespace App\Models;

use App\Database\Database;

final class SettingModel
{
    /** @return array<string,string> */
    public static function all(): array
    {
        $out = [];
        foreach (Database::pdo()->query('SELECT key, value FROM app_settings ORDER BY key')->fetchAll() as $r) {
            $out[$r['key']] = $r['value'];
        }
        return $out;
    }

    public static function expiryDays(): int
    {
        $v = Database::pdo()->query("SELECT value FROM app_settings WHERE key = 'expiry_warning_days'")->fetchColumn();
        return $v === false ? 7 : (int) $v;
    }

    public static function set(string $key, string $value, int $userId): void
    {
        $stmt = Database::pdo()->prepare(
            'INSERT INTO app_settings (key, value, updated_by, updated_at) VALUES (?, ?, ?, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_by = EXCLUDED.updated_by, updated_at = now()'
        );
        $stmt->execute([$key, $value, $userId]);
    }
}
