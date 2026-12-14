-- Índices para as consultas mais frequentes com volume (plano, fase 7):
-- conciliação da FastSoft a cada minuto (transações pendentes/vencidas por data),
-- pedidos pagos por período, busca do pedido pelo número da rifa e limpeza/consulta dos links do card.
CREATE INDEX IF NOT EXISTS idx_tx_status_created ON transactions (status, created_at);
CREATE INDEX IF NOT EXISTS idx_orders_status_paid ON orders (status, paid_at);
CREATE INDEX IF NOT EXISTS idx_orders_external ON orders (external_order_id);
CREATE INDEX IF NOT EXISTS idx_order_tokens_created ON order_access_tokens (created_at);
CREATE INDEX IF NOT EXISTS idx_order_tokens_upsell ON order_access_tokens (upsell_order_id);
