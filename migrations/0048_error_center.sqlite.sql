-- Central de erros (frente 6): grupos de erro e ocorrências (erros + passos da jornada de quem teve erro).
-- workspace_id = 0 quando o erro não pertence a um cliente (ex.: webhook com token inválido).
CREATE TABLE IF NOT EXISTS error_groups (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    workspace_id INTEGER NOT NULL DEFAULT 0,
    signature TEXT NOT NULL,
    kind TEXT NOT NULL,
    step TEXT NOT NULL DEFAULT '',
    message TEXT NOT NULL DEFAULT '',
    title TEXT NOT NULL,
    severity TEXT NOT NULL DEFAULT 'medium' CHECK(severity IN ('critical','high','medium','low')),
    status TEXT NOT NULL DEFAULT 'novo' CHECK(status IN ('novo','investigando','resolvido','ignorado')),
    occurrences INTEGER NOT NULL DEFAULT 0,
    affected_people INTEGER NOT NULL DEFAULT 0,
    first_seen_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    assignee_user_id INTEGER NULL,
    assignee_name TEXT NULL,
    resolved_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (workspace_id, signature)
);
CREATE INDEX IF NOT EXISTS idx_error_groups_status_last ON error_groups (status, last_seen_at DESC);
CREATE INDEX IF NOT EXISTS idx_error_groups_ws_status ON error_groups (workspace_id, status);

CREATE TABLE IF NOT EXISTS error_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    group_id INTEGER NULL,
    workspace_id INTEGER NOT NULL DEFAULT 0,
    offer_id INTEGER NULL,
    session_id TEXT NOT NULL,
    kind TEXT NOT NULL DEFAULT 'error' CHECK(kind IN ('error','journey')),
    event TEXT NOT NULL,
    step TEXT NOT NULL DEFAULT '',
    device TEXT NULL,
    browser TEXT NULL,
    os TEXT NULL,
    utm_source TEXT NULL,
    utm_medium TEXT NULL,
    utm_campaign TEXT NULL,
    origin TEXT NULL,
    detail TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (group_id) REFERENCES error_groups(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_error_events_group_created ON error_events (group_id, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_error_events_group_session ON error_events (group_id, session_id);
CREATE INDEX IF NOT EXISTS idx_error_events_session_created ON error_events (session_id, created_at);
CREATE INDEX IF NOT EXISTS idx_error_events_created ON error_events (created_at);
