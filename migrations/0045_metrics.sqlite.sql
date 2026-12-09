-- Migration 0045: números já somados por cliente (dia e hora de Brasília) para o painel novo.
-- Quem preenche é o scripts/metrics-run.php (cron a cada 5 min). As telas leem só daqui.
CREATE TABLE IF NOT EXISTS metrics_daily (
    workspace_id INTEGER NOT NULL,
    day TEXT NOT NULL,                          -- dia de Brasília (YYYY-MM-DD)
    raffle_sales INTEGER NOT NULL DEFAULT 0,    -- vendas da rifa recebidas pelo webhook
    raffle_revenue REAL NOT NULL DEFAULT 0,
    offer_views INTEGER NOT NULL DEFAULT 0,     -- ofertas vistas (evento view)
    pix_generated INTEGER NOT NULL DEFAULT 0,
    pix_paid INTEGER NOT NULL DEFAULT 0,        -- vendas pagas das nossas páginas (sem Pix simulado)
    pages_revenue REAL NOT NULL DEFAULT 0,      -- faturamento das nossas páginas (upsell, downsell, live)
    agency_revenue REAL NOT NULL DEFAULT 0,     -- receita da agência = comissão sobre pages_revenue
    commission_pct REAL NOT NULL DEFAULT 10,
    accept_rate REAL NOT NULL DEFAULT 0,        -- % dos compradores da rifa que compraram nas páginas
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (workspace_id, day)
);
CREATE INDEX IF NOT EXISTS idx_metrics_daily_day ON metrics_daily (day);

CREATE TABLE IF NOT EXISTS metrics_hourly (
    workspace_id INTEGER NOT NULL,
    day TEXT NOT NULL,
    hour INTEGER NOT NULL,                      -- 0 a 23, hora de Brasília
    raffle_sales INTEGER NOT NULL DEFAULT 0,
    raffle_revenue REAL NOT NULL DEFAULT 0,
    offer_views INTEGER NOT NULL DEFAULT 0,
    pix_generated INTEGER NOT NULL DEFAULT 0,
    pix_paid INTEGER NOT NULL DEFAULT 0,
    pages_revenue REAL NOT NULL DEFAULT 0,
    agency_revenue REAL NOT NULL DEFAULT 0,
    PRIMARY KEY (workspace_id, day, hour)
);
CREATE INDEX IF NOT EXISTS idx_metrics_hourly_day ON metrics_hourly (day, hour);

CREATE TABLE IF NOT EXISTS metrics_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    mode TEXT NOT NULL DEFAULT 'cron',          -- cron | backfill
    from_day TEXT NOT NULL,
    to_day TEXT NOT NULL,
    rows_daily INTEGER NOT NULL DEFAULT 0,
    rows_hourly INTEGER NOT NULL DEFAULT 0,
    duration_ms INTEGER NOT NULL DEFAULT 0,
    last_raffle_at TEXT NULL,                   -- última venda da rifa vista (UTC)
    last_page_sale_at TEXT NULL,                -- última venda paga das páginas (UTC)
    error TEXT NULL,
    started_at TEXT NOT NULL,
    finished_at TEXT NULL
);
CREATE INDEX IF NOT EXISTS idx_metrics_runs_started ON metrics_runs (started_at);
