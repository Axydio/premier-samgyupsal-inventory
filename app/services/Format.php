<?php
declare(strict_types=1);

namespace App\Services;

/** Casts PostgreSQL NUMERIC/BIGINT strings to proper JSON types. */
final class Format
{
    /**
     * @param array<string,mixed> $row
     * @param list<string> $floats
     * @param list<string> $ints
     * @return array<string,mixed>
     */
    public static function row(array $row, array $floats = [], array $ints = []): array
    {
        foreach ($floats as $k) {
            if (array_key_exists($k, $row) && $row[$k] !== null) {
                $row[$k] = (float) $row[$k];
            }
        }
        foreach ($ints as $k) {
            if (array_key_exists($k, $row) && $row[$k] !== null) {
                $row[$k] = (int) $row[$k];
            }
        }
        return $row;
    }

    /** @param array<string,mixed> $row */
    public static function item(array $row): array
    {
        return self::row($row, ['quantity', 'min_level'], ['id', 'days_to_expiry']);
    }

    /** Escape LIKE wildcards in user-supplied search text. */
    public static function like(string $text): string
    {
        return '%' . addcslashes($text, '\\%_') . '%';
    }
}
