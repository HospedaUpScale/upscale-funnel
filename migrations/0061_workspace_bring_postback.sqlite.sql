-- Segundo destino do aviso de cotas pagas (upsell.quotas_paid): painel Bring Marketing, por workspace.
-- A chave é do workspace (não o POSTBACK_SECRET global) e fica cifrada (AES-256-GCM, chave do app).
ALTER TABLE workspaces ADD COLUMN bring_postback_url TEXT NULL;
ALTER TABLE workspaces ADD COLUMN bring_postback_secret_sealed TEXT NULL;
ALTER TABLE workspaces ADD COLUMN bring_postback_enabled INTEGER NOT NULL DEFAULT 0;
