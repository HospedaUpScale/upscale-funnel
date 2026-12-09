-- Migration 0052 (frente 10): parceiros que ganham % sobre o que a upScale fatura nos clientes ligados a eles.
CREATE TABLE IF NOT EXISTS partner_profiles (
    partner_id INT UNSIGNED NOT NULL PRIMARY KEY,
    contact_name VARCHAR(120) NULL,
    contact_email VARCHAR(160) NULL,
    payout_cycle VARCHAR(20) NOT NULL DEFAULT 'weekly',
    payout_weekday TINYINT NOT NULL DEFAULT 5,
    notes TEXT NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partner_clients (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    partner_id INT UNSIGNED NOT NULL,
    workspace_id INT UNSIGNED NOT NULL,
    share_pct DECIMAL(5,2) NOT NULL DEFAULT 100.00,
    valid_from DATE NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_partner_client (partner_id, workspace_id),
    KEY idx_partner_clients_ws (workspace_id, active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partner_rules (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    partner_id INT UNSIGNED NOT NULL,
    workspace_id INT UNSIGNED NULL,
    base VARCHAR(20) NOT NULL DEFAULT 'agency_revenue',
    pct DECIMAL(5,2) NOT NULL,
    valid_from DATE NOT NULL,
    valid_to DATE NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_partner_rules_p (partner_id, workspace_id, valid_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partner_ledger (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    partner_id INT UNSIGNED NOT NULL,
    workspace_id INT UNSIGNED NOT NULL,
    invoice_id INT UNSIGNED NULL,
    kind VARCHAR(20) NOT NULL DEFAULT 'comissao',
    reverses_id INT UNSIGNED NULL,
    base VARCHAR(20) NOT NULL,
    base_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    pct DECIMAL(5,2) NOT NULL DEFAULT 0,
    share_pct DECIMAL(5,2) NOT NULL DEFAULT 100.00,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    status VARCHAR(20) NOT NULL DEFAULT 'previsto',
    payout_id INT UNSIGNED NULL,
    period_start DATE NULL,
    period_end DATE NULL,
    available_at DATETIME NULL,
    note VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_partner_ledger_p (partner_id, status),
    KEY idx_partner_ledger_inv (invoice_id, partner_id),
    KEY idx_partner_ledger_payout (payout_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partner_payouts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    partner_id INT UNSIGNED NOT NULL,
    period_start DATE NULL,
    period_end DATE NULL,
    total DECIMAL(12,2) NOT NULL DEFAULT 0,
    items_count INT NOT NULL DEFAULT 0,
    status VARCHAR(20) NOT NULL DEFAULT 'agendado',
    scheduled_for DATE NULL,
    paid_at DATETIME NULL,
    receipt_url VARCHAR(500) NULL,
    paid_by INT UNSIGNED NULL,
    paid_note VARCHAR(255) NULL,
    confirmed_at DATETIME NULL,
    confirmed_by INT UNSIGNED NULL,
    contested_at DATETIME NULL,
    contest_reason VARCHAR(500) NULL,
    resolution_note VARCHAR(500) NULL,
    resolved_at DATETIME NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_partner_payouts_p (partner_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
