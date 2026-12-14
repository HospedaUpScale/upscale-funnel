-- Pagamento "em análise" (regra do Lucas, 14/12/2026): o gateway confirmou pago, mas com valor MENOR
-- que o cobrado. As cotas não são liberadas; a equipe é avisada na hora (Central de erros + Saúde).
-- review_reason: motivo (amount_lower). review_detail: JSON com cobrado x pago. A transação segue 'pending'.
ALTER TABLE transactions ADD COLUMN review_reason VARCHAR(40) NULL;
ALTER TABLE transactions ADD COLUMN review_detail TEXT NULL;
ALTER TABLE transactions ADD COLUMN review_at DATETIME NULL;
CREATE INDEX idx_tx_review ON transactions (review_reason);
