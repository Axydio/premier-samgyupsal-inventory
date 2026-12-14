<?php
declare(strict_types=1);

namespace App\Database;

use PDO;
use RuntimeException;

/**
 * Versioned, re-runnable migrations. Each file in database/migrations is applied once, in name order,
 * inside its own transaction, and recorded in schema_migrations. Nothing here ever drops data.
 */
final class Migrator
{
    private const LOCK_KEY = 727274;     // advisory lock so two containers never migrate at once

    public function __construct(private PDO $pdo, private string $dir)
    {
    }

    /** @return list<string> versions applied during this run */
    public function run(callable $log): array
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version     VARCHAR(100) PRIMARY KEY,
                checksum    CHAR(64)     NOT NULL,
                applied_at  TIMESTAMPTZ  NOT NULL DEFAULT now()
            )'
        );

        $this->pdo->query('SELECT pg_advisory_lock(' . self::LOCK_KEY . ')');
        $applied = [];
        try {
            $files = glob(rtrim($this->dir, '/') . '/*.sql') ?: [];
            sort($files);
            if (!$files) {
                throw new RuntimeException("No migration files found in {$this->dir}");
            }
            $done = [];
            foreach ($this->pdo->query('SELECT version, checksum FROM schema_migrations')->fetchAll() as $r) {
                $done[$r['version']] = $r['checksum'];
            }

            foreach ($files as $file) {
                $version = basename($file, '.sql');
                $sql = (string) file_get_contents($file);
                $checksum = hash('sha256', $sql);

                if (isset($done[$version])) {
                    if ($done[$version] !== $checksum) {
                        $log("  ! $version was edited after it was applied. Leaving the database as is; add a NEW migration for changes.");
                    } else {
                        $log("  - $version already applied");
                    }
                    continue;
                }

                $this->pdo->beginTransaction();
                try {
                    $this->pdo->exec($sql);
                    $stmt = $this->pdo->prepare('INSERT INTO schema_migrations (version, checksum) VALUES (?, ?)');
                    $stmt->execute([$version, $checksum]);
                    $this->pdo->commit();
                } catch (\Throwable $e) {
                    if ($this->pdo->inTransaction()) {
                        $this->pdo->rollBack();
                    }
                    throw new RuntimeException("Migration $version failed: " . $e->getMessage(), 0, $e);
                }
                $applied[] = $version;
                $log("  + $version applied");
            }
        } finally {
            $this->pdo->query('SELECT pg_advisory_unlock(' . self::LOCK_KEY . ')');
        }
        return $applied;
    }
}
