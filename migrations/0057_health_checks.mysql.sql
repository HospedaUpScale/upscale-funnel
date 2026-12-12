-- Monitor de saúde (Saúde no painel): último resultado de cada conferência por cliente.
-- Roda sozinho a cada 2 minutos (scripts/monitor.php, laço no deploy/start.sh).
CREATE TABLE IF NOT EXISTS health_checks (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workspace_id INT UNSIGNED NOT NULL,
    check_key VARCHAR(80) NOT NULL,
    label VARCHAR(190) NOT NULL,
    status VARCHAR(8) NOT NULL DEFAULT 'ok',
    message VARCHAR(500) NULL,
    detail TEXT NULL,
    fail_count INT NOT NULL DEFAULT 0,
    since_at DATETIME NULL,
    checked_at DATETIME NOT NULL,
    UNIQUE KEY uk_health (workspace_id, check_key),
    KEY idx_health_ws (workspace_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS health_runs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workspace_id INT UNSIGNED NOT NULL,
    ok_count INT NOT NULL DEFAULT 0,
    warn_count INT NOT NULL DEFAULT 0,
    fail_count INT NOT NULL DEFAULT 0,
    ms INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    KEY idx_health_runs_ws (workspace_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
