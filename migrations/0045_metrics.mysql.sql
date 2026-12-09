-- Migration 0045: números já somados por cliente (dia e hora de Brasília) para o painel novo.
-- Quem preenche é o scripts/metrics-run.php (cron a cada 5 min). As telas leem só daqui.
CREATE TABLE IF NOT EXISTS metrics_daily (
    workspace_id INT UNSIGNED NOT NULL,
    day DATE NOT NULL,
    raffle_sales INT NOT NULL DEFAULT 0,
    raffle_revenue DECIMAL(14,2) NOT NULL DEFAULT 0,
    offer_views INT NOT NULL DEFAULT 0,
    pix_generated INT NOT NULL DEFAULT 0,
    pix_paid INT NOT NULL DEFAULT 0,
    pages_revenue DECIMAL(14,2) NOT NULL DEFAULT 0,
    agency_revenue DECIMAL(14,2) NOT NULL DEFAULT 0,
    commission_pct DECIMAL(5,2) NOT NULL DEFAULT 10.00,
    accept_rate DECIMAL(6,2) NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (workspace_id, day),
    KEY idx_metrics_daily_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS metrics_hourly (
    workspace_id INT UNSIGNED NOT NULL,
    day DATE NOT NULL,
    hour TINYINT UNSIGNED NOT NULL,
    raffle_sales INT NOT NULL DEFAULT 0,
    raffle_revenue DECIMAL(14,2) NOT NULL DEFAULT 0,
    offer_views INT NOT NULL DEFAULT 0,
    pix_generated INT NOT NULL DEFAULT 0,
    pix_paid INT NOT NULL DEFAULT 0,
    pages_revenue DECIMAL(14,2) NOT NULL DEFAULT 0,
    agency_revenue DECIMAL(14,2) NOT NULL DEFAULT 0,
    PRIMARY KEY (workspace_id, day, hour),
    KEY idx_metrics_hourly_day (day, hour)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS metrics_runs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    mode VARCHAR(20) NOT NULL DEFAULT 'cron',
    from_day DATE NOT NULL,
    to_day DATE NOT NULL,
    rows_daily INT NOT NULL DEFAULT 0,
    rows_hourly INT NOT NULL DEFAULT 0,
    duration_ms INT NOT NULL DEFAULT 0,
    last_raffle_at DATETIME NULL,
    last_page_sale_at DATETIME NULL,
    error VARCHAR(500) NULL,
    started_at DATETIME NOT NULL,
    finished_at DATETIME NULL,
    KEY idx_metrics_runs_started (started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
