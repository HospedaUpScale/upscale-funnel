-- Fila do aviso de cotas pagas para a rifa (upsell.quotas_paid).
-- Toda baixa grava uma linha aqui na mesma transação do pagamento. O aviso sai na hora; se a rifa
-- não confirmar (ou o processo cair antes de enviar), scripts/postback-run.php reenvia com espera
-- crescente e, ao desistir, abre um alerta na Central de erros. Uma linha por pedido.
CREATE TABLE IF NOT EXISTS postback_outbox (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workspace_id INT UNSIGNED NOT NULL,
    order_id INT UNSIGNED NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'pending',
    attempts INT NOT NULL DEFAULT 0,
    next_attempt_at DATETIME NOT NULL,
    locked_at DATETIME NULL,
    last_status_code INT NULL,
    last_error VARCHAR(300) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    delivered_at DATETIME NULL,
    UNIQUE KEY uk_postback_order (order_id),
    KEY idx_postback_due (status, next_attempt_at),
    KEY idx_postback_ws (workspace_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
