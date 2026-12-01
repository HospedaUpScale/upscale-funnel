ALTER TABLE users ADD COLUMN password_link_hash TEXT;
ALTER TABLE users ADD COLUMN password_link_expires INTEGER;
CREATE UNIQUE INDEX uk_users_password_link ON users (password_link_hash);
