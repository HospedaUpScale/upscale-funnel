-- Frente 9: relatório público da fatura (/r/{token}), cobrança Pix por fatura e eventos da fatura.
ALTER TABLE billing_invoices
    ADD COLUMN public_token VARCHAR(64) NULL,
    ADD UNIQUE KEY uq_invoices_public_token (public_token);

CREATE TABLE IF NOT EXISTS pix_charges (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    invoice_id INT UNSIGNED NOT NULL,
    provider VARCHAR(30) NOT NULL,
    txid VARCHAR(40) NOT NULL,
    gateway_tx_id VARCHAR(120) NULL,
    copy_paste TEXT NULL,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    notice_payload MEDIUMTEXT NULL,
    expires_at DATETIME NULL,
    paid_at DATETIME NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pix_charges_invoice (invoice_id),
    UNIQUE KEY uq_pix_charges_txid (txid),
    KEY idx_pix_charges_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS invoice_events (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    invoice_id INT UNSIGNED NOT NULL,
    event VARCHAR(20) NOT NULL,
    meta TEXT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_invoice_events (invoice_id, event)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS invoice_reports (
    invoice_id INT UNSIGNED NOT NULL PRIMARY KEY,
    snapshot MEDIUMTEXT NOT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
