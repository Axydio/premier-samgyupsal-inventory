<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Models\ActivityModel;
use App\Models\DashboardModel;
use App\Models\InventoryModel;
use App\Models\SettingModel;
use App\Services\Request;
use App\Services\Response;

final class DashboardController
{
    /** GET /api/dashboard */
    public static function overview(Request $r, ?array $user): never
    {
        $days = SettingModel::expiryDays();
        Response::json([
            'counts'          => DashboardModel::counts($days),
            'movement'        => DashboardModel::movement(),
            'categories'      => DashboardModel::categories(),
            'recent_activity' => ActivityModel::recent(8, $user['role'] === 'owner'),
            'database'        => DashboardModel::dbStatus(),
            'expiry_warning_days' => $days,
        ]);
    }

    /** GET /api/alerts/summary - cheap counters for the sidebar badge. */
    public static function summary(Request $r, ?array $user): never
    {
        $c = DashboardModel::counts(SettingModel::expiryDays());
        Response::json(['low_stock' => $c['low_stock'], 'out_of_stock' => $c['out_of_stock'],
            'near_expiry' => $c['near_expiry'], 'expired' => $c['expired']]);
    }

    /** GET /api/alerts/low-stock */
    public static function lowStock(Request $r, ?array $user): never
    {
        Response::json(['items' => InventoryModel::lowStock()]);
    }

    /** GET /api/alerts/expiry */
    public static function expiry(Request $r, ?array $user): never
    {
        $days = SettingModel::expiryDays();
        Response::json(['warning_days' => $days, 'items' => InventoryModel::expiring($days)]);
    }

    /** GET /api/activity */
    public static function activity(Request $r, ?array $user): never
    {
        $limit = max(1, min((int) ($r->q('limit', '50')), 200));
        $owner = $user['role'] === 'owner';
        Response::json([
            'activity' => ActivityModel::recent($limit, $owner),
            'audit'    => $owner ? ActivityModel::audit($limit) : [],
        ]);
    }
}
