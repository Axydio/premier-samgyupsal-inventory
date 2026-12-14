<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Models\ActivityModel;
use App\Models\UserModel;
use App\Services\HttpException;
use App\Services\Request;
use App\Services\Response;
use App\Services\Validator;

final class UserController
{
    /** GET /api/users */
    public static function index(Request $r, ?array $user): never
    {
        Response::json(['users' => UserModel::all()]);
    }

    /** GET /api/users/{id} */
    public static function show(Request $r, ?array $user): never
    {
        Response::json(['user' => self::mustFind((int) $r->param('id'))]);
    }

    /** POST /api/users */
    public static function store(Request $r, ?array $user): never
    {
        $d = (new Validator($r->body()))
            ->string('name', 'Full name', 2, 80)
            ->string('username', 'Username', 3, 30)
            ->enum('role', 'Role', ['owner', 'staff'])
            ->secret('password', 'Password', 8, 72)
            ->validated();
        self::checkUsername($d['username']);
        $id = UserModel::create($d['name'], $d['username'], $d['password'], $d['role']);
        ActivityModel::log((int) $user['id'], 'USER_CREATED', 'user', $id, "User account created · {$d['username']} ({$d['role']})", [], $r->ip());
        Response::json(['user' => UserModel::find($id)], 201);
    }

    /** PUT /api/users/{id}  (optional new password resets it) */
    public static function update(Request $r, ?array $user): never
    {
        $id = (int) $r->param('id');
        $existing = self::mustFind($id);
        $body = $r->body();
        $d = (new Validator($body))
            ->string('name', 'Full name', 2, 80)
            ->string('username', 'Username', 3, 30)
            ->enum('role', 'Role', ['owner', 'staff'])
            ->bool('is_active', (bool) $existing['is_active'])
            ->secret('password', 'Password', 8, 72, false)
            ->validated();
        self::checkUsername($d['username']);
        self::guardOwnerRules($existing, $d['role'], (bool) $d['is_active'], (int) $user['id']);

        UserModel::update($id, $d);
        if ($d['password'] !== null) {
            UserModel::setPassword($id, $d['password']);
        }
        ActivityModel::log((int) $user['id'], 'USER_UPDATED', 'user', $id, "User account updated · {$d['username']}", [], $r->ip());
        Response::json(['user' => UserModel::find($id)]);
    }

    /** DELETE /api/users/{id}: deactivates the account. History (transactions, logs) is preserved. */
    public static function destroy(Request $r, ?array $user): never
    {
        $id = (int) $r->param('id');
        $existing = self::mustFind($id);
        self::guardOwnerRules($existing, $existing['role'], false, (int) $user['id']);
        UserModel::update($id, ['name' => $existing['name'], 'username' => $existing['username'], 'role' => $existing['role'], 'is_active' => false]);
        ActivityModel::log((int) $user['id'], 'USER_DEACTIVATED', 'user', $id, "User account deactivated · {$existing['username']}", [], $r->ip());
        Response::json(['result' => 'deactivated']);
    }

    /** @return array<string,mixed> */
    private static function mustFind(int $id): array
    {
        return UserModel::find($id) ?? throw HttpException::notFound('That user account was not found.');
    }

    private static function checkUsername(string $username): void
    {
        if (!preg_match('/^[A-Za-z0-9._-]{3,30}$/', $username)) {
            throw HttpException::invalid('Username may only contain letters, numbers, dots, dashes and underscores.', ['username' => 'Letters, numbers, . _ - only.']);
        }
    }

    /** Self-protection and last-owner protection (enforced on the server, not just hidden in the UI). */
    private static function guardOwnerRules(array $existing, string $newRole, bool $newActive, int $actorId): void
    {
        if ((int) $existing['id'] === $actorId) {
            if (!$newActive) {
                throw HttpException::conflict('You cannot deactivate or delete your own account.');
            }
            if ($newRole !== 'owner') {
                throw HttpException::conflict('You cannot remove your own Owner role.');
            }
        }
        $losingOwner = $existing['role'] === 'owner' && $existing['is_active'] && ($newRole !== 'owner' || !$newActive);
        if ($losingOwner && UserModel::activeOwnerCount() <= 1) {
            throw HttpException::conflict('There must always be at least one active Owner account.');
        }
    }
}
