<?php
declare(strict_types=1);

use App\Controllers\AuthController;
use App\Controllers\DashboardController;
use App\Controllers\InventoryController;
use App\Controllers\ReportController;
use App\Controllers\SettingController;
use App\Controllers\TransactionController;
use App\Controllers\UserController;
use App\Services\Router;

/**
 * API route table. Access levels:
 *   public - no sign-in needed        auth  - any signed-in user (Owner or Staff)
 *   owner  - Owner only (enforced here on the server, never only in the UI)
 */
$router = new Router();

// Authentication
$router->add('GET',    '/auth/csrf',      [AuthController::class, 'csrf'],    'public');
$router->add('POST',   '/auth/login',     [AuthController::class, 'login'],   'public');
$router->add('POST',   '/auth/logout',    [AuthController::class, 'logout'],  'public');
$router->add('GET',    '/auth/me',        [AuthController::class, 'me'],      'auth');
$router->add('PATCH',  '/auth/account',   [AuthController::class, 'account'], 'auth');

// Dashboard, alerts, activity
$router->add('GET',    '/dashboard',         [DashboardController::class, 'overview'], 'auth');
$router->add('GET',    '/alerts/summary',    [DashboardController::class, 'summary'],  'auth');
$router->add('GET',    '/alerts/low-stock',  [DashboardController::class, 'lowStock'], 'auth');
$router->add('GET',    '/alerts/expiry',     [DashboardController::class, 'expiry'],   'auth');
$router->add('GET',    '/activity',          [DashboardController::class, 'activity'], 'auth');

// Inventory CRUD (read: everyone, write: owner)
$router->add('GET',    '/inventory',         [InventoryController::class, 'index'],   'auth');
$router->add('POST',   '/inventory',         [InventoryController::class, 'store'],   'owner');
$router->add('GET',    '/inventory/{id}',    [InventoryController::class, 'show'],    'auth');
$router->add('PUT',    '/inventory/{id}',    [InventoryController::class, 'update'],  'owner');
$router->add('PATCH',  '/inventory/{id}',    [InventoryController::class, 'update'],  'owner');
$router->add('DELETE', '/inventory/{id}',    [InventoryController::class, 'destroy'], 'owner');

// Stock transactions (staff may record; only the owner may reconcile counts)
$router->add('GET',    '/transactions',            [TransactionController::class, 'index'],     'auth');
$router->add('POST',   '/transactions',            [TransactionController::class, 'store'],     'auth');
$router->add('POST',   '/transactions/reconcile',  [TransactionController::class, 'reconcile'], 'owner');

// Reports (owner)
$router->add('GET',    '/reports/{type}',    [ReportController::class, 'show'], 'owner');

// User accounts (owner)
$router->add('GET',    '/users',             [UserController::class, 'index'],   'owner');
$router->add('POST',   '/users',             [UserController::class, 'store'],   'owner');
$router->add('GET',    '/users/{id}',        [UserController::class, 'show'],    'owner');
$router->add('PUT',    '/users/{id}',        [UserController::class, 'update'],  'owner');
$router->add('PATCH',  '/users/{id}',        [UserController::class, 'update'],  'owner');
$router->add('DELETE', '/users/{id}',        [UserController::class, 'destroy'], 'owner');

// Settings (owner)
$router->add('GET',    '/settings',            [SettingController::class, 'show'],     'owner');
$router->add('PUT',    '/settings',            [SettingController::class, 'update'],   'owner');
$router->add('GET',    '/settings/db-status',  [SettingController::class, 'dbStatus'], 'owner');

return $router;
