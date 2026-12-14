<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Config\Config;
use App\Database\Database;
use App\Services\DbSessionHandler;
use App\Services\HttpException;
use App\Services\Request;

/**
 * Session handling, CSRF protection and role authorization.
 * The user record is re-read from the database on every request, so deactivating a
 * user or changing a role takes effect immediately.
 */
final class Auth
{
    public const IDLE_TIMEOUT = 28800;      // 8 hours of inactivity
    public const ABSOLUTE_TIMEOUT = 43200;  // 12 hours since login

    private static bool $started = false;
    /** @var array<string,mixed>|null|false */
    private static array|null|false $user = false;

    public static function start(?Request $request = null): void
    {
        if (self::$started) {
            return;
        }
        $request ??= new Request();
        $secure = Config::isProduction() || $request->isHttps();

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
        session_name('PSSESSID');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_set_save_handler(new DbSessionHandler(self::ABSOLUTE_TIMEOUT), true);
        session_start();
        self::$started = true;

        // Expire idle / over-long sessions.
        if (isset($_SESSION['user_id'])) {
            $now = time();
            if ($now - (int) ($_SESSION['last_seen'] ?? 0) > self::IDLE_TIMEOUT
                || $now - (int) ($_SESSION['logged_in_at'] ?? 0) > self::ABSOLUTE_TIMEOUT) {
                self::destroy();
                session_start();
            } else {
                $_SESSION['last_seen'] = $now;
            }
        }
    }

    /** Current signed-in user (fresh from the database) or null. @return array<string,mixed>|null */
    public static function user(): ?array
    {
        if (self::$user !== false) {
            return self::$user;
        }
        self::start();
        $id = $_SESSION['user_id'] ?? null;
        if (!$id) {
            return self::$user = null;
        }
        $stmt = Database::pdo()->prepare('SELECT id, name, username, role, is_active FROM users WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row || !$row['is_active']) {
            self::destroy();
            return self::$user = null;
        }
        return self::$user = $row;
    }

    public static function login(array $user): void
    {
        self::start();
        session_regenerate_id(true);               // prevent session fixation
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['logged_in_at'] = time();
        $_SESSION['last_seen'] = time();
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        self::$user = $user;
    }

    public static function destroy(): void
    {
        self::start();
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $p = session_get_cookie_params();
        setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax']);
        self::$started = false;
        self::$user = null;
    }

    public static function csrfToken(): string
    {
        self::start();
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        return (string) $_SESSION['csrf'];
    }

    /** Throws unless the X-CSRF-Token header matches the session token. */
    public static function verifyCsrf(Request $request): void
    {
        self::start();
        $sent = $request->header('X-CSRF-Token') ?? '';
        $expected = (string) ($_SESSION['csrf'] ?? '');
        if ($expected === '' || $sent === '' || !hash_equals($expected, $sent)) {
            throw new HttpException(419, 'csrf_mismatch', 'Your session expired. Refresh the page and try again.');
        }
    }

    /** @return array<string,mixed> */
    public static function requireUser(): array
    {
        $user = self::user();
        if (!$user) {
            throw HttpException::unauthorized();
        }
        return $user;
    }

    /** @return array<string,mixed> */
    public static function requireOwner(): array
    {
        $user = self::requireUser();
        if ($user['role'] !== 'owner') {
            throw HttpException::forbidden('This action is available to the owner only.');
        }
        return $user;
    }
}
