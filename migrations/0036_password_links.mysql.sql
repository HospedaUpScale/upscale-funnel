ALTER TABLE users ADD COLUMN password_link_hash CHAR(64) NULL, ADD COLUMN password_link_expires BIGINT NULL, ADD UNIQUE INDEX uk_users_password_link (password_link_hash);
