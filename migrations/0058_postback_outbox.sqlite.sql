-- Fila do aviso de cotas pagas para a rifa (upsell.quotas_paid).
-- Toda baixa grava uma linha aqui na mesma transação do pagamento. O aviso sai na hora; se a rifa
-- não confirmar (ou o processo cair antes de enviar), scripts/postback-run.php reenvia com espera
-- crescente e, ao desistir, abre um alerta na Central de erros. Uma linha por pedido.
CREATE TABLE IF NOT EXISTS postback_outbox (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    workspace_id INTEGER NOT NULL,
    order_id INTEGER NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending',
    attempts INTEGER NOT NULL DEFAULT 0,
    next_attempt_at TEXT NOT NULL,
    locked_at TEXT NULL,
    last_status_code INTEGER NULL,
    last_error TEXT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    delivered_at TEXT NULL,
    UNIQUE (order_id)
);
CREATE INDEX IF NOT EXISTS idx_postback_due ON postback_outbox (status, next_attempt_at);
CREATE INDEX IF NOT EXISTS idx_postback_ws ON postback_outbox (workspace_id, status);
