<?php
declare(strict_types=1);

namespace App\Config;

/** Reads configuration from real environment variables (Railway) or a local .env file. */
final class Config
{
    /** @var array<string,string> */
    private static array $dotenv = [];

    public static function loadDotEnv(string $file): void
    {
        if (!is_file($file) || !is_readable($file)) {
            return;
        }
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $value = trim($value);
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && substr($value, -1) === $value[0]) {
                $value = substr($value, 1, -1);
            }
            self::$dotenv[trim($key)] = $value;
        }
    }

    public static function get(string $name, ?string $default = null): ?string
    {
        $value = getenv($name);
        if ($value !== false && $value !== '') {
            return $value;
        }
        if (isset(self::$dotenv[$name]) && self::$dotenv[$name] !== '') {
            return self::$dotenv[$name];
        }
        return $default;
    }

    public static function env(): string
    {
        return strtolower(self::get('APP_ENV', 'production') ?? 'production');
    }

    public static function isProduction(): bool
    {
        return self::env() === 'production';
    }

    /** Business timezone used for "today", expiry maths and charts. */
    public static function timezone(): string
    {
        $tz = self::get('APP_TIMEZONE', 'Asia/Manila') ?? 'Asia/Manila';
        return in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : 'Asia/Manila';
    }
}
