-- Migration 0049 (Frente 7 · Estúdio de páginas): checagem automática por aparelho e links de prévia para o celular.
-- device_checks: uma linha por aparelho em cada checagem (run_id agrupa os aparelhos da mesma rodada).
CREATE TABLE IF NOT EXISTS device_checks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    workspace_id INTEGER NOT NULL,
    offer_id INTEGER NOT NULL,
    run_id TEXT NOT NULL,
    device TEXT NOT NULL,
    width INTEGER NOT NULL DEFAULT 0,
    height INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'ok',
    reasons TEXT NULL,
    version TEXT NULL,
    checked_by INTEGER NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_device_checks_offer ON device_checks (workspace_id, offer_id, created_at);
CREATE INDEX IF NOT EXISTS idx_device_checks_run ON device_checks (run_id);

-- studio_preview_links: link curto e temporário da prévia do rascunho ("Abrir no meu celular").
CREATE TABLE IF NOT EXISTS studio_preview_links (
    token TEXT PRIMARY KEY,
    workspace_id INTEGER NOT NULL,
    offer_id INTEGER NOT NULL,
    expires_at TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_studio_preview_offer ON studio_preview_links (workspace_id, offer_id);
