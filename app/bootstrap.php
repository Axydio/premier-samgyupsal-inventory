<?php
declare(strict_types=1);

/**
 * Application bootstrap: constants, PSR-4 style autoloader (App\Foo\Bar -> app/foo/Bar.php),
 * optional .env loading for local development, and error-handling defaults.
 */

define('APP_ROOT', dirname(__DIR__));

spl_autoload_register(static function (string $class): void {
    if (strncmp($class, 'App\\', 4) !== 0) {
        return;
    }
    $parts = explode('\\', substr($class, 4));
    $file  = array_pop($parts);
    $dir   = strtolower(implode('/', $parts));
    $path  = APP_ROOT . '/app/' . ($dir !== '' ? $dir . '/' : '') . $file . '.php';
    if (is_file($path)) {
        require $path;
    }
});

\App\Config\Config::loadDotEnv(APP_ROOT . '/.env');

date_default_timezone_set(\App\Config\Config::timezone());

ini_set('display_errors', '0');        // never leak internals to the browser
ini_set('log_errors', '1');
error_reporting(E_ALL);
