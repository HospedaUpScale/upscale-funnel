-- Frente 12 (Live): sessões da live, ofertas lançadas, roteiro e presença leve na sala.
-- Horários em segundos Unix (time() do PHP), para não depender do fuso do banco.
CREATE TABLE IF NOT EXISTS live_sessions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    room_id INT UNSIGNED NOT NULL,
    workspace_id INT UNSIGNED NOT NULL,
    campaign_id INT UNSIGNED NOT NULL,
    started_at BIGINT NOT NULL,
    ended_at BIGINT NULL,
    peak_viewers INT NOT NULL DEFAULT 0,
    unique_viewers INT NOT NULL DEFAULT 0,
    total_sold DECIMAL(12,2) NOT NULL DEFAULT 0,
    orders_count INT NOT NULL DEFAULT 0,
    KEY idx_live_sessions_room (room_id, started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS live_launches (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    session_id INT UNSIGNED NOT NULL,
    room_id INT UNSIGNED NOT NULL,
    offer_id INT UNSIGNED NOT NULL,
    offer_title VARCHAR(160) NOT NULL DEFAULT '',
    source VARCHAR(16) NOT NULL DEFAULT 'manual',
    launched_at BIGINT NOT NULL,
    planned_end_at BIGINT NOT NULL,
    ended_at BIGINT NULL,
    duration_sec INT NOT NULL DEFAULT 0,
    sold_count INT NOT NULL DEFAULT 0,
    revenue DECIMAL(12,2) NOT NULL DEFAULT 0,
    KEY idx_live_launches_session (session_id, launched_at),
    KEY idx_live_launches_room (room_id, ended_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS live_schedule (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    room_id INT UNSIGNED NOT NULL,
    offer_id INT UNSIGNED NOT NULL,
    at_minute INT NOT NULL,
    duration_min INT NOT NULL DEFAULT 10,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    fired_session_id INT UNSIGNED NULL,
    fired_at BIGINT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_live_schedule_room (room_id, at_minute)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS live_presence (
    room_id INT UNSIGNED NOT NULL,
    visitor VARCHAR(32) NOT NULL,
    first_seen BIGINT NOT NULL,
    seen_at BIGINT NOT NULL,
    PRIMARY KEY (room_id, visitor),
    KEY idx_live_presence_seen (room_id, seen_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE live_rooms
    ADD COLUMN offer_order TEXT NULL,
    ADD COLUMN viewers_count INT NOT NULL DEFAULT 0,
    ADD COLUMN pulse_at BIGINT NULL,
    ADD COLUMN pulse_json TEXT NULL;
