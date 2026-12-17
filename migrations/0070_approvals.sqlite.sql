-- Segunda aprovação de operações sem volta (decisão D-35, 17/12/2026): apagar cliente (sempre),
-- estorno de fatura e repasse a parceiro acima do limite. O pedido fica aqui até outro super admin aprovar.
CREATE TABLE IF NOT EXISTS approvals (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    action TEXT NOT NULL,
    target_id INTEGER NOT NULL,
    label TEXT NOT NULL,
    amount REAL NULL,
    payload TEXT NULL,
    status TEXT NOT NULL DEFAULT 'pendente',
    requested_by INTEGER NOT NULL DEFAULT 0,
    requested_name TEXT NOT NULL DEFAULT '',
    decided_by INTEGER NULL,
    decided_name TEXT NULL,
    note TEXT NULL,
    created_at TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    decided_at TEXT NULL
);
CREATE INDEX IF NOT EXISTS idx_approvals_status ON approvals (status, expires_at);
CREATE INDEX IF NOT EXISTS idx_approvals_target ON approvals (action, target_id, status);
