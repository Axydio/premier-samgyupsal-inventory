<?php
declare(strict_types=1);

namespace App\Services;

use PDOException;

/** Translates database errors into safe, user-friendly HTTP errors. Never leaks SQL or credentials. */
final class DbError
{
    public static function toHttp(PDOException $e): ?HttpException
    {
        $state = (string) ($e->errorInfo[0] ?? $e->getCode());
        $raw = (string) ($e->errorInfo[2] ?? $e->getMessage());
        $first = trim(explode("\n", $raw)[0]);
        $message = trim(preg_replace('/^ERROR:\s*/', '', $first) ?? $first);

        return match (true) {
            $state === 'PS422' => new HttpException(422, 'validation_failed', $message),
            $state === 'PS404' => HttpException::notFound($message),
            $state === 'PS409' => HttpException::conflict($message),
            $state === '23505' && str_contains($raw, 'ux_inventory_items_name_active')
                => HttpException::conflict('An inventory item with that name already exists.'),
            $state === '23505' && str_contains($raw, 'ux_users_username_lower')
                => HttpException::conflict('That username is already in use.'),
            $state === '23505' => HttpException::conflict('That record already exists.'),
            $state === '23514' => HttpException::invalid('One of the values is outside the allowed range.'),
            $state === '23503' => HttpException::conflict('That record is referenced by other data and cannot be changed this way.'),
            $state === '23502' => HttpException::invalid('A required value is missing.'),
            in_array($state, ['40001', '40P01'], true)
                => HttpException::conflict('Another change happened at the same time. Please try again.'),
            default => null,
        };
    }
}
