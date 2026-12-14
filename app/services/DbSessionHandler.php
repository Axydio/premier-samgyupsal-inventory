<?php
declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use SessionHandlerInterface;

/** Stores PHP sessions in PostgreSQL so logins survive restarts/redeploys of the container. */
final class DbSessionHandler implements SessionHandlerInterface
{
    public function __construct(private int $lifetime)
    {
    }

    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }

    public function read(string $id): string|false
    {
        $stmt = Database::pdo()->prepare(
            "SELECT data FROM php_sessions WHERE id = ? AND last_activity > now() - (? * interval '1 second')"
        );
        $stmt->execute([$id, $this->lifetime]);
        $data = $stmt->fetchColumn();
        if ($data === false) {
            return '';
        }
        $decoded = base64_decode((string) $data, true);
        return $decoded === false ? '' : $decoded;
    }

    public function write(string $id, string $data): bool
    {
        $stmt = Database::pdo()->prepare(
            'INSERT INTO php_sessions (id, data, last_activity) VALUES (?, ?, now())
             ON CONFLICT (id) DO UPDATE SET data = EXCLUDED.data, last_activity = now()'
        );
        return $stmt->execute([$id, base64_encode($data)]);
    }

    public function destroy(string $id): bool
    {
        return Database::pdo()->prepare('DELETE FROM php_sessions WHERE id = ?')->execute([$id]);
    }

    public function gc(int $max_lifetime): int|false
    {
        $stmt = Database::pdo()->prepare("DELETE FROM php_sessions WHERE last_activity < now() - (? * interval '1 second')");
        $stmt->execute([$this->lifetime]);
        return $stmt->rowCount();
    }
}
