-- Migration 0053 (frente 11 · Funil de vendas): rascunho e regras do funil, teste A/B por passo e versões publicadas.
-- offer_flows.draft  = rascunho do painel novo (JSON da definição), publicado só pelo botão "Publicar".
-- offer_flows.rules  = regras de entrada: {"min_ticket": 50, "hours": {"from": "08:00", "to": "23:00"}}.
ALTER TABLE offer_flows ADD COLUMN draft TEXT NULL;
ALTER TABLE offer_flows ADD COLUMN rules TEXT NULL;

-- Teste A/B: ofertas que dividem o mesmo passo (inclui a oferta principal). step_index começa em 0; role = upsell | downsell.
CREATE TABLE flow_variants (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    flow_id INTEGER NOT NULL,
    workspace_id INTEGER NOT NULL,
    step_index INTEGER NOT NULL,
    role TEXT NOT NULL DEFAULT 'upsell',
    offer_id INTEGER NOT NULL,
    weight INTEGER NOT NULL DEFAULT 50,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_flow_variants_flow ON flow_variants (flow_id, step_index, role);

-- Cada publicação vira uma versão (foto da definição em JSON), para ver o histórico e voltar.
CREATE TABLE flow_versions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    flow_id INTEGER NOT NULL,
    workspace_id INTEGER NOT NULL,
    campaign_id INTEGER NOT NULL,
    version_no INTEGER NOT NULL,
    snapshot TEXT NOT NULL,
    note TEXT NULL,
    created_by_user_id INTEGER NULL,
    created_by_name TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (flow_id, version_no)
);
