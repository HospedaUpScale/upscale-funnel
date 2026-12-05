CREATE TABLE IF NOT EXISTS billing_accounts (
    workspace_id INTEGER NOT NULL PRIMARY KEY,
    legal_name TEXT NULL,
    document TEXT NULL,
    contact_name TEXT NULL,
    whatsapp TEXT NULL,
    email TEXT NULL,
    commission_pct REAL NOT NULL DEFAULT 10,
    billing_cycle TEXT NOT NULL DEFAULT 'weekly',
    notes TEXT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS billing_invoices (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    workspace_id INTEGER NOT NULL,
    campaign_id INTEGER NULL,
    period_start TEXT NOT NULL,
    period_end TEXT NOT NULL,
    upsell_revenue REAL NOT NULL DEFAULT 0,
    sales_count INTEGER NOT NULL DEFAULT 0,
    commission_pct REAL NOT NULL DEFAULT 0,
    amount REAL NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'open',
    gateway TEXT NULL,
    gateway_tx_id TEXT NULL,
    pix_copy_paste TEXT NULL,
    due_date TEXT NULL,
    sent_at TEXT NULL,
    paid_at TEXT NULL,
    notes TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_invoices_ws ON billing_invoices (workspace_id, period_start);

CREATE TABLE IF NOT EXISTS billing_settings (
    setting_key TEXT NOT NULL PRIMARY KEY,
    setting_value TEXT NULL
);

CREATE TABLE IF NOT EXISTS platform_goals (
    period TEXT NOT NULL PRIMARY KEY,
    target_amount REAL NOT NULL DEFAULT 0,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);
