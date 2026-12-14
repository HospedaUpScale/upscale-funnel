-- Resumo por hora (UTC) dos eventos de visita e funil (conversion_events), por cliente, tipo de evento,
-- oferta, campanha e funil. Hora em UTC para recompor qualquer dia de Brasília (UTC-3) sem perda.
-- Preenchido por scripts/events-rollup.php (rotinas de fundo). Serve de base para, no futuro, apagar os
-- eventos brutos antigos de visita sem perder os números (limpeza desligada até decisão: registro P-11).
CREATE TABLE IF NOT EXISTS conversion_events_hourly (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workspace_id INT NOT NULL,
    hour_utc DATETIME NOT NULL,
    event_name VARCHAR(64) NOT NULL,
    offer_id INT NOT NULL DEFAULT 0,
    campaign_id INT NOT NULL DEFAULT 0,
    funnel_id INT NOT NULL DEFAULT 0,
    n INT NOT NULL DEFAULT 0,
    UNIQUE KEY uk_ceh (workspace_id, hour_utc, event_name, offer_id, campaign_id, funnel_id),
    INDEX idx_ceh_hour (hour_utc)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
