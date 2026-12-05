CREATE TABLE live_rooms (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workspace_id INT UNSIGNED NOT NULL,
    campaign_id INT UNSIGNED NOT NULL,
    slug VARCHAR(80) NOT NULL,
    title VARCHAR(160) NOT NULL DEFAULT 'Ao vivo',
    video TEXT NULL,
    is_live TINYINT(1) NOT NULL DEFAULT 0,
    current_offer_id INT UNSIGNED NULL,
    current_ends_at BIGINT NULL,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_live_room_campaign (workspace_id, campaign_id),
    UNIQUE KEY uq_live_room_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE orders ADD COLUMN quotas_requested INT NULL;
