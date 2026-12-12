-- Monitor de saúde (Saúde no painel): último resultado de cada conferência por cliente.
-- Roda sozinho a cada 2 minutos (scripts/monitor.php, laço no deploy/start.sh).
CREATE TABLE IF NOT EXISTS health_checks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    workspace_id INTEGER NOT NULL,
    check_key TEXT NOT NULL,
    label TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'ok',
    message TEXT NULL,
    detail TEXT NULL,
    fail_count INTEGER NOT NULL DEFAULT 0,
    since_at TEXT NULL,
    checked_at TEXT NOT NULL,
    UNIQUE (workspace_id, check_key)
);
CREATE INDEX IF NOT EXISTS idx_health_ws ON health_checks (workspace_id, status);
CREATE TABLE IF NOT EXISTS health_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    workspace_id INTEGER NOT NULL,
    ok_count INTEGER NOT NULL DEFAULT 0,
    warn_count INTEGER NOT NULL DEFAULT 0,
    fail_count INTEGER NOT NULL DEFAULT 0,
    ms INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_health_runs_ws ON health_runs (workspace_id, created_at);
