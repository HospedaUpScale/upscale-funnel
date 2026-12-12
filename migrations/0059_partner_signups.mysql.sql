-- Cadastro do parceiro por link: a pessoa abre o link do parceiro, cria a própria conta
-- (nome, e-mail, WhatsApp, senha) e o pedido fica aguardando a upScale aceitar em Parceiros.
ALTER TABLE partner_profiles ADD COLUMN signup_token VARCHAR(64) NULL;
CREATE TABLE partner_signups (
    id INT AUTO_INCREMENT PRIMARY KEY,
    partner_id INTEGER NOT NULL,
    name VARCHAR(190) NOT NULL,
    email VARCHAR(190) NOT NULL,
    phone VARCHAR(32) NULL,
    password_hash VARCHAR(255) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL,
    decided_at DATETIME NULL,
    decided_by INTEGER NULL,
    user_id INTEGER NULL
);
CREATE INDEX idx_partner_signups_partner ON partner_signups (partner_id, status);
