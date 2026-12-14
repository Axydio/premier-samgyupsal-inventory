<?php
declare(strict_types=1);

/** Health check for Railway: verifies the app is running and PostgreSQL answers. No secrets are exposed. */
require dirname(__DIR__) . '/app/bootstrap.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

try {
    $pdo = App\Database\Database::pdo();
    $pdo->query('SELECT 1')->fetchColumn();
    $migrated = (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
    echo json_encode(['status' => 'ok', 'app' => 'up', 'database' => 'connected', 'migrations_applied' => $migrated]);
} catch (Throwable $e) {
    http_response_code(503);
    error_log('[premier] health check failed: ' . $e->getMessage());
    echo json_encode(['status' => 'error', 'app' => 'up', 'database' => 'unreachable']);
}
