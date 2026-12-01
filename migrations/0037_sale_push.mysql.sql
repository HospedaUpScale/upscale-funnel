CREATE TABLE sale_push_subscriptions (
    endpoint_hash CHAR(64) PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    subscription TEXT NOT NULL,
    CONSTRAINT fk_sale_push_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE sale_push_events (
    order_id INT UNSIGNED PRIMARY KEY,
    created_at BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
