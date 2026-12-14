-- Estado compartilhado entre containers (ver 0067_shared_state.mysql.sql).
CREATE TABLE IF NOT EXISTS shared_state (
    k TEXT NOT NULL PRIMARY KEY,
    n INTEGER NOT NULL DEFAULT 0,
    a INTEGER NOT NULL DEFAULT 0,
    b INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS idx_shared_state_b ON shared_state (b);
