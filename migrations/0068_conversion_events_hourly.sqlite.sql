-- Resumo por hora dos eventos (ver 0068_conversion_events_hourly.mysql.sql).
CREATE TABLE IF NOT EXISTS conversion_events_hourly (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    workspace_id INTEGER NOT NULL,
    hour_utc TEXT NOT NULL,
    event_name TEXT NOT NULL,
    offer_id INTEGER NOT NULL DEFAULT 0,
    campaign_id INTEGER NOT NULL DEFAULT 0,
    funnel_id INTEGER NOT NULL DEFAULT 0,
    n INTEGER NOT NULL DEFAULT 0,
    UNIQUE (workspace_id, hour_utc, event_name, offer_id, campaign_id, funnel_id)
);
CREATE INDEX IF NOT EXISTS idx_ceh_hour ON conversion_events_hourly (hour_utc);
