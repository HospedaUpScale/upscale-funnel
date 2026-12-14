-- Conciliação diária (plano 1.7): por cliente e dia de Brasília, o que foi pago, o que chegou à rifa e a
-- comissão estimada. Uma linha por cliente e dia; rodar de novo o mesmo dia atualiza a linha.
CREATE TABLE IF NOT EXISTS reconciliation_reports (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workspace_id INT UNSIGNED NOT NULL,
    day DATE NOT NULL,
    paid_count INT NOT NULL DEFAULT 0,
    paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    delivered_count INT NOT NULL DEFAULT 0,
    issues_count INT NOT NULL DEFAULT 0,
    commission_estimate DECIMAL(12,2) NOT NULL DEFAULT 0,
    data JSON NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uk_recon_ws_day (workspace_id, day),
    INDEX idx_recon_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
