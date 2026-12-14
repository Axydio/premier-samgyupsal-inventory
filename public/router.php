<?php
declare(strict_types=1);

/** Router for PHP's built-in server (local development only): php -S localhost:8080 -t public public/router.php */
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if (str_starts_with($path, '/api/') || $path === '/api') {
    require __DIR__ . '/api/index.php';
    return true;
}
if ($path === '/health') {
    require __DIR__ . '/health.php';
    return true;
}
if ($path === '/dashboard') {
    require __DIR__ . '/dashboard.php';
    return true;
}
return false;   // serve static files and index.php as usual
