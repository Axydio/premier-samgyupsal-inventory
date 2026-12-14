<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Models\ActivityModel;
use App\Models\DashboardModel;
use App\Models\SettingModel;
use App\Services\Request;
use App\Services\Response;
use App\Services\Validator;

final class SettingController
{
    /** GET /api/settings (owner) */
    public static function show(Request $r, ?array $user): never
    {
        Response::json(self::payload());
    }

    /** PUT /api/settings (owner) */
    public static function update(Request $r, ?array $user): never
    {
        $d = (new Validator($r->body()))
            ->integer('expiry_warning_days', 'Expiry warning window', 1, 365)
            ->bool('block_expired_restock', true)
            ->validated();
        SettingModel::set('expiry_warning_days', (string) $d['expiry_warning_days'], (int) $user['id']);
        SettingModel::set('block_expired_restock', $d['block_expired_restock'] ? 'true' : 'false', (int) $user['id']);
        ActivityModel::log((int) $user['id'], 'SETTINGS_UPDATED', 'settings', null,
            "Settings updated · expiry warning {$d['expiry_warning_days']} days", [], $r->ip());
        Response::json(self::payload());
    }

    /** GET /api/settings/db-status (owner) */
    public static function dbStatus(Request $r, ?array $user): never
    {
        Response::json(DashboardModel::dbDetails());
    }

    /** @return array<string,mixed> */
    private static function payload(): array
    {
        $s = SettingModel::all();
        return [
            'expiry_warning_days'   => (int) ($s['expiry_warning_days'] ?? 7),
            'block_expired_restock' => ($s['block_expired_restock'] ?? 'true') === 'true',
        ];
    }
}
