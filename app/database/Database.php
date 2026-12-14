<?php
declare(strict_types=1);

namespace App\Database;

use App\Config\Config;
use PDO;
use RuntimeException;

/** Creates the PDO_PGSQL connection from Railway's DATABASE_URL (or PG* variables). */
final class Database
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $cfg = self::parseConfig();
        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s;sslmode=%s;connect_timeout=10;application_name=premier_samgyupsal',
            $cfg['host'], $cfg['port'], $cfg['dbname'], $cfg['sslmode']
        );

        $pdo = new PDO($dsn, $cfg['user'], $cfg['password'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);

        // Business timezone: drives CURRENT_DATE in the status view and report grouping.
        $pdo->exec("SET TIME ZONE '" . str_replace("'", '', Config::timezone()) . "'");

        return self::$pdo = $pdo;
    }

    /** @return array{host:string,port:int,dbname:string,user:string,password:string,sslmode:string} */
    public static function parseConfig(): array
    {
        $url = Config::get('DATABASE_URL');
        if ($url !== null) {
            $parts = parse_url($url);
            $scheme = strtolower($parts['scheme'] ?? '');
            if ($parts === false || !in_array($scheme, ['postgres', 'postgresql'], true) || empty($parts['host'])) {
                throw new RuntimeException('DATABASE_URL must be a valid postgresql:// connection string.');
            }
            parse_str($parts['query'] ?? '', $query);
            return [
                'host'     => $parts['host'],
                'port'     => (int) ($parts['port'] ?? 5432),
                'dbname'   => rawurldecode(ltrim($parts['path'] ?? '/postgres', '/')) ?: 'postgres',
                'user'     => rawurldecode($parts['user'] ?? ''),
                'password' => rawurldecode($parts['pass'] ?? ''),
                'sslmode'  => self::sslMode($query['sslmode'] ?? null),
            ];
        }

        $host = Config::get('PGHOST');
        if ($host === null) {
            throw new RuntimeException('DATABASE_URL is not set. Add it to the environment (see .env.example).');
        }
        return [
            'host'     => $host,
            'port'     => (int) Config::get('PGPORT', '5432'),
            'dbname'   => Config::get('PGDATABASE', 'postgres') ?? 'postgres',
            'user'     => Config::get('PGUSER', 'postgres') ?? 'postgres',
            'password' => Config::get('PGPASSWORD', '') ?? '',
            'sslmode'  => self::sslMode(null),
        ];
    }

    /** sslmode from the URL, else DATABASE_SSLMODE, else "prefer" (SSL when the server offers it). */
    private static function sslMode(?string $fromUrl): string
    {
        $mode = $fromUrl ?: Config::get('DATABASE_SSLMODE', 'prefer');
        $allowed = ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'];
        return in_array($mode, $allowed, true) ? $mode : 'prefer';
    }
}
