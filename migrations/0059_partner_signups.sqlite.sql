-- Cadastro do parceiro por link: a pessoa abre o link do parceiro, cria a própria conta
-- (nome, e-mail, WhatsApp, senha) e o pedido fica aguardando a upScale aceitar em Parceiros.
ALTER TABLE partner_profiles ADD COLUMN signup_token TEXT NULL;
CREATE TABLE partner_signups (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    partner_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    email TEXT NOT NULL,
    phone TEXT NULL,
    password_hash TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending',
    created_at TEXT NOT NULL,
    decided_at TEXT NULL,
    decided_by INTEGER NULL,
    user_id INTEGER NULL
);
CREATE INDEX idx_partner_signups_partner ON partner_signups (partner_id, status);
