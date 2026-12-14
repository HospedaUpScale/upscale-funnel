-- Pagamento "em análise" (ver 0065_payment_review.mysql.sql).
ALTER TABLE transactions ADD COLUMN review_reason TEXT NULL;
ALTER TABLE transactions ADD COLUMN review_detail TEXT NULL;
ALTER TABLE transactions ADD COLUMN review_at TEXT NULL;
CREATE INDEX IF NOT EXISTS idx_tx_review ON transactions (review_reason);
