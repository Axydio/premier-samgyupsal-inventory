<?php
declare(strict_types=1);

/**
 * API front controller. Every /api/* request lands here.
 * Pipeline: security headers -> route match -> session -> CSRF (non-GET) -> role check -> controller.
 */

require dirname(__DIR__, 2) . '/app/bootstrap.php';

use App\Middleware\Auth;
use App\Services\DbError;
use App\Services\HttpException;
use App\Services\Request;
use App\Services\Response;

Response::securityHeaders();

try {
    $router = require APP_ROOT . '/app/routes.php';

    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $path = preg_replace('#^/api#', '', rawurldecode($path)) ?: '/';

    $pathExists = false;
    $route = $router->match($method === 'HEAD' ? 'GET' : $method, $path, $pathExists);
    if ($route === null) {
        if ($pathExists) {
            throw new HttpException(405, 'method_not_allowed', 'That method is not allowed for this endpoint.');
        }
        throw HttpException::notFound('Unknown API endpoint.');
    }

    $request = new Request($route['params']);
    Auth::start($request);

    if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        Auth::verifyCsrf($request);       // all state-changing requests need the CSRF token
    }

    $user = match ($route['access']) {
        'owner'  => Auth::requireOwner(),
        'auth'   => Auth::requireUser(),
        default  => Auth::user(),
    };

    [$class, $action] = $route['handler'];
    $class::$action($request, $user);
    Response::error(500, 'no_response', 'The server did not produce a response.');
} catch (HttpException $e) {
    Response::error($e->status, $e->errorCode, $e->getMessage(), $e->fields);
} catch (PDOException $e) {
    $mapped = DbError::toHttp($e);
    if ($mapped !== null) {
        Response::error($mapped->status, $mapped->errorCode, $mapped->getMessage(), $mapped->fields);
    }
    error_log('[premier] database error: ' . $e->getMessage());
    Response::error(500, 'server_error', 'Something went wrong on the server. Please try again.');
} catch (Throwable $e) {
    error_log('[premier] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    Response::error(500, 'server_error', 'Something went wrong on the server. Please try again.');
}
