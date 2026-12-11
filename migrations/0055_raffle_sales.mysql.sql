-- Vendas da própria rifa (eventos nativos da plataforma: order.paid / order.expired / order.create).
-- Serve para mostrar o faturamento da ação no painel ao lado do que o upScale vendeu.
-- Não guarda CPF nem e-mail do comprador.
CREATE TABLE IF NOT EXISTS raffle_sales (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workspace_id INT UNSIGNED NOT NULL,
    provider VARCHAR(32) NOT NULL DEFAULT 'sorteamos',
    external_order_id VARCHAR(100) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'created',
    last_event VARCHAR(40) NOT NULL DEFAULT '',
    product_id VARCHAR(100) NULL,
    product_title VARCHAR(190) NULL,
    campaign_id INT UNSIGNED NULL,
    quantity INT NOT NULL DEFAULT 0,
    subtotal DECIMAL(12,2) NOT NULL DEFAULT 0,
    discount DECIMAL(12,2) NOT NULL DEFAULT 0,
    total DECIMAL(12,2) NOT NULL DEFAULT 0,
    discount_code VARCHAR(80) NULL,
    affiliate VARCHAR(120) NULL,
    buyer_name VARCHAR(190) NULL,
    buyer_phone VARCHAR(32) NULL,
    utm_source VARCHAR(120) NULL,
    utm_campaign VARCHAR(190) NULL,
    paid_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_raffle_sale (workspace_id, provider, external_order_id),
    KEY idx_raffle_sales_ws_paid (workspace_id, status, paid_at),
    KEY idx_raffle_sales_product (workspace_id, product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
