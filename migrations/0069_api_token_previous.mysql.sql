-- Troca do token de API: o token anterior segue valendo por 24 h (decisão D-34, 17/12/2026).
-- Guarda só o hash do anterior e até quando vale (UTC).
ALTER TABLE workspaces ADD COLUMN api_token_prev_hash CHAR(64) NULL;
ALTER TABLE workspaces ADD COLUMN api_token_prev_until DATETIME NULL;
CREATE INDEX idx_workspaces_api_token_prev ON workspaces (api_token_prev_hash);
