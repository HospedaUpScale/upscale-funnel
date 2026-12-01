CREATE TABLE sale_push_subscriptions (
    endpoint_hash TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    subscription TEXT NOT NULL
);

CREATE TABLE sale_push_events (
    order_id INTEGER PRIMARY KEY,
    created_at INTEGER NOT NULL
);
