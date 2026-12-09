-- Frente 12 (Live): sessões da live, ofertas lançadas, roteiro e presença leve na sala.
-- Horários em segundos Unix (time() do PHP), para não depender do fuso do banco.
CREATE TABLE IF NOT EXISTS live_sessions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    room_id INTEGER NOT NULL,
    workspace_id INTEGER NOT NULL,
    campaign_id INTEGER NOT NULL,
    started_at INTEGER NOT NULL,
    ended_at INTEGER NULL,
    peak_viewers INTEGER NOT NULL DEFAULT 0,
    unique_viewers INTEGER NOT NULL DEFAULT 0,
    total_sold NUMERIC(12,2) NOT NULL DEFAULT 0,
    orders_count INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS idx_live_sessions_room ON live_sessions (room_id, started_at);

CREATE TABLE IF NOT EXISTS live_launches (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    session_id INTEGER NOT NULL,
    room_id INTEGER NOT NULL,
    offer_id INTEGER NOT NULL,
    offer_title TEXT NOT NULL DEFAULT '',
    source TEXT NOT NULL DEFAULT 'manual',
    launched_at INTEGER NOT NULL,
    planned_end_at INTEGER NOT NULL,
    ended_at INTEGER NULL,
    duration_sec INTEGER NOT NULL DEFAULT 0,
    sold_count INTEGER NOT NULL DEFAULT 0,
    revenue NUMERIC(12,2) NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS idx_live_launches_session ON live_launches (session_id, launched_at);
CREATE INDEX IF NOT EXISTS idx_live_launches_room ON live_launches (room_id, ended_at);

CREATE TABLE IF NOT EXISTS live_schedule (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    room_id INTEGER NOT NULL,
    offer_id INTEGER NOT NULL,
    at_minute INTEGER NOT NULL,
    duration_min INTEGER NOT NULL DEFAULT 10,
    is_active INTEGER NOT NULL DEFAULT 1,
    fired_session_id INTEGER NULL,
    fired_at INTEGER NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_live_schedule_room ON live_schedule (room_id, at_minute);

CREATE TABLE IF NOT EXISTS live_presence (
    room_id INTEGER NOT NULL,
    visitor TEXT NOT NULL,
    first_seen INTEGER NOT NULL,
    seen_at INTEGER NOT NULL,
    PRIMARY KEY (room_id, visitor)
);
CREATE INDEX IF NOT EXISTS idx_live_presence_seen ON live_presence (room_id, seen_at);

ALTER TABLE live_rooms ADD COLUMN offer_order TEXT NULL;
ALTER TABLE live_rooms ADD COLUMN viewers_count INTEGER NOT NULL DEFAULT 0;
ALTER TABLE live_rooms ADD COLUMN pulse_at INTEGER NULL;
ALTER TABLE live_rooms ADD COLUMN pulse_json TEXT NULL;
