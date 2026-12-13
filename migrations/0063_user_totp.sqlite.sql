-- Verificação em duas etapas (TOTP, app autenticador) para o login do painel. Ver a versão MySQL.
ALTER TABLE users ADD COLUMN totp_secret TEXT NULL;
ALTER TABLE users ADD COLUMN totp_enabled_at TEXT NULL;
ALTER TABLE users ADD COLUMN totp_last_step INTEGER NULL;
ALTER TABLE users ADD COLUMN totp_recovery TEXT NULL;
