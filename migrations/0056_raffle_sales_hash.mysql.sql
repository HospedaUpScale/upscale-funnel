-- Vendas nativas da rifa: comprador só por hash (sem nome/telefone em claro), preço da cota e data da venda na rifa.
ALTER TABLE raffle_sales ADD COLUMN buyer_hash CHAR(64) NULL;
ALTER TABLE raffle_sales ADD COLUMN unit_price DECIMAL(12,4) NULL;
ALTER TABLE raffle_sales ADD COLUMN sold_at DATETIME NULL;
UPDATE raffle_sales SET buyer_name = NULL, buyer_phone = NULL;
