-- Migration 0050 (frente 8, financeiro): planos de cobrança, linhas da fatura, custos,
-- status "vista"/"vencida"/"estornada", baixa com comprovante e snapshot congelado do período.

-- Plano de cobrança de cada cliente (extensão de billing_accounts; commission_pct já existe).
ALTER TABLE billing_accounts ADD COLUMN plan_name TEXT NULL;
ALTER TABLE billing_accounts ADD COLUMN fixed_fee REAL NOT NULL DEFAULT 0;
ALTER TABLE billing_accounts ADD COLUMN per_sale_fee REAL NOT NULL DEFAULT 0;
ALTER TABLE billing_accounts ADD COLUMN monthly_minimum REAL NOT NULL DEFAULT 0;
ALTER TABLE billing_accounts ADD COLUMN sales_base TEXT NOT NULL DEFAULT 'pages';

-- Fatura: plano usado, snapshot do período, trava contra fatura duplicada e trilha de status.
ALTER TABLE billing_invoices ADD COLUMN cycle TEXT NULL;
ALTER TABLE billing_invoices ADD COLUMN plan_label TEXT NULL;
ALTER TABLE billing_invoices ADD COLUMN raffle_revenue REAL NOT NULL DEFAULT 0;
ALTER TABLE billing_invoices ADD COLUMN subtotal REAL NOT NULL DEFAULT 0;
ALTER TABLE billing_invoices ADD COLUMN snapshot TEXT NULL;
ALTER TABLE billing_invoices ADD COLUMN dedupe_key TEXT NULL;
ALTER TABLE billing_invoices ADD COLUMN origin TEXT NULL;
ALTER TABLE billing_invoices ADD COLUMN created_by TEXT NULL;
ALTER TABLE billing_invoices ADD COLUMN viewed_at TEXT NULL;
ALTER TABLE billing_invoices ADD COLUMN overdue_at TEXT NULL;
ALTER TABLE billing_invoices ADD COLUMN reminded_at TEXT NULL;
ALTER TABLE billing_invoices ADD COLUMN remind_count INTEGER NOT NULL DEFAULT 0;
ALTER TABLE billing_invoices ADD COLUMN paid_source TEXT NULL;
ALTER TABLE billing_invoices ADD COLUMN paid_meta TEXT NULL;
ALTER TABLE billing_invoices ADD COLUMN proof_url TEXT NULL;
ALTER TABLE billing_invoices ADD COLUMN cancelled_at TEXT NULL;
ALTER TABLE billing_invoices ADD COLUMN refunded_at TEXT NULL;
ALTER TABLE billing_invoices ADD COLUMN cancel_reason TEXT NULL;

UPDATE billing_invoices SET subtotal = amount;
UPDATE billing_invoices SET dedupe_key = workspace_id || ':' || period_start || ':' || period_end || ':' || COALESCE(campaign_id, 0)
 WHERE id IN (SELECT MAX(id) FROM billing_invoices WHERE status <> 'cancelled' GROUP BY workspace_id, period_start, period_end, COALESCE(campaign_id, 0));
CREATE UNIQUE INDEX IF NOT EXISTS uq_invoices_dedupe ON billing_invoices (dedupe_key);
CREATE INDEX IF NOT EXISTS idx_invoices_status_due ON billing_invoices (status, due_date);
CREATE INDEX IF NOT EXISTS idx_invoices_paid ON billing_invoices (paid_at);

-- Linhas da fatura: vendas do período (%), valor por venda, fixo, complemento do mínimo, ajustes e descontos.
CREATE TABLE IF NOT EXISTS billing_invoice_lines (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    invoice_id INTEGER NOT NULL,
    kind TEXT NOT NULL,
    description TEXT NOT NULL,
    quantity REAL NOT NULL DEFAULT 1,
    base_amount REAL NOT NULL DEFAULT 0,
    rate REAL NOT NULL DEFAULT 0,
    amount REAL NOT NULL DEFAULT 0,
    created_by TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_invoice_lines_invoice ON billing_invoice_lines (invoice_id);

-- Custos lançados à mão (tráfego, ferramentas, equipe...).
CREATE TABLE IF NOT EXISTS billing_expenses (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    workspace_id INTEGER NULL,
    category TEXT NOT NULL DEFAULT 'outros',
    description TEXT NOT NULL,
    amount REAL NOT NULL DEFAULT 0,
    spent_on TEXT NOT NULL,
    receipt_url TEXT NULL,
    created_by_user_id INTEGER NULL,
    created_by_name TEXT NULL,
    deleted_at TEXT NULL,
    deleted_reason TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_expenses_spent ON billing_expenses (spent_on);
