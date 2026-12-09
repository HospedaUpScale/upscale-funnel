-- Frente 9: relatório público da fatura (/r/{token}), cobrança Pix por fatura e eventos da fatura.
ALTER TABLE billing_invoices ADD COLUMN public_token TEXT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS uq_invoices_public_token ON billing_invoices (public_token);

CREATE TABLE IF NOT EXISTS pix_charges (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    invoice_id INTEGER NOT NULL,
    provider TEXT NOT NULL,
    txid TEXT NOT NULL,
    gateway_tx_id TEXT NULL,
    copy_paste TEXT NULL,
    amount REAL NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'pending',
    notice_payload TEXT NULL,
    expires_at TEXT NULL,
    paid_at TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_pix_charges_invoice ON pix_charges (invoice_id);
CREATE UNIQUE INDEX IF NOT EXISTS uq_pix_charges_txid ON pix_charges (txid);
CREATE INDEX IF NOT EXISTS idx_pix_charges_status ON pix_charges (status);

CREATE TABLE IF NOT EXISTS invoice_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    invoice_id INTEGER NOT NULL,
    event TEXT NOT NULL,
    meta TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_invoice_events ON invoice_events (invoice_id, event);

CREATE TABLE IF NOT EXISTS invoice_reports (
    invoice_id INTEGER NOT NULL PRIMARY KEY,
    snapshot TEXT NOT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
