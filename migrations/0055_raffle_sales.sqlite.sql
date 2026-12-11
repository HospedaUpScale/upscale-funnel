-- Vendas da própria rifa (eventos nativos da plataforma: order.paid / order.expired / order.create).
CREATE TABLE IF NOT EXISTS raffle_sales (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    workspace_id INTEGER NOT NULL,
    provider TEXT NOT NULL DEFAULT 'sorteamos',
    external_order_id TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'created',
    last_event TEXT NOT NULL DEFAULT '',
    product_id TEXT NULL,
    product_title TEXT NULL,
    campaign_id INTEGER NULL,
    quantity INTEGER NOT NULL DEFAULT 0,
    subtotal NUMERIC(12,2) NOT NULL DEFAULT 0,
    discount NUMERIC(12,2) NOT NULL DEFAULT 0,
    total NUMERIC(12,2) NOT NULL DEFAULT 0,
    discount_code TEXT NULL,
    affiliate TEXT NULL,
    buyer_name TEXT NULL,
    buyer_phone TEXT NULL,
    utm_source TEXT NULL,
    utm_campaign TEXT NULL,
    paid_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE UNIQUE INDEX IF NOT EXISTS uk_raffle_sale ON raffle_sales (workspace_id, provider, external_order_id);
CREATE INDEX IF NOT EXISTS idx_raffle_sales_ws_paid ON raffle_sales (workspace_id, status, paid_at);
CREATE INDEX IF NOT EXISTS idx_raffle_sales_product ON raffle_sales (workspace_id, product_id);
