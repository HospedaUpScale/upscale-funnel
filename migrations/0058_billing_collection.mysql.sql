-- Como a upScale recebe a comissão do cliente: 'invoice' (fatura cobrada do cliente) ou
-- 'split' (o gateway divide cada Pix e a parte da upScale já cai na conta dela; o sistema
-- fecha o período sozinho como pago, sem cobrar o cliente, e isso alimenta o repasse dos parceiros).
ALTER TABLE billing_accounts ADD COLUMN collection_method VARCHAR(16) NOT NULL DEFAULT 'invoice';
