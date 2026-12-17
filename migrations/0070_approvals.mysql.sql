-- Segunda aprovação de operações sem volta (decisão D-35, 17/12/2026): apagar cliente (sempre),
-- estorno de fatura e repasse a parceiro acima do limite. O pedido fica aqui até outro super admin aprovar.
CREATE TABLE IF NOT EXISTS approvals (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    action VARCHAR(40) NOT NULL,
    target_id INT NOT NULL,
    label VARCHAR(255) NOT NULL,
    amount DECIMAL(12,2) NULL,
    payload TEXT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'pendente',
    requested_by INT NOT NULL DEFAULT 0,
    requested_name VARCHAR(160) NOT NULL DEFAULT '',
    decided_by INT NULL,
    decided_name VARCHAR(160) NULL,
    note VARCHAR(255) NULL,
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    decided_at DATETIME NULL,
    INDEX idx_approvals_status (status, expires_at),
    INDEX idx_approvals_target (action, target_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
