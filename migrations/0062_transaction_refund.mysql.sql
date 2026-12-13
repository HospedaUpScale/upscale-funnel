-- Estorno/contestação detectado na FastSoft depois da baixa.
-- O status da transação continua 'paid' (o que fazer com as cotas e com a fatura ainda depende da
-- decisão do sócio, questionário Q5/Q7); estas colunas registram o fato para a equipe tratar.
-- refund_status: status bruto do gateway em minúsculas (refunded, chargedback, in_protest).
ALTER TABLE transactions ADD COLUMN refund_status VARCHAR(32) NULL;
ALTER TABLE transactions ADD COLUMN refund_detected_at DATETIME NULL;
CREATE INDEX idx_tx_refund ON transactions (refund_status);
