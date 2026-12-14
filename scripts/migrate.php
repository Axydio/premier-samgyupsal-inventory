<?php
declare(strict_types=1);

/**
 * Run database migrations and create the initial owner account.
 *
 *   php scripts/migrate.php            # migrate + create initial owner if none exists
 *
 * Run automatically on every container start (docker/entrypoint.sh). Safe to run repeatedly.
 * Reads INITIAL_OWNER_NAME / INITIAL_OWNER_USERNAME / INITIAL_OWNER_PASSWORD from the environment.
 * Optional: SEED_SAMPLE_DATA=true loads demo inventory once, only when the inventory is empty.
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Config\Config;
use App\Database\Database;
use App\Database\Migrator;
use App\Models\UserModel;

function out(string $m): void { fwrite(STDOUT, $m . PHP_EOL); }

// ---- wait for the database (Railway may start the app before Postgres accepts connections)
$pdo = null;
for ($attempt = 1; $attempt <= 30; $attempt++) {
    try {
        $pdo = Database::pdo();
        break;
    } catch (Throwable $e) {
        if ($e instanceof RuntimeException) {          // configuration problem: retrying will not help
            fwrite(STDERR, 'Configuration error: ' . $e->getMessage() . PHP_EOL);
            exit(1);
        }
        out("Waiting for PostgreSQL (attempt $attempt/30)...");
        sleep(2);
    }
}
if ($pdo === null) {
    fwrite(STDERR, "Could not connect to PostgreSQL. Check DATABASE_URL.\n");
    exit(1);
}

out('Running migrations');
try {
    (new Migrator($pdo, dirname(__DIR__) . '/database/migrations'))->run('out');
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}

// ---- initial owner (only when no owner exists yet; never overwrites anything)
$hasOwner = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'owner'")->fetchColumn() > 0;
if (!$hasOwner) {
    $name = Config::get('INITIAL_OWNER_NAME');
    $username = Config::get('INITIAL_OWNER_USERNAME');
    $password = Config::get('INITIAL_OWNER_PASSWORD');

    if (!$name || !$username || !$password) {
        out('WARNING: No owner account exists and INITIAL_OWNER_NAME / INITIAL_OWNER_USERNAME / INITIAL_OWNER_PASSWORD are not all set.');
        out('         Nobody can sign in until you set them and redeploy.');
    } elseif (!preg_match('/^[A-Za-z0-9._-]{3,30}$/', $username)) {
        fwrite(STDERR, "INITIAL_OWNER_USERNAME must be 3-30 characters: letters, numbers, dot, dash, underscore.\n");
        exit(1);
    } elseif (strlen($password) < 10 || strlen($password) > 72) {
        fwrite(STDERR, "INITIAL_OWNER_PASSWORD must be between 10 and 72 characters.\n");
        exit(1);
    } else {
        $id = UserModel::create($name, $username, $password, 'owner');
        out("Created initial owner account '$username' (id $id). You can now remove INITIAL_OWNER_PASSWORD from the environment.");
    }
} else {
    out('Owner account already exists - initial owner step skipped.');
}

// ---- optional demo data
if (strtolower((string) Config::get('SEED_SAMPLE_DATA', 'false')) === 'true') {
    require __DIR__ . '/seed.php';
}

out('Database is ready.');
