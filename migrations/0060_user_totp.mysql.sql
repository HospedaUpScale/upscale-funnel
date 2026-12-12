-- Verificação em duas etapas (TOTP, app autenticador) para o login do painel.
-- totp_secret: segredo base32 (prefixo "p:" em claro ou "e:" cifrado com TOTP_ENCRYPTION_KEY).
-- totp_enabled_at: NULL enquanto o cadastro não foi confirmado com um código válido.
-- totp_last_step: último intervalo de 30 s aceito (o mesmo código não vale duas vezes).
-- totp_recovery: JSON com os hashes dos códigos de recuperação ainda não usados.
ALTER TABLE users ADD COLUMN totp_secret VARCHAR(255) NULL;
ALTER TABLE users ADD COLUMN totp_enabled_at DATETIME NULL;
ALTER TABLE users ADD COLUMN totp_last_step BIGINT NULL;
ALTER TABLE users ADD COLUMN totp_recovery TEXT NULL;
