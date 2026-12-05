CREATE TABLE live_rooms (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    workspace_id INTEGER NOT NULL,
    campaign_id INTEGER NOT NULL,
    slug TEXT NOT NULL UNIQUE,
    title TEXT NOT NULL DEFAULT 'Ao vivo',
    video TEXT NULL,
    is_live INTEGER NOT NULL DEFAULT 0,
    current_offer_id INTEGER NULL,
    current_ends_at INTEGER NULL,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (workspace_id, campaign_id)
);

ALTER TABLE orders ADD COLUMN quotas_requested INTEGER DEFAULT NULL;
