<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\Auth;
use App\Models\ActivityModel;
use App\Models\UserModel;
use App\Services\HttpException;
use App\Services\Request;
use App\Services\Response;
use App\Services\Validator;

final class AuthController
{
    private const DUMMY_HASH = '$2y$10$CssKI1zJNMaWg/p22yxBqOpW/WYAaZC/F9zzNq5Lo/FNJEzJGoXJ2';

    /** GET /api/auth/csrf - starts the session and returns the CSRF token (also tells if signed in). */
    public static function csrf(Request $r, ?array $user): never
    {
        $user = Auth::user();
        Response::json(['csrf_token' => Auth::csrfToken(), 'user' => $user ? self::publicUser($user) : null]);
    }

    /** POST /api/auth/login */
    public static function login(Request $r, ?array $user): never
    {
        $d = (new Validator($r->body()))
            ->enum('role', 'Role', ['owner', 'staff'])
            ->string('username', 'Username', 1, 60)
            ->secret('password', 'Password', 1, 200)
            ->validated();

        $ip = $r->ip();
        $failed = ActivityModel::recentFailedLogins($d['username'], $ip);
        if ($failed['user'] >= 8 || $failed['ip'] >= 30) {
            throw new HttpException(429, 'too_many_attempts', 'Too many failed sign-in attempts. Please wait 15 minutes and try again.');
        }

        $account = UserModel::findForLogin($d['username']);
        $hash = $account['password_hash'] ?? self::DUMMY_HASH;    // constant-time-ish: always verify something
        $valid = password_verify($d['password'], $hash) && $account !== null && $account['is_active'];

        if (!$valid) {
            ActivityModel::log($account ? (int) $account['id'] : null, 'LOGIN_FAILED', 'user', $account ? (int) $account['id'] : null,
                'Failed sign-in for "' . mb_substr($d['username'], 0, 40) . '"', ['username' => $d['username']], $ip);
            throw new HttpException(401, 'invalid_credentials', 'That username and password do not match. Please try again.');
        }
        if ($account['role'] !== $d['role']) {
            throw new HttpException(403, 'role_mismatch', 'That account does not have the selected role. Choose the correct role and try again.');
        }

        $newHash = password_needs_rehash($account['password_hash'], PASSWORD_DEFAULT) ? password_hash($d['password'], PASSWORD_DEFAULT) : null;
        Auth::login($account);
        UserModel::touchLogin((int) $account['id'], $newHash);
        ActivityModel::log((int) $account['id'], 'LOGIN', 'user', (int) $account['id'], $account['name'] . ' signed in', [], $ip);

        Response::json(['csrf_token' => Auth::csrfToken(), 'user' => self::publicUser($account)]);
    }

    /** POST /api/auth/logout */
    public static function logout(Request $r, ?array $user): never
    {
        if ($user) {
            ActivityModel::log((int) $user['id'], 'LOGOUT', 'user', (int) $user['id'], $user['name'] . ' signed out', [], $r->ip());
        }
        Auth::destroy();
        Response::json(['signed_out' => true]);
    }

    /** GET /api/auth/me */
    public static function me(Request $r, ?array $user): never
    {
        Response::json(['user' => self::publicUser($user)]);
    }

    /** PATCH /api/auth/account - change own display name and/or password. */
    public static function account(Request $r, ?array $user): never
    {
        $body = $r->body();
        $v = (new Validator($body))->string('name', 'Name', 2, 80, false);
        $clean = $v->validated();
        $changed = [];

        if (!empty($body['new_password']) || !empty($body['current_password'])) {
            $p = (new Validator($body))
                ->secret('current_password', 'Current password', 1, 200)
                ->secret('new_password', 'New password', 8, 72)
                ->validated();
            $hash = UserModel::passwordHash((int) $user['id']);
            if (!$hash || !password_verify($p['current_password'], $hash)) {
                throw HttpException::invalid('Your current password is not correct.', ['current_password' => 'Your current password is not correct.']);
            }
            UserModel::setPassword((int) $user['id'], $p['new_password']);
            $changed[] = 'password';
        }
        if ($clean['name'] !== null && $clean['name'] !== $user['name']) {
            UserModel::setName((int) $user['id'], $clean['name']);
            $changed[] = 'name';
        }
        if (!$changed) {
            throw HttpException::invalid('Nothing to update.');
        }
        ActivityModel::log((int) $user['id'], 'ACCOUNT_UPDATED', 'user', (int) $user['id'], $user['name'] . ' updated their ' . implode(' and ', $changed), [], $r->ip());
        $fresh = UserModel::find((int) $user['id']);
        Response::json(['user' => self::publicUser($fresh)]);
    }

    /** @param array<string,mixed> $u @return array<string,mixed> */
    public static function publicUser(array $u): array
    {
        return ['id' => (int) $u['id'], 'name' => $u['name'], 'username' => $u['username'], 'role' => $u['role']];
    }
}
