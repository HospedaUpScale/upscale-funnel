-- Segundo destino do aviso de cotas pagas (upsell.quotas_paid): painel Bring Marketing, por workspace.
-- A chave é do workspace (não o POSTBACK_SECRET global) e fica cifrada (AES-256-GCM, chave do app).
-- 512 caracteres: uma chave de até 200 caracteres cifrada em base64 passa de 255.
ALTER TABLE workspaces ADD COLUMN bring_postback_url VARCHAR(500) NULL;
ALTER TABLE workspaces ADD COLUMN bring_postback_secret_sealed VARCHAR(512) NULL;
ALTER TABLE workspaces ADD COLUMN bring_postback_enabled TINYINT(1) NOT NULL DEFAULT 0;
