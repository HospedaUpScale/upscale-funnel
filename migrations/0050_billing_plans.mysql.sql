-- Migration 0050 (frente 8, financeiro): planos de cobrança, linhas da fatura, custos,
-- status "vista"/"vencida"/"estornada", baixa com comprovante e snapshot congelado do período.

-- Plano de cobrança de cada cliente (extensão de billing_accounts; commission_pct já existe).
ALTER TABLE billing_accounts
    ADD COLUMN plan_name VARCHAR(80) NULL,
    ADD COLUMN fixed_fee DECIMAL(12,2) NOT NULL DEFAULT 0,
    ADD COLUMN per_sale_fee DECIMAL(12,2) NOT NULL DEFAULT 0,
    ADD COLUMN monthly_minimum DECIMAL(12,2) NOT NULL DEFAULT 0,
    ADD COLUMN sales_base VARCHAR(10) NOT NULL DEFAULT 'pages';

-- Fatura: plano usado, snapshot do período, trava contra fatura duplicada e trilha de status.
ALTER TABLE billing_invoices
    ADD COLUMN cycle VARCHAR(20) NULL,
    ADD COLUMN plan_label VARCHAR(160) NULL,
    ADD COLUMN raffle_revenue DECIMAL(12,2) NOT NULL DEFAULT 0,
    ADD COLUMN subtotal DECIMAL(12,2) NOT NULL DEFAULT 0,
    ADD COLUMN snapshot MEDIUMTEXT NULL,
    ADD COLUMN dedupe_key VARCHAR(80) NULL,
    ADD COLUMN origin VARCHAR(20) NULL,
    ADD COLUMN created_by VARCHAR(120) NULL,
    ADD COLUMN viewed_at DATETIME NULL,
    ADD COLUMN overdue_at DATETIME NULL,
    ADD COLUMN reminded_at DATETIME NULL,
    ADD COLUMN remind_count INT NOT NULL DEFAULT 0,
    ADD COLUMN paid_source VARCHAR(40) NULL,
    ADD COLUMN paid_meta TEXT NULL,
    ADD COLUMN proof_url VARCHAR(255) NULL,
    ADD COLUMN cancelled_at DATETIME NULL,
    ADD COLUMN refunded_at DATETIME NULL,
    ADD COLUMN cancel_reason VARCHAR(255) NULL;

UPDATE billing_invoices SET subtotal = amount;
UPDATE billing_invoices b
  JOIN (SELECT MAX(id) AS id FROM billing_invoices WHERE status <> 'cancelled'
        GROUP BY workspace_id, period_start, period_end, COALESCE(campaign_id, 0)) k ON k.id = b.id
   SET b.dedupe_key = CONCAT(b.workspace_id, ':', b.period_start, ':', b.period_end, ':', COALESCE(b.campaign_id, 0));
CREATE UNIQUE INDEX uq_invoices_dedupe ON billing_invoices (dedupe_key);
CREATE INDEX idx_invoices_status_due ON billing_invoices (status, due_date);
CREATE INDEX idx_invoices_paid ON billing_invoices (paid_at);

-- Linhas da fatura: vendas do período (%), valor por venda, fixo, complemento do mínimo, ajustes e descontos.
CREATE TABLE IF NOT EXISTS billing_invoice_lines (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    invoice_id INT UNSIGNED NOT NULL,
    kind VARCHAR(20) NOT NULL,
    description VARCHAR(255) NOT NULL,
    quantity DECIMAL(12,2) NOT NULL DEFAULT 1,
    base_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
    rate DECIMAL(12,4) NOT NULL DEFAULT 0,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    created_by VARCHAR(120) NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_invoice_lines_invoice (invoice_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Custos lançados à mão (tráfego, ferramentas, equipe...).
CREATE TABLE IF NOT EXISTS billing_expenses (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workspace_id INT UNSIGNED NULL,
    category VARCHAR(30) NOT NULL DEFAULT 'outros',
    description VARCHAR(255) NOT NULL,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    spent_on DATE NOT NULL,
    receipt_url VARCHAR(255) NULL,
    created_by_user_id INT UNSIGNED NULL,
    created_by_name VARCHAR(120) NULL,
    deleted_at DATETIME NULL,
    deleted_reason VARCHAR(255) NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_expenses_spent (spent_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
