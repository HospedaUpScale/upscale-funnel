-- Migration 0047 (Frente 5 - Alertas): regras configuráveis e alertas disparados.
-- As regras padrão são criadas pelo próprio motor (src/Alerts/Engine.php) na primeira rodada.
CREATE TABLE IF NOT EXISTS alert_rules (
    rule_key TEXT NOT NULL PRIMARY KEY,
    name TEXT NOT NULL,
    severity TEXT NOT NULL DEFAULT 'atencao' CHECK(severity IN ('critico','atencao','aviso')),
    params TEXT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    state TEXT NULL,
    last_run_at TEXT NULL,
    last_status TEXT NULL,
    last_message TEXT NULL,
    updated_by TEXT NULL,
    updated_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS alerts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    rule_key TEXT NOT NULL,
    workspace_id INTEGER NULL,
    title TEXT NOT NULL,
    detail TEXT NULL,
    severity TEXT NOT NULL DEFAULT 'atencao' CHECK(severity IN ('critico','atencao','aviso')),
    status TEXT NOT NULL DEFAULT 'aberto' CHECK(status IN ('aberto','visto','resolvido')),
    dedupe_key TEXT NOT NULL,
    action_label TEXT NULL,
    action_url TEXT NULL,
    occurrences INTEGER NOT NULL DEFAULT 1,
    first_seen_at TEXT NOT NULL,
    last_seen_at TEXT NOT NULL,
    seen_by TEXT NULL,
    seen_at TEXT NULL,
    resolved_by TEXT NULL,
    resolved_at TEXT NULL,
    notified_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_alerts_dedupe ON alerts (dedupe_key, status);
CREATE INDEX IF NOT EXISTS idx_alerts_status ON alerts (status, severity, last_seen_at);
CREATE INDEX IF NOT EXISTS idx_alerts_ws ON alerts (workspace_id, status);
CREATE INDEX IF NOT EXISTS idx_alerts_rule ON alerts (rule_key, status);
