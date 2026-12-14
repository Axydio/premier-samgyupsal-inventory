<?php
declare(strict_types=1);

namespace App\Models;

use App\Database\Database;
use App\Services\Format;

final class UserModel
{
    private const PUBLIC = 'id, name, username, role, is_active, last_login_at, created_at';

    /** @return list<array<string,mixed>> */
    public static function all(): array
    {
        $rows = Database::pdo()->query('SELECT ' . self::PUBLIC . ' FROM users ORDER BY is_active DESC, role, lower(name)')->fetchAll();
        return array_map(static fn ($r) => Format::row($r, [], ['id']), $rows);
    }

    /** @return array<string,mixed>|null  (never includes the password hash) */
    public static function find(int $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT ' . self::PUBLIC . ' FROM users WHERE id = ?');
        $stmt->execute([$id]);
        $r = $stmt->fetch();
        return $r ? Format::row($r, [], ['id']) : null;
    }

    /** Includes password_hash: for authentication only, never returned by the API. @return array<string,mixed>|null */
    public static function findForLogin(string $username): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT id, name, username, role, is_active, password_hash FROM users WHERE lower(username) = lower(?)');
        $stmt->execute([$username]);
        return $stmt->fetch() ?: null;
    }

    public static function passwordHash(int $id): ?string
    {
        $stmt = Database::pdo()->prepare('SELECT password_hash FROM users WHERE id = ?');
        $stmt->execute([$id]);
        $h = $stmt->fetchColumn();
        return $h === false ? null : (string) $h;
    }

    public static function create(string $name, string $username, string $password, string $role): int
    {
        $stmt = Database::pdo()->prepare('INSERT INTO users (name, username, password_hash, role) VALUES (?, ?, ?, ?) RETURNING id');
        $stmt->execute([$name, $username, password_hash($password, PASSWORD_DEFAULT), $role]);
        return (int) $stmt->fetchColumn();
    }

    /** @param array<string,mixed> $d name, username, role, is_active */
    public static function update(int $id, array $d): void
    {
        $stmt = Database::pdo()->prepare(
            'UPDATE users SET name = ?, username = ?, role = ?, is_active = ?, updated_at = now() WHERE id = ?'
        );
        $stmt->bindValue(1, $d['name']);
        $stmt->bindValue(2, $d['username']);
        $stmt->bindValue(3, $d['role']);
        $stmt->bindValue(4, $d['is_active'], \PDO::PARAM_BOOL);
        $stmt->bindValue(5, $id, \PDO::PARAM_INT);
        $stmt->execute();
    }

    public static function setPassword(int $id, string $password): void
    {
        Database::pdo()->prepare('UPDATE users SET password_hash = ?, updated_at = now() WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
    }

    public static function setName(int $id, string $name): void
    {
        Database::pdo()->prepare('UPDATE users SET name = ?, updated_at = now() WHERE id = ?')->execute([$name, $id]);
    }

    public static function touchLogin(int $id, ?string $newHash = null): void
    {
        if ($newHash !== null) {
            Database::pdo()->prepare('UPDATE users SET last_login_at = now(), password_hash = ? WHERE id = ?')->execute([$newHash, $id]);
        } else {
            Database::pdo()->prepare('UPDATE users SET last_login_at = now() WHERE id = ?')->execute([$id]);
        }
    }

    public static function activeOwnerCount(): int
    {
        return (int) Database::pdo()->query("SELECT COUNT(*) FROM users WHERE role = 'owner' AND is_active")->fetchColumn();
    }

    public static function count(): int
    {
        return (int) Database::pdo()->query('SELECT COUNT(*) FROM users')->fetchColumn();
    }
}
