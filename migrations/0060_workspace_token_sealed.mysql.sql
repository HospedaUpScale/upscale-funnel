-- Token de API do cliente guardado cifrado (AES-256-GCM, chave do app) só para o kit de implantação mostrar de novo.
-- A validação continua pelo hash (api_token_hash).
ALTER TABLE workspaces ADD COLUMN api_token_sealed VARCHAR(255) NULL;
