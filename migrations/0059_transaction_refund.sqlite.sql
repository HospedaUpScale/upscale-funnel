-- Estorno/contestação detectado na FastSoft depois da baixa (ver 0059_transaction_refund.mysql.sql).
ALTER TABLE transactions ADD COLUMN refund_status TEXT NULL;
ALTER TABLE transactions ADD COLUMN refund_detected_at TEXT NULL;
CREATE INDEX IF NOT EXISTS idx_tx_refund ON transactions (refund_status);
