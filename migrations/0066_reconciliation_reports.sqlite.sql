-- Conciliação diária (ver 0066_reconciliation_reports.mysql.sql).
CREATE TABLE IF NOT EXISTS reconciliation_reports (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    workspace_id INTEGER NOT NULL,
    day TEXT NOT NULL,
    paid_count INTEGER NOT NULL DEFAULT 0,
    paid_amount REAL NOT NULL DEFAULT 0,
    delivered_count INTEGER NOT NULL DEFAULT 0,
    issues_count INTEGER NOT NULL DEFAULT 0,
    commission_estimate REAL NOT NULL DEFAULT 0,
    data TEXT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (workspace_id, day)
);
CREATE INDEX IF NOT EXISTS idx_recon_day ON reconciliation_reports (day);
