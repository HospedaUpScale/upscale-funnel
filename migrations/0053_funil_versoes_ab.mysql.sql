-- Migration 0053 (frente 11 · Funil de vendas): rascunho e regras do funil, teste A/B por passo e versões publicadas.
-- offer_flows.draft  = rascunho do painel novo (JSON da definição), publicado só pelo botão "Publicar".
-- offer_flows.rules  = regras de entrada: {"min_ticket": 50, "hours": {"from": "08:00", "to": "23:00"}}.
ALTER TABLE offer_flows ADD COLUMN draft TEXT NULL;
ALTER TABLE offer_flows ADD COLUMN rules TEXT NULL;

-- Teste A/B: ofertas que dividem o mesmo passo (inclui a oferta principal). step_index começa em 0; role = upsell | downsell.
CREATE TABLE flow_variants (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    flow_id INT UNSIGNED NOT NULL,
    workspace_id INT UNSIGNED NOT NULL,
    step_index INT UNSIGNED NOT NULL,
    role VARCHAR(10) NOT NULL DEFAULT 'upsell',
    offer_id INT UNSIGNED NOT NULL,
    weight INT UNSIGNED NOT NULL DEFAULT 50,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_flow_variants_flow (flow_id, step_index, role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Cada publicação vira uma versão (foto da definição em JSON), para ver o histórico e voltar.
CREATE TABLE flow_versions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    flow_id INT UNSIGNED NOT NULL,
    workspace_id INT UNSIGNED NOT NULL,
    campaign_id INT UNSIGNED NOT NULL,
    version_no INT UNSIGNED NOT NULL,
    snapshot MEDIUMTEXT NOT NULL,
    note VARCHAR(160) NULL,
    created_by_user_id INT UNSIGNED NULL,
    created_by_name VARCHAR(120) NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_flow_versions_no (flow_id, version_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
