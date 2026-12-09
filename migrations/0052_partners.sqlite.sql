-- Migration 0052 (frente 10): parceiros que ganham % sobre o que a upScale fatura nos clientes ligados a eles.
CREATE TABLE IF NOT EXISTS partner_profiles (
    partner_id INTEGER NOT NULL PRIMARY KEY,
    contact_name TEXT NULL,
    contact_email TEXT NULL,
    payout_cycle TEXT NOT NULL DEFAULT 'weekly',
    payout_weekday INTEGER NOT NULL DEFAULT 5,
    notes TEXT NULL,
    created_by INTEGER NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS partner_clients (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    partner_id INTEGER NOT NULL,
    workspace_id INTEGER NOT NULL,
    share_pct REAL NOT NULL DEFAULT 100,
    valid_from TEXT NOT NULL,
    active INTEGER NOT NULL DEFAULT 1,
    created_by INTEGER NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (partner_id, workspace_id)
);
CREATE INDEX IF NOT EXISTS idx_partner_clients_ws ON partner_clients (workspace_id, active);

CREATE TABLE IF NOT EXISTS partner_rules (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    partner_id INTEGER NOT NULL,
    workspace_id INTEGER NULL,
    base TEXT NOT NULL DEFAULT 'agency_revenue' CHECK (base IN ('agency_revenue','client_gmv')),
    pct REAL NOT NULL,
    valid_from TEXT NOT NULL,
    valid_to TEXT NULL,
    created_by INTEGER NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_partner_rules_p ON partner_rules (partner_id, workspace_id, valid_from);

CREATE TABLE IF NOT EXISTS partner_ledger (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    partner_id INTEGER NOT NULL,
    workspace_id INTEGER NOT NULL,
    invoice_id INTEGER NULL,
    kind TEXT NOT NULL DEFAULT 'comissao',
    reverses_id INTEGER NULL,
    base TEXT NOT NULL,
    base_amount REAL NOT NULL DEFAULT 0,
    pct REAL NOT NULL DEFAULT 0,
    share_pct REAL NOT NULL DEFAULT 100,
    amount REAL NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'previsto',
    payout_id INTEGER NULL,
    period_start TEXT NULL,
    period_end TEXT NULL,
    available_at TEXT NULL,
    note TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_partner_ledger_p ON partner_ledger (partner_id, status);
CREATE INDEX IF NOT EXISTS idx_partner_ledger_inv ON partner_ledger (invoice_id, partner_id);
CREATE INDEX IF NOT EXISTS idx_partner_ledger_payout ON partner_ledger (payout_id);

CREATE TABLE IF NOT EXISTS partner_payouts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    partner_id INTEGER NOT NULL,
    period_start TEXT NULL,
    period_end TEXT NULL,
    total REAL NOT NULL DEFAULT 0,
    items_count INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'agendado',
    scheduled_for TEXT NULL,
    paid_at TEXT NULL,
    receipt_url TEXT NULL,
    paid_by INTEGER NULL,
    paid_note TEXT NULL,
    confirmed_at TEXT NULL,
    confirmed_by INTEGER NULL,
    contested_at TEXT NULL,
    contest_reason TEXT NULL,
    resolution_note TEXT NULL,
    resolved_at TEXT NULL,
    created_by INTEGER NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_partner_payouts_p ON partner_payouts (partner_id, status);
