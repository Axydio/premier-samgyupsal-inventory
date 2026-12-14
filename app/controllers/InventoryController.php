<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Models\InventoryModel;
use App\Services\HttpException;
use App\Services\Request;
use App\Services\Response;
use App\Services\Validator;

final class InventoryController
{
    /** GET /api/inventory?q=&category=&status=&sort=&dir= */
    public static function index(Request $r, ?array $user): never
    {
        $category = $r->q('category');
        $status = $r->q('status');
        if ($category !== null && !in_array($category, InventoryModel::CATEGORIES, true)) {
            throw HttpException::invalid('Unknown category filter.');
        }
        if ($status !== null && !in_array($status, InventoryModel::STATUSES, true)) {
            throw HttpException::invalid('Unknown status filter.');
        }
        $items = InventoryModel::list([
            'q' => $r->q('q'), 'category' => $category, 'status' => $status,
            'sort' => $r->q('sort', 'name'), 'dir' => $r->q('dir', 'asc'),
        ]);
        Response::json(['items' => $items, 'count' => count($items)]);
    }

    /** GET /api/inventory/{id} */
    public static function show(Request $r, ?array $user): never
    {
        $item = InventoryModel::find((int) $r->param('id'));
        if (!$item) {
            throw HttpException::notFound('That inventory item was not found.');
        }
        Response::json(['item' => $item]);
    }

    /** POST /api/inventory (owner) */
    public static function store(Request $r, ?array $user): never
    {
        $d = self::validate($r->body(), true);
        $id = InventoryModel::create($d, (int) $user['id']);
        Response::json(['item' => InventoryModel::find($id)], 201);
    }

    /** PUT /api/inventory/{id} (owner) */
    public static function update(Request $r, ?array $user): never
    {
        $id = (int) $r->param('id');
        $d = self::validate($r->body(), false);
        InventoryModel::update($id, $d, (int) $user['id']);
        Response::json(['item' => InventoryModel::find($id)]);
    }

    /** DELETE /api/inventory/{id} (owner): hard delete when there is no history, otherwise archive. */
    public static function destroy(Request $r, ?array $user): never
    {
        $mode = InventoryModel::remove((int) $r->param('id'), (int) $user['id']);
        Response::json(['result' => $mode]);
    }

    /** @param array<string,mixed> $body @return array<string,mixed> */
    private static function validate(array $body, bool $creating): array
    {
        $today = (new \DateTimeImmutable('today', new \DateTimeZone(\App\Config\Config::timezone())))->format('Y-m-d');
        return (new Validator($body))
            ->string('name', 'Item name', 1, 60)
            ->enum('category', 'Category', InventoryModel::CATEGORIES)
            ->string('unit', 'Unit', 1, 15)
            ->number('quantity', 'Quantity on hand', 0, 999999999.999)
            ->number('min_level', 'Minimum stock level', 0, 999999999.999)
            ->string('supplier', 'Supplier', 0, 80, false)
            ->date('expiry_date', 'Expiry date', false, $creating ? $today : null)
            ->validated();
    }
}
