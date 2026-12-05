CREATE TABLE IF NOT EXISTS billing_accounts (
    workspace_id INT UNSIGNED NOT NULL PRIMARY KEY,
    legal_name VARCHAR(160) NULL,
    document VARCHAR(20) NULL,
    contact_name VARCHAR(120) NULL,
    whatsapp VARCHAR(30) NULL,
    email VARCHAR(160) NULL,
    commission_pct DECIMAL(5,2) NOT NULL DEFAULT 10.00,
    billing_cycle VARCHAR(20) NOT NULL DEFAULT 'weekly',
    notes TEXT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS billing_invoices (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workspace_id INT UNSIGNED NOT NULL,
    campaign_id INT UNSIGNED NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    upsell_revenue DECIMAL(12,2) NOT NULL DEFAULT 0,
    sales_count INT NOT NULL DEFAULT 0,
    commission_pct DECIMAL(5,2) NOT NULL DEFAULT 0,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    status VARCHAR(20) NOT NULL DEFAULT 'open',
    gateway VARCHAR(30) NULL,
    gateway_tx_id VARCHAR(120) NULL,
    pix_copy_paste TEXT NULL,
    due_date DATE NULL,
    sent_at DATETIME NULL,
    paid_at DATETIME NULL,
    notes VARCHAR(255) NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_invoices_ws (workspace_id, period_start),
    KEY idx_invoices_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS billing_settings (
    setting_key VARCHAR(60) NOT NULL PRIMARY KEY,
    setting_value TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS platform_goals (
    period CHAR(7) NOT NULL PRIMARY KEY,
    target_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
