<?php

namespace App\Database;

use PDO;

class Migrator
{
    public function __construct(
        private PDO $pdo,
        private string $driver,
        private string $migrationsDir
    ) {}

    /** Nome da trava: dois containers subindo juntos não aplicam a mesma migração ao mesmo tempo. */
    public const LOCK_NAME = 'upscale_migrations';

    public function run(): array
    {
        if ($this->driver === 'mysql') {
            $got = (int)$this->pdo->query("SELECT GET_LOCK('" . self::LOCK_NAME . "', 120)")->fetchColumn();
            if ($got !== 1) {
                throw new \RuntimeException('Outra subida está aplicando as migrações há mais de 2 minutos (trava ' . self::LOCK_NAME . ').');
            }
            try {
                return $this->apply();
            } finally {
                $this->pdo->query("SELECT RELEASE_LOCK('" . self::LOCK_NAME . "')")->fetchColumn();
            }
        }
        return $this->apply();
    }

    /** Migrações do driver atual que ainda não foram aplicadas neste banco. @return string[] */
    public function pending(): array
    {
        $this->ensureMigrationsTable();
        $done = $this->pdo->query('SELECT filename FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
        return array_values(array_diff(array_map('basename', $this->files()), $done));
    }

    /** @return string[] */
    private function files(): array
    {
        $ext = ($this->driver === 'mysql') ? 'mysql.sql' : 'sqlite.sql';
        $files = glob($this->migrationsDir . DIRECTORY_SEPARATOR . '*.' . $ext) ?: [];
        sort($files);
        return $files;
    }

    private function apply(): array
    {
        $this->ensureMigrationsTable();

        $files = $this->files();

        $applied = [];
        $stmt = $this->pdo->query("SELECT filename FROM migrations");
        $alreadyRun = $stmt->fetchAll(PDO::FETCH_COLUMN);

        foreach ($files as $file) {
            $filename = basename($file);
            if (in_array($filename, $alreadyRun, true)) {
                continue;
            }

            $sql = file_get_contents($file);
            if ($sql === false || trim($sql) === '') {
                continue;
            }

            $useTransaction = $this->driver !== 'mysql';
            if ($useTransaction) {
                $this->pdo->beginTransaction();
            }
            try {
                $this->pdo->exec($sql);
                // IMPORTANTE: Com PDO::ATTR_EMULATE_PREPARES=false (ver Connection.php),
                // o MySQL valida o SQL no proprio prepare(). Nao prepare "datetime('now')"
                // no MySQL — ja seria recusado antes do if conseguir sobrescrever.
                $insertSql = $this->driver === 'mysql'
                    ? "INSERT INTO migrations (filename, applied_at) VALUES (?, NOW())"
                    : "INSERT INTO migrations (filename, applied_at) VALUES (?, datetime('now'))";
                $ins = $this->pdo->prepare($insertSql);
                $ins->execute([$filename]);
                if ($useTransaction) {
                    $this->pdo->commit();
                }
                $applied[] = $filename;
            } catch (\Throwable $e) {
                if ($useTransaction && $this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw new \RuntimeException("Failed applying migration {$filename}: " . $e->getMessage(), 0, $e);
            }
        }

        return $applied;
    }

    private function ensureMigrationsTable(): void
    {
        if ($this->driver === 'mysql') {
            $this->pdo->exec("
                CREATE TABLE IF NOT EXISTS migrations (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    filename VARCHAR(190) NOT NULL UNIQUE,
                    applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
            ");
        } else {
            $this->pdo->exec("
                CREATE TABLE IF NOT EXISTS migrations (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    filename TEXT NOT NULL UNIQUE,
                    applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
            ");
        }
    }
}
